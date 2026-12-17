<?php defined('SYSPATH') or die('No direct script access.');

/** Версионирует промпт и схему; задания всегда используют неизменяемый снимок. */
final class Service_Prx406_Profile
{
    public static function default_prompt(): string
    {
        return (string) Kohana::$config->load('prx406_profile')->get('prompt');
    }

    public static function current(): array
    {
        $row = Model_Prx406_Profile::latest();
        if ( ! $row) throw new Prx406_Error('profile_unavailable', 503);
        return self::normalize($row);
    }

    public static function for_worker(int $version): array
    {
        $row = Model_Prx406_Profile::by_version($version);
        if ( ! $row) throw new Prx406_Error('profile_unavailable', 410);
        $profile = self::normalize($row);
        Service_Prx406_Schema::assert_definition($profile['schema']);
        return $profile;
    }

    /** Historical snapshot for the admin audit view; it is not edited in place. */
    public static function version_for_admin(Prx_Actor $actor, int $version): array
    {
        self::require_admin($actor);
        $row = Model_Prx406_Profile::by_version($version);
        if ( ! $row) throw new Prx406_Error('profile_unavailable', 404);
        $profile = self::normalize($row);
        Service_Prx406_Schema::assert_definition($profile['schema']);
        return $profile;
    }

    public static function history(Prx_Actor $actor, int $limit = 20): array
    {
        self::require_admin($actor);
        return array_map(static function (array $row): array {
            $row['version'] = (int) $row['version'];
            $row['created_by'] = isset($row['created_by']) ? (int) $row['created_by'] : NULL;
            $row['created_at'] = (string) $row['created_at'];
            $row['config_sha256'] = (string) $row['config_sha256'];
            return $row;
        }, Model_Prx406_Profile::history(max(1, min(100, $limit))));
    }

    public static function save(Prx_Actor $actor, string $prompt, string $schema_json): array
    {
        self::require_admin($actor);
        if ( ! mb_check_encoding($prompt, 'UTF-8'))
            throw new Prx406_Error('invalid_prompt', 400, ['field' => 'prompt', 'reason' => 'invalid_encoding']);
        $prompt = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $prompt));
        if ($prompt === '') throw new Prx406_Error('prompt_required', 400, ['field' => 'prompt']);
        if (mb_strlen($prompt, 'UTF-8') > Service_Prx406_Limits::get('max_prompt_chars'))
        {
            throw new Prx406_Error('prompt_too_large', 400, [
                'field' => 'prompt', 'max_chars' => Service_Prx406_Limits::get('max_prompt_chars'),
            ]);
        }

        $schema = Service_Prx406_Schema::parse($schema_json);
        $schema_store = Service_Prx406_Schema::canonical_json($schema);
        $hash = hash('sha256', $prompt."\n".$schema_store);

        $saved = Prx_Db::transaction(function () use ($prompt, $schema_store, $hash, $actor): array {
            Model_Prx406_Profile::lock_versions();
            $latest = Model_Prx406_Profile::latest();
            if ($latest && hash_equals((string) $latest['config_sha256'], $hash))
            {
                return ['version' => (int) $latest['version'], 'config_sha256' => $hash, 'changed' => FALSE];
            }

            $version = Model_Prx406_Profile::next_version();
            Model_Prx406_Profile::insert([
                'version' => $version,
                'prompt' => $prompt,
                'schema_json' => $schema_store,
                'config_sha256' => $hash,
                'created_by' => $actor->id(),
            ]);
            return ['version' => $version, 'config_sha256' => $hash, 'changed' => TRUE];
        });

        if ($saved['changed'])
        {
            // Транзакция уже зафиксирована: сбой шины событий или журнала не должен
            // отменять подтверждение сохранения и не должен писать prompt/schema в логи.
            try
            {
                Event::publish('prx406.profile.updated', [
                    'version' => (int) $saved['version'],
                    'config_sha256' => (string) $saved['config_sha256'],
                    'actor_id' => $actor->id(),
                ], $actor->id());
            }
            catch (Throwable $e)
            {
                try
                {
                    Log_Plain::event(Log::ERROR, 'prx406 profile event_failed version=:version error_type=:type at=:at', [
                        ':version' => (int) $saved['version'],
                        ':type' => get_class($e),
                        ':at' => basename($e->getFile()).':'.$e->getLine(),
                    ]);
                }
                catch (Throwable $ignored) { }
            }
            try
            {
                Log_Plain::event(Log::INFO, 'prx406 profile version=:version config_sha256=:hash actor_id=:actor', [
                    ':version' => (int) $saved['version'], ':hash' => (string) $saved['config_sha256'], ':actor' => $actor->id(),
                ]);
            }
            catch (Throwable $ignored) { }
        }
        return $saved;
    }

    private static function normalize(array $row): array
    {
        $schema = $row['schema_json'] ?? $row['schema'] ?? NULL;
        if (is_string($schema))
        {
            try { $schema = json_decode($schema, TRUE, 24, JSON_THROW_ON_ERROR); }
            catch (JsonException $e) { $schema = NULL; }
        }
        if ( ! is_array($schema) || $schema === [] || array_is_list($schema))
            throw new Prx406_Error('profile_unavailable', 503);

        $prompt = (string) ($row['prompt'] ?? '');
        $hash = trim((string) ($row['config_sha256'] ?? ''));
        try
        {
            Service_Prx406_Schema::assert_definition($schema);
            $canonical = Service_Prx406_Schema::canonical_json($schema);
        }
        catch (Throwable $e)
        {
            throw new Prx406_Error('profile_unavailable', 503);
        }
        if ( ! preg_match('/\A[a-f0-9]{64}\z/', $hash)
            || ! hash_equals(hash('sha256', $prompt."\n".$canonical), $hash))
        {
            throw new Prx406_Error('profile_unavailable', 503);
        }

        return [
            'version' => (int) $row['version'],
            'prompt' => $prompt,
            'schema' => Service_Prx406_Schema::parse($canonical),
            'config_sha256' => $hash,
            'created_by' => isset($row['created_by']) ? (int) $row['created_by'] : NULL,
            'created_at' => (string) $row['created_at'],
        ];
    }

    private static function require_admin(Prx_Actor $actor): void
    {
        if ($actor->isGuest()) throw new Prx406_Error('unauthorized', 401);
        if ( ! $actor->can('prx406.admin')) throw new Prx406_Error('forbidden', 403);
    }
}
