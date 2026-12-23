<?php defined('SYSPATH') or die('No direct script access.');

/** Запросы к нормализованному шаблону. Только чтение: пишет миграция. */
final class Model_Prx407_Template
{
    public static function find(string $id): ?array
    {
        return Prx_Db::one('SELECT id, title, source_file, source_sha256 FROM prx_407_templates WHERE id = :id', [':id' => $id]);
    }

    public static function rows(string $id): array
    {
        return Prx_Db::select(
            'SELECT row_key, form, code, title, parent_key, kind, unit, stage, executor, is_placeholder, '
            .'to_json(platforms)::text AS platforms, sheet_row '
            .'FROM prx_407_form_rows WHERE template_id = :id ORDER BY position',
            [':id' => $id]
        );
    }

    public static function terms(string $id): array
    {
        return Prx_Db::select(
            'SELECT row_key, source_key, factor_key FROM prx_407_form_terms WHERE template_id = :id ORDER BY position',
            [':id' => $id]
        );
    }

    /** Слова для поиска: синонимы строки, названия связанных пунктов, их вложенных работ и синонимы. */
    public static function vocabulary(string $id): array
    {
        return Prx_Db::select(
            'WITH RECURSIVE tree AS ('
            .' SELECT l.row_key, w.code, w.title, w.phases, r.stage FROM prx_407_form_row_works l'
            .' JOIN prx_407_works w ON w.template_id = l.template_id AND w.code = l.work_code'
            .' JOIN prx_407_form_rows r ON r.template_id = l.template_id AND r.row_key = l.row_key'
            .' WHERE l.template_id = :id'
            .' UNION ALL'
            .' SELECT t.row_key, w.code, w.title, w.phases, t.stage FROM tree t'
            .' JOIN prx_407_works w ON w.template_id = :id AND w.parent_code = t.code)'
            // Вложенная работа чужого этапа строке не подходит: «ведомость ЭТП» не описывает РКД.
            .' SELECT row_key, title AS term FROM tree WHERE phases = \'{}\' OR stage = ANY(phases) OR stage NOT IN (\'ep\',\'tp\',\'rkd\')'
            .' UNION SELECT t.row_key, s.term FROM tree t JOIN prx_407_synonyms s ON s.template_id = :id AND s.target = \'work\' AND s.target_key = t.code'
            .' UNION SELECT target_key, term FROM prx_407_synonyms WHERE template_id = :id AND target = \'row\'',
            [':id' => $id]
        );
    }

    public static function works(string $id): array
    {
        return Prx_Db::select(
            'SELECT code, parent_code, level, title, to_json(phases)::text AS phases, to_json(platforms)::text AS platforms '
            .'FROM prx_407_works WHERE template_id = :id ORDER BY position',
            [':id' => $id]
        );
    }

    public static function fixes(string $id): array
    {
        return Prx_Db::select(
            'SELECT rule_id, status, sheet, cells, problem, decision FROM prx_407_template_fixes WHERE template_id = :id ORDER BY rule_id',
            [':id' => $id]
        );
    }
}
