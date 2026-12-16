<?php defined('SYSPATH') or die('No direct script access.');
class Model_Prx304_QuestionSet
{
    public static function insert(array $row): int
    {
        return Prx_Db::execute(
            'INSERT INTO prx_304_question_sets (job_id, owner_id, source_file_id, source_type, request_key, status, expires_at) VALUES (:job, :owner, :file, :type, :key, \'queued\', now() + (:ttl * interval \'1 hour\'))',
            [':job' => $row['job_id'], ':owner' => $row['owner_id'], ':file' => $row['file_id'], ':type' => $row['source_type'], ':key' => $row['request_key'], ':ttl' => $row['ttl_hours']]);
    }
    public static function owned(int $job, int $owner): ?array
    {
        return Prx_Db::one('SELECT job_id, status, result, error_code, created_at, expires_at FROM prx_304_question_sets WHERE job_id = :job AND owner_id = :owner AND expires_at > now()', [':job' => $job, ':owner' => $owner]);
    }
    public static function recent(int $owner, int $limit): array
    {
        return Prx_Db::select('SELECT job_id, status, error_code, created_at FROM prx_304_question_sets WHERE owner_id = :owner AND expires_at > now() ORDER BY created_at DESC LIMIT :limit', [':owner' => $owner, ':limit' => max(1, min(20, $limit))]);
    }
    public static function for_worker(int $job): ?array
    {
        return Prx_Db::one('SELECT source_file_id, source_type, status FROM prx_304_question_sets WHERE job_id = :job AND expires_at > now()', [':job' => $job]);
    }
    public static function set_result(int $job, string $json): int
    {
        return Prx_Db::execute('UPDATE prx_304_question_sets SET status = \'succeeded\', result = :result::jsonb, error_code = NULL, updated_at = now() WHERE job_id = :job', [':job' => $job, ':result' => $json]);
    }
    public static function set_failed(int $job, string $code): int
    {
        return Prx_Db::execute('UPDATE prx_304_question_sets SET status = \'failed\', error_code = :code, updated_at = now() WHERE job_id = :job', [':job' => $job, ':code' => $code]);
    }
    public static function expired(int $limit): array
    {
        return Prx_Db::select('SELECT job_id, source_file_id FROM prx_304_question_sets WHERE expires_at <= now() ORDER BY expires_at LIMIT :limit', [':limit' => max(1, $limit)]);
    }
    public static function delete_expired(int $job): int
    {
        return Prx_Db::execute('DELETE FROM prx_304_question_sets WHERE job_id = :job AND expires_at <= now()', [':job' => $job]);
    }
}
