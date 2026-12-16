<?php defined('SYSPATH') or die('No direct script access.');

/** D8: запросы к заданиям; правила владельца, Storage и очередь — в Service. */
final class Model_Prx406_Extraction
{
    public static function insert(array $row): int
    {
        return Prx_Db::execute(
            'INSERT INTO prx_406_extractions '
            .'(job_id, owner_id, file_id, request_key, input_sha256, profile_version, content_chars, status, expires_at) '
            .'VALUES (:job, :owner, :file, :key, :sha, :profile, :chars, \'queued\', '
            .'now() + (:ttl * interval \'1 hour\'))',
            [
                ':job' => (int) $row['job_id'], ':owner' => (int) $row['owner_id'],
                ':file' => (int) $row['file_id'], ':key' => (string) $row['request_key'],
                ':sha' => (string) $row['input_sha256'], ':profile' => (int) $row['profile_version'],
                ':chars' => (int) $row['content_chars'], ':ttl' => (int) $row['ttl_hours'],
            ]
        );
    }

    public static function owned(int $job_id, int $owner_id): ?array
    {
        return Prx_Db::one(
            'SELECT job_id, profile_version, status, result, error_code, created_at, expires_at '
            .'FROM prx_406_extractions WHERE job_id = :job AND owner_id = :owner AND expires_at > now()',
            [':job' => $job_id, ':owner' => $owner_id]
        );
    }

    public static function for_worker(int $job_id): ?array
    {
        return Prx_Db::one(
            'SELECT job_id, file_id, input_sha256, profile_version, status, error_code '
            .'FROM prx_406_extractions WHERE job_id = :job AND expires_at > now()',
            [':job' => $job_id]
        );
    }

    public static function recent(int $owner_id, int $limit): array
    {
        return Prx_Db::select(
            'SELECT job_id, profile_version, status, error_code, created_at '
            .'FROM prx_406_extractions WHERE owner_id = :owner AND expires_at > now() '
            .'ORDER BY job_id DESC LIMIT :limit',
            [':owner' => $owner_id, ':limit' => max(1, min(30, $limit))]
        );
    }

    public static function set_result(int $job_id, string $json): int
    {
        return Prx_Db::execute(
            'UPDATE prx_406_extractions SET status = \'succeeded\', result = :result::jsonb, '
            .'error_code = NULL, updated_at = now() WHERE job_id = :job AND expires_at > now() AND status = \'queued\'',
            [':job' => $job_id, ':result' => $json]
        );
    }

    public static function set_failed(int $job_id, string $code): int
    {
        return Prx_Db::execute(
            'UPDATE prx_406_extractions SET status = \'failed\', result = NULL, error_code = :code, '
            .'updated_at = now() WHERE job_id = :job AND expires_at > now() AND status = \'queued\'',
            [':job' => $job_id, ':code' => $code]
        );
    }

    public static function expired(int $limit): array
    {
        return Prx_Db::select(
            'SELECT job_id, file_id FROM prx_406_extractions WHERE expires_at <= now() '
            .'ORDER BY expires_at, job_id LIMIT :limit',
            [':limit' => max(1, $limit)]
        );
    }

    public static function delete_expired(int $job_id): int
    {
        return Prx_Db::execute(
            'DELETE FROM prx_406_extractions WHERE job_id = :job AND expires_at <= now()',
            [':job' => $job_id]
        );
    }

    /** @return int[] */
    public static function referenced_files(array $file_ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $file_ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) return [];
        $rows = Prx_Db::select(
            'SELECT file_id FROM prx_406_extractions WHERE file_id = ANY(:ids::bigint[])',
            [':ids' => '{'.implode(',', $ids).'}']
        );
        return array_map('intval', array_column($rows, 'file_id'));
    }
}
