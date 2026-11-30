<?php defined('SYSPATH') or die('No direct script access.');

/** prx_447_stages: этапы прогона; job_id — задача prx120 (URL воркера несёт job_id). */
class Model_Prx447_Stage {

    public static function insert(array $data): array
    {
        $row = Prx_Db::one(
            'INSERT INTO prx_447_stages (run_id, kind, label, params, source_stage_id, template_id, created_by)
             VALUES (:run, :kind, :label, CAST(:params AS JSONB), :source, :tpl, :by) RETURNING *',
            [
                ':run' => (int) $data['run_id'],
                ':kind' => (string) $data['kind'],
                ':label' => (string) $data['label'],
                ':params' => json_encode($data['params'] ?: new stdClass, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ':source' => $data['source_stage_id'] ?: NULL,
                ':tpl' => $data['template_id'] ?: NULL,
                ':by' => (int) $data['created_by'],
            ]);
        if ( ! is_array($row)) throw new RuntimeException('prx447: INSERT stage без RETURNING');

        return $row;
    }

    public static function set_job(int $id, int $job_id): void
    {
        Prx_Db::execute('UPDATE prx_447_stages SET job_id = :job WHERE id = :id', [':id' => $id, ':job' => $job_id]);
    }

    public static function get(int $id): ?array
    {
        return Prx_Db::one('SELECT * FROM prx_447_stages WHERE id = :id', [':id' => $id]);
    }

    public static function get_by_job(int $job_id): ?array
    {
        return Prx_Db::one('SELECT * FROM prx_447_stages WHERE job_id = :job', [':job' => $job_id]);
    }

    public static function lock(int $id): ?array
    {
        return Prx_Db::one('SELECT * FROM prx_447_stages WHERE id = :id FOR UPDATE', [':id' => $id]);
    }

    public static function for_run(int $run_id): array
    {
        return Prx_Db::select('SELECT * FROM prx_447_stages WHERE run_id = :run ORDER BY id', [':run' => $run_id]);
    }

    public static function count_for_run(int $run_id): int
    {
        return (int) (Prx_Db::one('SELECT count(*) AS c FROM prx_447_stages WHERE run_id = :run', [':run' => $run_id])['c'] ?? 0);
    }

    public static function mark_running(int $id): void
    {
        Prx_Db::execute('UPDATE prx_447_stages SET status = \'running\', started_at = coalesce(started_at, now())
             WHERE id = :id AND status IN (\'queued\', \'running\')', [':id' => $id]);
    }

    public static function finish(int $id, ?int $result_file_id, array $summary): void
    {
        Prx_Db::execute(
            'UPDATE prx_447_stages SET status = \'done\', result_file_id = :file, summary = CAST(:summary AS JSONB),
                    error_code = NULL, finished_at = now() WHERE id = :id',
            [':id' => $id, ':file' => $result_file_id,
             ':summary' => json_encode($summary ?: new stdClass, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    public static function fail(int $id, string $code): void
    {
        Prx_Db::execute('UPDATE prx_447_stages SET status = \'failed\', error_code = :code, finished_at = now()
             WHERE id = :id AND status IN (\'queued\', \'running\')', [':id' => $id, ':code' => $code]);
    }

    /** Артефакты этапов прогона (для уборки после удаления). */
    public static function files_for_run(int $run_id): array
    {
        return array_map('intval', array_column(Prx_Db::select(
            'SELECT result_file_id FROM prx_447_stages WHERE run_id = :run AND result_file_id IS NOT NULL',
            [':run' => $run_id]), 'result_file_id'));
    }
}
