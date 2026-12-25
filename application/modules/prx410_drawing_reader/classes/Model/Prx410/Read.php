<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Model — только запросы (Д8): один публичный метод = один запрос, именованные
 * параметры `:name`. Прав, событий и файлов здесь нет.
 */
class Model_Prx410_Read
{
    /** Последние задания (для администратора). */
    public static function list_recent(int $limit = 50): array
    {
        return Prx_Db::select(
            'SELECT id, job_id, kind, source, summary, result_file_id, created_at
             FROM prx_410_reads ORDER BY id DESC LIMIT :limit',
            [':limit' => max(1, $limit)]);
    }

    /** Последние задания конкретного автора (фильтр в SQL по индексу). */
    public static function list_by_author(int $created_by, int $limit = 50): array
    {
        return Prx_Db::select(
            'SELECT id, job_id, kind, source, summary, result_file_id, created_at
             FROM prx_410_reads WHERE created_by = :created_by ORDER BY id DESC LIMIT :limit',
            [':created_by' => $created_by, ':limit' => max(1, $limit)]);
    }

    /** Одна строка по id или NULL. */
    public static function find(int $id): ?array
    {
        return Prx_Db::one(
            'SELECT id, job_id, created_by, api_client_id, kind, source, file_id, file_sha256,
                    result_file_id, summary, expires_at, created_at
             FROM prx_410_reads WHERE id = :id',
            [':id' => $id]);
    }

    /**
     * Новая строка без задачи; job_id проставляется после постановки в очередь.
     * Владелец — ровно один из двух: сотрудник (created_by) или ключ prx150 (api_client_id).
     */
    public static function insert_pending(?int $created_by, ?int $api_client_id, string $kind, string $source,
                                          int $file_id, string $sha256, int $ttl_hours): int
    {
        $row = Prx_Db::one(
            'INSERT INTO prx_410_reads (created_by, api_client_id, kind, source, file_id, file_sha256, expires_at)
             VALUES (:created_by, :api_client_id, :kind, :source, :file_id, :sha, now() + (:ttl * interval \'1 hour\'))
             RETURNING id',
            [':created_by' => $created_by, ':api_client_id' => $api_client_id, ':kind' => $kind,
             ':source' => $source, ':file_id' => $file_id, ':sha' => $sha256, ':ttl' => $ttl_hours]);

        return $row ? (int) $row['id'] : 0;
    }

    public static function attach_job(int $id, int $job_id): int
    {
        return Prx_Db::execute(
            'UPDATE prx_410_reads SET job_id = :job WHERE id = :id AND job_id IS NULL',
            [':job' => $job_id, ':id' => $id]);
    }

    /** Ссылка на результат и сводка; возвращает число строк (0 — строка не найдена). */
    public static function set_result(int $id, int $result_file_id, string $summary_json): int
    {
        return Prx_Db::execute(
            'UPDATE prx_410_reads SET result_file_id = :file, summary = :summary::jsonb WHERE id = :id',
            [':file' => $result_file_id, ':summary' => $summary_json, ':id' => $id]);
    }

    /** Истёкшие строки для очистки. */
    public static function expired(int $limit = 100): array
    {
        return Prx_Db::select(
            'SELECT id, file_id, result_file_id FROM prx_410_reads
             WHERE expires_at <= now() ORDER BY expires_at, id LIMIT :limit',
            [':limit' => max(1, $limit)]);
    }

    /** Все файлы, на которые ссылаются строки из списка (для сборки сирот). */
    public static function referenced_files(array $ids): array
    {
        $list = implode(', ', array_map('intval', $ids));
        if ($list === '') return [];
        return array_column(Prx_Db::select(
            'SELECT file_id FROM prx_410_reads WHERE file_id IN ('.$list.')
             UNION SELECT result_file_id FROM prx_410_reads WHERE result_file_id IN ('.$list.')'), 'file_id');
    }

    public static function delete_one(int $id): int
    {
        return Prx_Db::execute('DELETE FROM prx_410_reads WHERE id = :id', [':id' => $id]);
    }
}
