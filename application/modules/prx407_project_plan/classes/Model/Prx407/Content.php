<?php defined('SYSPATH') or die('No direct script access.');

/** Содержимое документов: абзацы, чанки, векторы, факты. В журнал не выводить. */
final class Model_Prx407_Content
{
    /** @param array<int, array{no:int, page:?int, locator:?string, text:string}> $rows */
    public static function replace_paragraphs(int $plan, int $file_no, array $rows): void
    {
        Prx_Db::execute('DELETE FROM prx_407_paragraphs WHERE plan_id = :plan AND file_no = :file', [':plan' => $plan, ':file' => $file_no]);
        Prx_Db::execute(
            'INSERT INTO prx_407_paragraphs (plan_id, file_no, no, page, locator, text) '
            .'SELECT :plan, :file, x.no, x.page, x.locator, x.text FROM jsonb_to_recordset(:rows::jsonb) AS x(no int, page int, locator text, text text)',
            [':plan' => $plan, ':file' => $file_no, ':rows' => Model_Prx407_Plan::json($rows)]);
    }

    public static function replace_chunks(int $plan, int $file_no, array $chunks): void
    {
        Prx_Db::execute('DELETE FROM prx_407_chunks WHERE plan_id = :plan AND file_no = :file', [':plan' => $plan, ':file' => $file_no]);
        Prx_Db::execute(
            'INSERT INTO prx_407_chunks (plan_id, file_no, no, first_paragraph, last_paragraph, tokens) '
            .'SELECT :plan, :file, x.no, x.first, x.last, x.tokens FROM jsonb_to_recordset(:rows::jsonb) AS x(no int, first int, last int, tokens int)',
            [':plan' => $plan, ':file' => $file_no, ':rows' => Model_Prx407_Plan::json($chunks)]);
    }

    public static function paragraphs(int $plan): array
    {
        return Prx_Db::select('SELECT file_no, no, page, locator, text FROM prx_407_paragraphs WHERE plan_id = :plan ORDER BY file_no, no', [':plan' => $plan]);
    }

    /** Абзацы чанка с соседями сверху: заголовок таблицы часто остаётся в предыдущем чанке. */
    public static function range(int $plan, int $file_no, int $first, int $last): array
    {
        return Prx_Db::select('SELECT file_no, no, page, locator, text FROM prx_407_paragraphs WHERE plan_id = :plan AND file_no = :file AND no BETWEEN :first AND :last ORDER BY no',
            [':plan' => $plan, ':file' => $file_no, ':first' => $first, ':last' => $last]);
    }

    public static function chunks(int $plan): array
    {
        return Prx_Db::select('SELECT file_no, no, first_paragraph, last_paragraph, tokens, vector, vector_model FROM prx_407_chunks WHERE plan_id = :plan ORDER BY file_no, no', [':plan' => $plan]);
    }

    public static function chunk(int $plan, int $file_no, int $no): ?array
    {
        return Prx_Db::one('SELECT file_no, no, first_paragraph, last_paragraph FROM prx_407_chunks WHERE plan_id = :plan AND file_no = :file AND no = :no',
            [':plan' => $plan, ':file' => $file_no, ':no' => $no]);
    }

    public static function set_vector(int $plan, int $file_no, int $no, string $vector, string $model): void
    {
        Prx_Db::execute('UPDATE prx_407_chunks SET vector = :vector, vector_model = :model WHERE plan_id = :plan AND file_no = :file AND no = :no',
            [':plan' => $plan, ':file' => $file_no, ':no' => $no, ':vector' => $vector, ':model' => $model]);
    }

    public static function row_vectors(string $template): array
    {
        return Prx_Db::select('SELECT row_key, model, text_sha256, vector FROM prx_407_row_vectors WHERE template_id = :template', [':template' => $template]);
    }

    public static function save_row_vector(string $template, string $key, string $model, string $sha, string $vector): void
    {
        Prx_Db::execute(
            'INSERT INTO prx_407_row_vectors (template_id, row_key, model, text_sha256, vector) VALUES (:template, :key, :model, :sha, :vector) '
            .'ON CONFLICT (template_id, row_key, model) DO UPDATE SET text_sha256 = EXCLUDED.text_sha256, vector = EXCLUDED.vector',
            [':template' => $template, ':key' => $key, ':model' => $model, ':sha' => $sha, ':vector' => $vector]);
    }

    public static function add_fact(int $plan, array $fact): void
    {
        Prx_Db::execute(
            'INSERT INTO prx_407_facts (plan_id, file_no, paragraph, type, subject, value, unit, product, executor, site, quote, fact_hash) '
            .'VALUES (:plan, :file, :paragraph, :type, :subject, :value, :unit, :product, :executor, :site, :quote, :hash) '
            .'ON CONFLICT (plan_id, fact_hash) DO UPDATE SET mentions = prx_407_facts.mentions + 1',
            [':plan' => $plan, ':file' => $fact['file_no'], ':paragraph' => $fact['paragraph'], ':type' => $fact['type'], ':subject' => $fact['subject'],
             ':value' => $fact['value'], ':unit' => $fact['unit'], ':product' => $fact['product'], ':executor' => $fact['executor'],
             ':site' => $fact['site'], ':quote' => $fact['quote'], ':hash' => $fact['hash']]);
    }

    public static function facts(int $plan): array
    {
        return Prx_Db::select('SELECT f.id, f.file_no, f.paragraph, p.page, p.locator, f.type, f.subject, f.value, f.unit, f.product, f.executor, f.site, f.quote, f.mentions, f.conflict '
            .'FROM prx_407_facts f LEFT JOIN prx_407_paragraphs p ON p.plan_id = f.plan_id AND p.file_no = f.file_no AND p.no = f.paragraph '
            .'WHERE f.plan_id = :plan ORDER BY f.file_no, f.paragraph, f.id', [':plan' => $plan]);
    }

    /** Одно и то же с разными числами — конфликт; решает его человек, а не код. */
    public static function mark_conflicts(int $plan, array $ids): void
    {
        Prx_Db::execute('UPDATE prx_407_facts SET conflict = (id = ANY(:ids::bigint[])) WHERE plan_id = :plan',
            [':plan' => $plan, ':ids' => '{'.implode(',', array_map('intval', $ids)).'}']);
    }
}
