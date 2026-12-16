<?php defined('SYSPATH') or die('No direct script access.');

/** Асинхронный разбор письма: submit/status, worker lease, результат и TTL. */
final class Service_Prx406_Extraction
{
    const CHANNEL = 'spare-parts.parse';
    const MODULE = 'prx406';
    const SCOPE = 'prx406.parse';
    const FAILED_CODES = [
        'invalid_result', 'invalid_schema', 'result_too_large', 'llm_config', 'llm_unavailable',
        'file_unavailable', 'profile_unavailable', 'input_too_large', 'worker_auth',
        'worker_config', 'worker_endpoint_unavailable', 'lease_lost', 'invalid_attempt',
        'method_not_allowed',
    ];
    private const MAX_INPUT_BYTES = 1048576;

    private Service_Prx120_JobQueue $queue;

    public function __construct()
    {
        $this->queue = Service_Prx120_JobQueue::instance();
    }

    /** JSON API и браузер передают один текст письма; вложения не принимаются. */
    public function submit(Prx_Principal $principal, string $key, $raw_text): int
    {
        $owner_id = Policy_Prx406_Extraction::ownerId($principal);
        if ( ! preg_match('/'.Prx_Idempotency::KEY_PATTERN.'/', $key))
            throw new Prx406_Error('invalid_idempotency_key', 400);
        if (trim((string) getenv('WORKER_API_TOKEN')) === '')
            throw new Prx406_Error('worker_not_configured', 503);

        $text = Service_Prx406_Request::normalize($raw_text);
        $profile = Service_Prx406_Profile::current();
        return $this->register($principal, $owner_id, $key, $text, $profile);
    }

    private function register(Prx_Principal $principal, int $owner_id, string $key, string $text, array $profile): int
    {
        $input_json = json_encode(['text' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($input_json) > self::MAX_INPUT_BYTES)
            throw new Prx406_Error('content_too_large', 413, ['field' => 'text']);
        $input_sha = hash('sha256', $input_json);
        $request_hash = Service_Prx406_Request::fingerprint($text, (int) $profile['version']);

        try
        {
            $file_id = Storage::put($input_json, 'request.json', self::MODULE, NULL, FALSE, 'application/json');
        }
        catch (Storage_Exception $e)
        {
            Log_Plain::event(Log::ERROR, 'prx406 stage=store_input error_type=:type', [':type' => get_class($e)]);
            throw new Prx406_Error('storage_unavailable', 503);
        }

        try
        {
            $idem = Prx_Idempotency::begin(self::SCOPE, (string) $owner_id, $key, $request_hash);
        }
        catch (Throwable $e)
        {
            $this->discard($file_id);
            throw $e;
        }
        if ($idem['state'] !== Prx_Idempotency::STATE_NEW)
        {
            $this->discard($file_id);
            if ($idem['state'] === Prx_Idempotency::STATE_REPLAY)
            {
                $job_id = (int) ($idem['result']['job_id'] ?? 0);
                if ($job_id < 1) throw new Prx406_Error('idempotency_conflict', 409);
                Log_Plain::event(Log::INFO, 'prx406 job_id=:id stage=replayed', [':id' => $job_id]);
                return $job_id;
            }
            throw new Prx406_Error(
                $idem['state'] === Prx_Idempotency::STATE_CONFLICT ? 'idempotency_conflict' : 'idempotency_key_expired',
                409
            );
        }

        try
        {
            $options = [
                'module' => self::MODULE,
                'max_attempts' => Service_Prx406_Limits::get('max_attempts'),
                'timeout_sec' => Service_Prx406_Limits::get('task_timeout_sec'),
            ];
            if ($principal instanceof Prx_Actor)
            {
                $options['created_by'] = $principal->id();
                $visitor = trim((string) Visitor::uid());
                if ($visitor !== '') $options['visitor_id'] = $visitor;
            }
            $job_id = (int) Service_Prx120_JobQueue::push(self::CHANNEL, [], $options);
            if ($job_id < 1) throw new RuntimeException('Отсутствует ID задачи');

            Model_Prx406_Extraction::insert([
                'job_id' => $job_id,
                'owner_id' => $owner_id,
                'file_id' => $file_id,
                'request_key' => hash('sha256', $key),
                'input_sha256' => $input_sha,
                'profile_version' => (int) $profile['version'],
                'content_chars' => mb_strlen($text, 'UTF-8'),
                'ttl_hours' => Service_Prx406_Limits::get('result_ttl_hours'),
            ]);
            Prx_Idempotency::finish((int) $idem['id'], ['job_id' => $job_id]);
        }
        catch (Prx120_Budget_Exception $e)
        {
            Prx_Idempotency::abort();
            $this->discard($file_id);
            throw new Prx406_Error('budget_exceeded', 429);
        }
        catch (Throwable $e)
        {
            Prx_Idempotency::abort();
            $this->discard($file_id);
            throw $e;
        }

        // Не писать текст письма, промпт или результат в журнал.
        Log_Plain::event(Log::INFO, 'prx406 job_id=:id profile_version=:version chars=:chars stage=queued', [
            ':id' => $job_id, ':version' => (int) $profile['version'], ':chars' => mb_strlen($text, 'UTF-8'),
        ]);
        return $job_id;
    }

    /** Статус доступен только владельцу задания; чужой ID даёт 404. */
    public function status(Prx_Principal $principal, int $id): array
    {
        if ($id < 1) throw new Prx406_Error('not_found', 404);
        $owner_id = Policy_Prx406_Extraction::ownerId($principal);
        $row = Model_Prx406_Extraction::owned($id, $owner_id);
        if ( ! $row) throw new Prx406_Error('not_found', 404);

        $job = $this->queue->get($id);
        $state = (string) $row['status'];
        if ( ! in_array($state, ['succeeded', 'failed'], TRUE))
        {
            $state = Prx120_JobOutcome::stopped_as($job)
                ?? ['pending' => 'queued', 'processing' => 'running'][$job['status'] ?? '']
                ?? 'failed';
        }

        $out = [
            'job_id' => $id,
            'status' => $state,
            'attempt' => (int) ($job['attempts'] ?? 0),
            'profile_version' => (int) $row['profile_version'],
            'result' => NULL,
            'expires_at' => gmdate('c', strtotime((string) $row['expires_at'])),
        ];
        if ($state === 'succeeded')
        {
            $result = $row['result'] ?? NULL;
            if (is_string($result))
            {
                try { $result = json_decode($result, TRUE, 32, JSON_THROW_ON_ERROR); }
                catch (JsonException $e) { $result = NULL; }
            }
            if ( ! is_array($result)) throw new Prx406_Error('result_unavailable', 503);
            $out['result'] = $result;
        }
        elseif ($state === 'failed')
        {
            $out['error'] = ['code' => $row['error_code'] ?: self::error_code($job)];
        }
        elseif ($state === 'canceled')
        {
            $out['error'] = ['code' => 'job_canceled'];
        }
        return $out;
    }

    public function recent(Prx_Actor $actor, int $limit = 10): array
    {
        $owner_id = Policy_Prx406_Extraction::ownerId($actor);
        return Model_Prx406_Extraction::recent($owner_id, max(1, min(30, $limit)));
    }

    /** Вход worker по lease: письмо хранится в prx212, очередь получает пустой payload. */
    public function read_input(int $id, int $attempt): array
    {
        $row = $this->check_lease($id, $attempt);
        if (($row['status'] ?? '') !== 'queued') throw new Prx406_Error('lease_lost', 409);
        $bytes = Storage::read_owned((int) $row['file_id'], self::MODULE, self::MAX_INPUT_BYTES);
        if ($bytes === NULL || ! hash_equals((string) $row['input_sha256'], hash('sha256', $bytes)))
            throw new Prx406_Error('file_unavailable', 410);
        try { $input = json_decode($bytes, FALSE, 8, JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { throw new Prx406_Error('file_unavailable', 410); }
        if ( ! $input instanceof stdClass || ! is_string($input->text ?? NULL))
            throw new Prx406_Error('file_unavailable', 410);
        $text = Service_Prx406_Request::normalize($input->text);
        if ($text !== $input->text) throw new Prx406_Error('file_unavailable', 410);

        $profile = Service_Prx406_Profile::for_worker((int) $row['profile_version']);
        return [
            'text' => $text,
            'prompt' => $profile['prompt'],
            'schema' => $profile['schema'],
            'profile_version' => (int) $profile['version'],
        ];
    }

    /** Принимает результат только у актуального воркера и повторно валидирует JSON Schema. */
    public function store_result(int $id, int $attempt, $body): array
    {
        $row = $this->check_lease($id, $attempt);
        $terminal = self::terminal_result($row);
        if ($terminal !== NULL) return $terminal;
        if ( ! $body instanceof stdClass) throw new Prx406_Error('invalid_result', 400);

        $reported = $body->error_code ?? NULL;
        if ($reported !== NULL && $reported !== '')
        {
            $code = Prx120_JobOutcome::reported_code($reported, self::FAILED_CODES);
            return $this->fail_result($id, $code);
        }

        $result = $body->result ?? NULL;
        try
        {
            $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        catch (JsonException $e)
        {
            return $this->fail_result($id, 'invalid_result');
        }
        if (strlen($json) > Service_Prx406_Limits::get('max_result_bytes'))
        {
            return $this->fail_result($id, 'result_too_large');
        }

        try { $decoded = json_decode($json, FALSE, 32, JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { $decoded = NULL; }
        $profile = Service_Prx406_Profile::for_worker((int) $row['profile_version']);
        $invalid_path = Service_Prx406_Schema::validate_result($profile['schema'], $decoded);
        if ($invalid_path !== NULL)
        {
            Log_Plain::event(Log::WARNING, 'prx406 job_id=:id stage=invalid_result field=:field', [
                ':id' => $id, ':field' => $invalid_path,
            ]);
            return $this->fail_result($id, 'invalid_result');
        }

        if (Model_Prx406_Extraction::set_result($id, $json) < 1)
        {
            $terminal = self::terminal_result(Model_Prx406_Extraction::for_worker($id));
            if ($terminal !== NULL) return $terminal;
            throw new Prx406_Error('lease_lost', 409);
        }
        Log_Plain::event(Log::INFO, 'prx406 job_id=:id profile_version=:version stage=succeeded', [
            ':id' => $id, ':version' => (int) $row['profile_version'],
        ]);
        return ['status' => 'succeeded'];
    }

    private function fail_result(int $id, string $code): array
    {
        if (Model_Prx406_Extraction::set_failed($id, $code) > 0)
        {
            Log_Plain::event(Log::WARNING, 'prx406 job_id=:id stage=failed error_code=:code', [':id' => $id, ':code' => $code]);
            return ['status' => 'failed', 'error_code' => $code];
        }

        $terminal = self::terminal_result(Model_Prx406_Extraction::for_worker($id));
        if ($terminal !== NULL) return $terminal;
        throw new Prx406_Error('lease_lost', 409);
    }

    /** A lost HTTP response must not let a retry overwrite a terminal result. */
    private static function terminal_result(?array $row): ?array
    {
        if ($row === NULL) return NULL;
        if (($row['status'] ?? '') === 'succeeded') return ['status' => 'succeeded'];
        if (($row['status'] ?? '') === 'failed')
        {
            $code = trim((string) ($row['error_code'] ?? ''));
            return ['status' => 'failed', 'error_code' => $code !== '' ? $code : 'job_failed'];
        }
        return NULL;
    }

    private function check_lease(int $id, int $attempt): array
    {
        $row = Model_Prx406_Extraction::for_worker($id);
        if ( ! $row) throw new Prx406_Error('not_found', 404);
        $job = $this->queue->get($id);
        if ( ! $job || ($job['channel'] ?? '') !== self::CHANNEL
            || ($job['status'] ?? '') !== 'processing' || (int) ($job['attempts'] ?? 0) !== $attempt)
        {
            throw new Prx406_Error('lease_lost', 409);
        }
        return $row;
    }

    public static function error_code(?array $job): string
    {
        return Prx120_JobOutcome::failure_code($job, self::FAILED_CODES);
    }

    public function purge(): array
    {
        $report = ['purged' => 0, 'orphans' => 0, 'errors' => 0];
        foreach (Model_Prx406_Extraction::expired(100) as $row)
        {
            $id = (int) $row['job_id'];
            $job = $this->queue->get($id);
            if ($job !== NULL && in_array((string) $job['status'], ['pending', 'processing'], TRUE)) continue;
            try
            {
                if ((int) $row['file_id'] > 0 && ! Storage::delete_owned((int) $row['file_id'], self::MODULE))
                    throw new RuntimeException('Хранилище не подтвердило удаление');
                Model_Prx406_Extraction::delete_expired($id);
                $report['purged']++;
            }
            catch (Throwable $e)
            {
                $report['errors']++;
                Log_Plain::event(Log::ERROR, 'prx406 job_id=:id stage=purge error_type=:type', [
                    ':id' => $id, ':type' => get_class($e),
                ]);
            }
        }
        try
        {
            $sweep = Storage::sweep_orphans(self::MODULE, [Model_Prx406_Extraction::class, 'referenced_files']);
            $report['orphans'] += $sweep['orphans'];
            $report['errors'] += $sweep['errors'];
        }
        catch (Throwable $e)
        {
            $report['errors']++;
            Log_Plain::event(Log::ERROR, 'prx406 stage=purge_orphans error_type=:type', [':type' => get_class($e)]);
        }
        return $report;
    }

    private function discard(int $file_id): void
    {
        try
        {
            if (Storage::delete_owned($file_id, self::MODULE)) return;
        }
        catch (Throwable $e) { /* сирот удалит следующий sweep */ }
        Log_Plain::event(Log::WARNING, 'prx406 file_id=:id stage=discard_failed', [':id' => $file_id]);
    }
}
