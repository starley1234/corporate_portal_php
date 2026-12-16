<?php defined('SYSPATH') or die('No direct script access.');

/** D8: один публичный метод — один запрос; конфигурации неизменяемы по версии. */
final class Model_Prx406_Profile
{
    public static function latest(): ?array
    {
        return Prx_Db::one(
            'SELECT version, prompt, schema_json, config_sha256, created_by, created_at '
            .'FROM prx_406_profiles ORDER BY version DESC LIMIT 1'
        );
    }

    public static function by_version(int $version): ?array
    {
        return Prx_Db::one(
            'SELECT version, prompt, schema_json, config_sha256, created_by, created_at '
            .'FROM prx_406_profiles WHERE version = :version LIMIT 1',
            [':version' => $version]
        );
    }

    public static function lock_versions(): void
    {
        Prx_Db::one("SELECT pg_advisory_xact_lock(hashtext('prx406.profile.version')) AS locked");
    }

    public static function next_version(): int
    {
        $row = Prx_Db::one('SELECT COALESCE(max(version), 0) + 1 AS next_version FROM prx_406_profiles');
        return (int) ($row['next_version'] ?? 1);
    }

    public static function insert(array $row): int
    {
        return Prx_Db::execute(
            'INSERT INTO prx_406_profiles (version, prompt, schema_json, config_sha256, created_by) '
            .'VALUES (:version, :prompt, :schema::jsonb, :hash, :created_by)',
            [
                ':version' => (int) $row['version'], ':prompt' => (string) $row['prompt'],
                ':schema' => (string) $row['schema_json'], ':hash' => (string) $row['config_sha256'],
                ':created_by' => (int) $row['created_by'],
            ]
        );
    }

    public static function history(int $limit): array
    {
        return Prx_Db::select(
            'SELECT version, config_sha256, created_by, created_at '
            .'FROM prx_406_profiles ORDER BY version DESC LIMIT :limit',
            [':limit' => $limit]
        );
    }
}
