<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Model = «1 метод — 1 запрос, только :param» (Д8). Права, лимиты, очередь и
 * файлы — в Service_Prx452_Classification.
 */
class Model_Prx452_Classification
{
    public static function insert(array $row): int
    {
        return Prx_Db::execute(
            'INSERT INTO prx_452_classifications
                (job_id, owner_id, file_id, request_key, input_sha256, ticket_id, slices_count, status, expires_at)
             VALUES (:job, :owner, :file, :key, :sha, :ticket, :slices, \'queued\', now() + (:ttl * interval \'1 hour\'))',
            [
                ':job' => (int) $row['job_id'], ':owner' => (int) $row['owner_id'], ':file' => (int) $row['file_id'],
                ':key' => (string) $row['request_key'], ':sha' => (string) $row['input_sha256'],
                ':ticket' => (int) $row['ticket_id'], ':slices' => (int) $row['slices_count'], ':ttl' => (int) $row['ttl_hours'],
            ]);
    }

    /** Живая запись владельца (истёкшие не выдаются). */
    public static function owned(int $job_id, int $owner_id): ?array
    {
        return Prx_Db::one(
            'SELECT job_id, ticket_id, slices_count, status, result, error_code, created_at, expires_at
             FROM prx_452_classifications WHERE job_id = :job AND owner_id = :owner AND expires_at > now()',
            [':job' => $job_id, ':owner' => $owner_id]);
    }

    /** Последние задания владельца — для страницы сотрудника. */
    public static function recent(int $owner_id, int $limit): array
    {
        return Prx_Db::select(
            'SELECT job_id, ticket_id, slices_count, status, error_code, created_at
             FROM prx_452_classifications WHERE owner_id = :owner AND expires_at > now()
             ORDER BY id DESC LIMIT :limit',
            [':owner' => $owner_id, ':limit' => max(1, $limit)]);
    }

    /** Запись для воркера: без проверки владельца — её заменяет аренда задачи. */
    public static function for_worker(int $job_id): ?array
    {
        return Prx_Db::one(
            'SELECT job_id, file_id, input_sha256, status FROM prx_452_classifications
             WHERE job_id = :job AND expires_at > now()',
            [':job' => $job_id]);
    }

    public static function set_result(int $job_id, string $result_json): int
    {
        return Prx_Db::execute(
            'UPDATE prx_452_classifications SET status = \'succeeded\', result = :result::jsonb,
                error_code = NULL, updated_at = now() WHERE job_id = :job',
            [':job' => $job_id, ':result' => $result_json]);
    }

    public static function set_failed(int $job_id, string $code): int
    {
        return Prx_Db::execute(
            'UPDATE prx_452_classifications SET status = \'failed\', result = NULL, error_code = :code,
                updated_at = now() WHERE job_id = :job',
            [':job' => $job_id, ':code' => $code]);
    }

    public static function expired(int $limit): array
    {
        return Prx_Db::select(
            'SELECT job_id, file_id FROM prx_452_classifications WHERE expires_at <= now()
             ORDER BY expires_at, job_id LIMIT :limit',
            [':limit' => max(1, $limit)]);
    }

    public static function delete_expired(int $job_id): int
    {
        return Prx_Db::execute(
            'DELETE FROM prx_452_classifications WHERE job_id = :job AND expires_at <= now()',
            [':job' => $job_id]);
    }

    /** @return int[] file_id из списка, на которые ещё ссылаются записи. */
    public static function referenced_files(array $file_ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $file_ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) return [];
        return array_map('intval', array_column(Prx_Db::select(
            'SELECT file_id FROM prx_452_classifications WHERE file_id = ANY(:ids::bigint[])',
            [':ids' => '{'.implode(',', $ids).'}']), 'file_id'));
    }
}
