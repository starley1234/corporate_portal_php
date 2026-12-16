<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Model — только запросы (Д8): один публичный метод = один запрос, `:param`.
 * Какие модули проверять, порядок проверок и текст — это Service_Prx413_*.
 */
class Model_Prx413_Selfcheck
{
    /** @return array<string, bool> выбранные модули: имя => включён */
    public static function selections(): array
    {
        $rows = Prx_Db::select('SELECT module_name, enabled FROM prx_413_selections');

        $out = [];
        foreach ($rows as $row)
        {
            $out[(string) $row['module_name']] = in_array((string) $row['enabled'], ['t', '1', 'true', 'TRUE'], TRUE);
        }

        return $out;
    }

    /** Сохранить галочку модуля (повторное сохранение обновляет строку). */
    public static function save_selection(string $module, bool $enabled, int $actor_id): int
    {
        return Prx_Db::execute(
            'INSERT INTO prx_413_selections (module_name, enabled, updated_by)
             VALUES (:module, :enabled::boolean, :actor)
             ON CONFLICT (module_name) DO UPDATE
                SET enabled = EXCLUDED.enabled, updated_by = EXCLUDED.updated_by, updated_at = now()',
            [
                ':module'  => $module,
                ':enabled' => $enabled ? 'true' : 'false',
                ':actor'   => $actor_id,
            ]);
    }

    /** Новый прогон в состоянии running; возвращает id. */
    public static function insert_run(int $actor_id, int $modules_total): int
    {
        $row = Prx_Db::one(
            'INSERT INTO prx_413_runs (started_by, modules_total)
             VALUES (:actor, :total)
             RETURNING id',
            [':actor' => $actor_id, ':total' => max(0, $modules_total)]);

        return $row ? (int) $row['id'] : 0;
    }

    /** Итог прогона: статус, счётчики, длительность. */
    public static function finish_run(int $run_id, array $counters, int $duration_ms): int
    {
        return Prx_Db::execute(
            'UPDATE prx_413_runs
                SET status = :status, checks_total = :total,
                    checks_ok = :ok, checks_warn = :warn, checks_fail = :fail,
                    duration_ms = :duration
              WHERE id = :id AND status = \'running\'',
            [
                ':id'       => $run_id,
                ':status'   => (string) $counters['status'],
                ':total'    => (int) $counters['total'],
                ':ok'       => (int) $counters['ok'],
                ':warn'     => (int) $counters['warn'],
                ':fail'     => (int) $counters['fail'],
                ':duration' => max(0, $duration_ms),
            ]);
    }

    /** Одна строка результата проверки. */
    public static function insert_item(int $run_id, string $module, string $key, string $title, string $status, string $message, int $duration_ms): int
    {
        return Prx_Db::execute(
            'INSERT INTO prx_413_run_items (run_id, module_name, check_key, title, status, message, duration_ms)
             VALUES (:run, :module, :key, :title, :status, :message, :duration)',
            [
                ':run'      => $run_id,
                ':module'   => $module,
                ':key'      => $key,
                ':title'    => $title,
                ':status'   => $status,
                ':message'  => $message,
                ':duration' => max(0, $duration_ms),
            ]);
    }

    /** Прогон по id или NULL. */
    public static function run(int $run_id): ?array
    {
        return Prx_Db::one(
            'SELECT id, started_by, status, modules_total, checks_total, checks_ok, checks_warn,
                    checks_fail, duration_ms, created_at
               FROM prx_413_runs WHERE id = :id',
            [':id' => $run_id]);
    }

    /** Результаты прогона в порядке записи. */
    public static function items(int $run_id): array
    {
        return Prx_Db::select(
            'SELECT module_name, check_key, title, status, message, duration_ms
               FROM prx_413_run_items WHERE run_id = :id ORDER BY id',
            [':id' => $run_id]);
    }

    /** Последние прогоны — для страницы и истории. */
    public static function recent_runs(int $limit = 10): array
    {
        return Prx_Db::select(
            'SELECT id, started_by, status, modules_total, checks_total, checks_ok, checks_warn,
                    checks_fail, duration_ms, created_at
               FROM prx_413_runs ORDER BY id DESC LIMIT :limit',
            [':limit' => max(1, $limit)]);
    }

    /** Оставить только последние N прогонов; результаты уходят каскадом. */
    public static function delete_runs_beyond(int $keep): int
    {
        return Prx_Db::execute(
            'DELETE FROM prx_413_runs
              WHERE id NOT IN (SELECT id FROM prx_413_runs ORDER BY id DESC LIMIT :keep)',
            [':keep' => max(1, $keep)]);
    }
}
