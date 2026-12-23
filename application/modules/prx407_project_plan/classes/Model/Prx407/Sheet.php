<?php defined('SYSPATH') or die('No direct script access.');

/** Заполнение плана: решения по строкам, ячейки, кэш LLM, правки, версии. */
final class Model_Prx407_Sheet
{
    public static function rows(int $plan): array
    {
        return Prx_Db::select('SELECT row_key, applicable, executor, title, source FROM prx_407_plan_rows WHERE plan_id = :plan', [':plan' => $plan]);
    }

    public static function cells(int $plan): array
    {
        return Prx_Db::select('SELECT row_key, col, value, state, reason, confidence, source_value, rule, evidence::text AS evidence FROM prx_407_cells WHERE plan_id = :plan', [':plan' => $plan]);
    }

    /** Ручные решения переживают повторное заполнение. */
    public static function clear_auto(int $plan): void
    {
        Prx_Db::execute('DELETE FROM prx_407_cells WHERE plan_id = :plan AND state <> \'manual\'', [':plan' => $plan]);
        Prx_Db::execute('DELETE FROM prx_407_plan_rows WHERE plan_id = :plan AND source = \'auto\'', [':plan' => $plan]);
    }

    public static function save_row(int $plan, string $key, ?bool $applicable, ?string $executor, ?string $title, string $source): void
    {
        Prx_Db::execute(
            'INSERT INTO prx_407_plan_rows (plan_id, row_key, applicable, executor, title, source) '
            .'VALUES (:plan, :key, :applicable::boolean, :executor, :title, :source) '
            .'ON CONFLICT (plan_id, row_key) DO UPDATE SET applicable = EXCLUDED.applicable, executor = EXCLUDED.executor, title = EXCLUDED.title, source = EXCLUDED.source '
            // Воркер не перезаписывает решение человека.
            .'WHERE prx_407_plan_rows.source = \'auto\' OR EXCLUDED.source = \'manual\'',
            [':plan' => $plan, ':key' => $key, ':applicable' => $applicable === NULL ? NULL : ($applicable ? 't' : 'f'),
             ':executor' => $executor, ':title' => $title, ':source' => $source]);
    }

    public static function save_cell(int $plan, string $key, string $col, array $cell): void
    {
        Prx_Db::execute(
            'INSERT INTO prx_407_cells (plan_id, row_key, col, value, state, reason, confidence, source_value, rule, evidence) '
            .'VALUES (:plan, :key, :col, :value::numeric, :state, :reason, :confidence::numeric, :source_value, :rule, :evidence::jsonb) '
            .'ON CONFLICT (plan_id, row_key, col) DO UPDATE SET value = EXCLUDED.value, state = EXCLUDED.state, reason = EXCLUDED.reason, '
            .'confidence = EXCLUDED.confidence, source_value = EXCLUDED.source_value, rule = EXCLUDED.rule, evidence = EXCLUDED.evidence '
            .'WHERE prx_407_cells.state <> \'manual\' OR EXCLUDED.state = \'manual\'',
            [':plan' => $plan, ':key' => $key, ':col' => $col, ':value' => $cell['value'], ':state' => $cell['state'], ':reason' => $cell['reason'] ?? NULL,
             ':confidence' => isset($cell['confidence']) ? sprintf('%.3F', $cell['confidence']) : NULL, ':source_value' => $cell['source_value'] ?? NULL,
             ':rule' => $cell['rule'] ?? NULL, ':evidence' => Model_Prx407_Plan::json($cell['evidence'] ?? [])]);
    }

    public static function delete_cell(int $plan, string $key, string $col): void
    {
        Prx_Db::execute('DELETE FROM prx_407_cells WHERE plan_id = :plan AND row_key = :key AND col = :col', [':plan' => $plan, ':key' => $key, ':col' => $col]);
    }

    public static function delete_columns_except(int $plan, array $columns): void
    {
        Prx_Db::execute('DELETE FROM prx_407_cells WHERE plan_id = :plan AND NOT (col = ANY(:cols::text[]))', [':plan' => $plan, ':cols' => '{'.implode(',', $columns).'}']);
    }

    public static function cached(int $plan, array $keys): array
    {
        if ($keys === []) return [];
        $rows = Prx_Db::select('SELECT cache_key, answer::text AS answer FROM prx_407_llm_cache WHERE plan_id = :plan AND cache_key = ANY(:keys::text[])',
            [':plan' => $plan, ':keys' => '{'.implode(',', $keys).'}']);
        return array_column($rows, 'answer', 'cache_key');
    }

    public static function cache(int $plan, string $key, array $answer): void
    {
        Prx_Db::execute('INSERT INTO prx_407_llm_cache (plan_id, cache_key, answer) VALUES (:plan, :key, :answer::jsonb) ON CONFLICT DO NOTHING',
            [':plan' => $plan, ':key' => $key, ':answer' => Model_Prx407_Plan::json($answer)]);
    }

    public static function log_edit(int $plan, int $actor, string $target, ?string $before, ?string $after, int $version): void
    {
        Prx_Db::execute('INSERT INTO prx_407_edits (plan_id, actor_id, target, before_value, after_value, version) VALUES (:plan, :actor, :target, :before, :after, :version)',
            [':plan' => $plan, ':actor' => $actor, ':target' => $target, ':before' => $before, ':after' => $after, ':version' => $version]);
    }

    public static function edits(int $plan, int $limit): array
    {
        return Prx_Db::select('SELECT actor_id, target, before_value, after_value, version, created_at FROM prx_407_edits WHERE plan_id = :plan ORDER BY id DESC LIMIT :limit',
            [':plan' => $plan, ':limit' => $limit]);
    }

    public static function insert_version(int $plan, int $version, string $snapshot, int $by): void
    {
        Prx_Db::execute('INSERT INTO prx_407_versions (plan_id, version, snapshot, snapshot_sha256, created_by) VALUES (:plan, :version, :snapshot::jsonb, :sha, :by)',
            [':plan' => $plan, ':version' => $version, ':snapshot' => $snapshot, ':sha' => hash('sha256', $snapshot), ':by' => $by]);
    }

    public static function version(int $plan, int $version): ?array
    {
        return Prx_Db::one('SELECT version, snapshot::text AS snapshot, created_by, created_at FROM prx_407_versions WHERE plan_id = :plan AND version = :version', [':plan' => $plan, ':version' => $version]);
    }

    public static function versions(int $plan): array
    {
        return Prx_Db::select('SELECT version, created_by, created_at FROM prx_407_versions WHERE plan_id = :plan ORDER BY version DESC', [':plan' => $plan]);
    }
}
