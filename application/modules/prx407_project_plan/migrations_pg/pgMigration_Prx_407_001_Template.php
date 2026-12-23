<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Шаблон плана: справочник работ, строки форм, формулы, связи, синонимы, правила.
 * Источник — seed/template.json; XLSX не читается. Повторный запуск обновляет те же строки.
 */
class pgMigration_Prx_407_001_Template extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_407_templates (
    id VARCHAR(64) PRIMARY KEY,
    title TEXT NOT NULL,
    source_file TEXT NOT NULL,
    source_sha256 CHAR(64) NOT NULL CHECK (source_sha256 ~ '^[a-f0-9]{64}$'),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS prx_407_works (
    template_id VARCHAR(64) NOT NULL REFERENCES prx_407_templates(id) ON DELETE CASCADE,
    code VARCHAR(20) NOT NULL,
    parent_code VARCHAR(20) NULL,
    position INTEGER NOT NULL,
    level SMALLINT NOT NULL CHECK (level BETWEEN 1 AND 4),
    title TEXT NOT NULL,
    source_title TEXT NULL,
    unit VARCHAR(16) NOT NULL,
    phases TEXT[] NOT NULL DEFAULT '{}' CHECK (phases <@ ARRAY['ep','tp','rkd']),
    platforms TEXT[] NOT NULL DEFAULT '{}' CHECK (platforms <@ ARRAY['civil','military','ground','sea']),
    source_rows INTEGER[] NOT NULL,
    PRIMARY KEY (template_id, code),
    FOREIGN KEY (template_id, parent_code) REFERENCES prx_407_works(template_id, code) DEFERRABLE INITIALLY DEFERRED
);

CREATE TABLE IF NOT EXISTS prx_407_form_rows (
    template_id VARCHAR(64) NOT NULL REFERENCES prx_407_templates(id) ON DELETE CASCADE,
    row_key VARCHAR(64) NOT NULL,
    form VARCHAR(16) NOT NULL CHECK (form IN ('design','tests','summary')),
    position INTEGER NOT NULL,
    code VARCHAR(20) NOT NULL,
    title TEXT NOT NULL,
    parent_key VARCHAR(64) NULL,
    kind VARCHAR(16) NOT NULL CHECK (kind IN ('heading','input','factor','total','reference','duplicate')),
    unit VARCHAR(16) NULL CHECK (unit IN ('norm_hour','machine_hour','kilo_rub','ratio')),
    stage VARCHAR(16) NULL,
    executor TEXT NULL,
    is_placeholder BOOLEAN NOT NULL DEFAULT FALSE,
    platforms TEXT[] NOT NULL DEFAULT '{}' CHECK (platforms <@ ARRAY['civil','military','ground','sea']),
    sheet_row INTEGER NULL,
    PRIMARY KEY (template_id, row_key),
    FOREIGN KEY (template_id, parent_key) REFERENCES prx_407_form_rows(template_id, row_key) DEFERRABLE INITIALLY DEFERRED,
    CHECK ((kind IN ('heading','duplicate')) OR unit IS NOT NULL)
);

CREATE TABLE IF NOT EXISTS prx_407_form_terms (
    template_id VARCHAR(64) NOT NULL,
    row_key VARCHAR(64) NOT NULL,
    source_key VARCHAR(64) NOT NULL,
    factor_key VARCHAR(64) NOT NULL DEFAULT '',
    position INTEGER NOT NULL,
    PRIMARY KEY (template_id, row_key, source_key, factor_key),
    FOREIGN KEY (template_id, row_key) REFERENCES prx_407_form_rows(template_id, row_key) ON DELETE CASCADE,
    FOREIGN KEY (template_id, source_key) REFERENCES prx_407_form_rows(template_id, row_key) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS prx_407_form_row_works (
    template_id VARCHAR(64) NOT NULL,
    row_key VARCHAR(64) NOT NULL,
    work_code VARCHAR(20) NOT NULL,
    PRIMARY KEY (template_id, row_key, work_code),
    FOREIGN KEY (template_id, row_key) REFERENCES prx_407_form_rows(template_id, row_key) ON DELETE CASCADE,
    FOREIGN KEY (template_id, work_code) REFERENCES prx_407_works(template_id, code) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS prx_407_synonyms (
    template_id VARCHAR(64) NOT NULL REFERENCES prx_407_templates(id) ON DELETE CASCADE,
    target VARCHAR(8) NOT NULL CHECK (target IN ('work','row')),
    target_key VARCHAR(64) NOT NULL,
    term TEXT NOT NULL,
    PRIMARY KEY (template_id, target, target_key, term)
);

CREATE TABLE IF NOT EXISTS prx_407_template_fixes (
    template_id VARCHAR(64) NOT NULL REFERENCES prx_407_templates(id) ON DELETE CASCADE,
    rule_id VARCHAR(8) NOT NULL,
    status VARCHAR(8) NOT NULL CHECK (status IN ('fixed','noted')),
    sheet VARCHAR(16) NOT NULL,
    cells TEXT NOT NULL,
    problem TEXT NOT NULL,
    decision TEXT NOT NULL,
    PRIMARY KEY (template_id, rule_id)
);
SQL);
        $this->seed();
    }

    private function seed(): void
    {
        $json = file_get_contents(APPPATH.'modules/prx407_project_plan/seed/template.json');
        if ($json === FALSE) throw new RuntimeException('prx407: нет seed/template.json');
        json_decode($json, TRUE, 16, JSON_THROW_ON_ERROR);
        // Доллар-кавычка: JSON вставляется как есть, экранировать нечего.
        if (str_contains($json, '$prx407$')) throw new RuntimeException('prx407: недопустимый seed');

        // Один оператор с CTE — одна транзакция: шаблон обновляется целиком или никак.
        $this->run_query(<<<SQL
DO \$body\$
DECLARE
    d JSONB := \$prx407\${$json}\$prx407\$::jsonb;
    t TEXT := d->>'id';
BEGIN
    INSERT INTO prx_407_templates (id, title, source_file, source_sha256)
    VALUES (t, d->>'title', d->'source'->>'file', d->'source'->>'sha256')
    ON CONFLICT (id) DO UPDATE SET title = EXCLUDED.title, source_file = EXCLUDED.source_file, source_sha256 = EXCLUDED.source_sha256;

    INSERT INTO prx_407_works (template_id, code, parent_code, position, level, title, source_title, unit, phases, platforms, source_rows)
    SELECT t, w->>'code', w->>'parent', n, (w->>'level')::int, w->>'title', w->>'source_title', w->>'unit',
           ARRAY(SELECT jsonb_array_elements_text(COALESCE(w->'phases', '[]'))),
           ARRAY(SELECT jsonb_array_elements_text(COALESCE(w->'platforms', '[]'))),
           ARRAY(SELECT jsonb_array_elements_text(w->'source_rows')::int)
    FROM jsonb_array_elements(d->'works') WITH ORDINALITY AS e(w, n)
    ON CONFLICT (template_id, code) DO UPDATE SET parent_code = EXCLUDED.parent_code, position = EXCLUDED.position, level = EXCLUDED.level,
        title = EXCLUDED.title, source_title = EXCLUDED.source_title, unit = EXCLUDED.unit, phases = EXCLUDED.phases,
        platforms = EXCLUDED.platforms, source_rows = EXCLUDED.source_rows;

    INSERT INTO prx_407_form_rows (template_id, row_key, form, position, code, title, parent_key, kind, unit, stage, executor, is_placeholder, platforms, sheet_row)
    SELECT t, r->>'key', r->>'form', n, r->>'code', r->>'title', r->>'parent', r->>'kind', r->>'unit', r->>'stage', r->>'executor',
           COALESCE((r->>'is_placeholder')::boolean, FALSE),
           ARRAY(SELECT jsonb_array_elements_text(COALESCE(r->'platforms', '[]'))), (r->>'sheet_row')::int
    FROM jsonb_array_elements(d->'rows') WITH ORDINALITY AS e(r, n)
    ON CONFLICT (template_id, row_key) DO UPDATE SET form = EXCLUDED.form, position = EXCLUDED.position, code = EXCLUDED.code, title = EXCLUDED.title,
        parent_key = EXCLUDED.parent_key, kind = EXCLUDED.kind, unit = EXCLUDED.unit, stage = EXCLUDED.stage, executor = EXCLUDED.executor,
        is_placeholder = EXCLUDED.is_placeholder, platforms = EXCLUDED.platforms, sheet_row = EXCLUDED.sheet_row;

    DELETE FROM prx_407_form_terms WHERE template_id = t;
    INSERT INTO prx_407_form_terms (template_id, row_key, source_key, factor_key, position)
    SELECT t, x->>0, x->>1, COALESCE(x->>2, ''), n FROM jsonb_array_elements(d->'terms') WITH ORDINALITY AS e(x, n);

    DELETE FROM prx_407_form_row_works WHERE template_id = t;
    INSERT INTO prx_407_form_row_works (template_id, row_key, work_code)
    SELECT t, x->>0, x->>1 FROM jsonb_array_elements(d->'links') AS e(x);

    DELETE FROM prx_407_synonyms WHERE template_id = t;
    INSERT INTO prx_407_synonyms (template_id, target, target_key, term)
    SELECT DISTINCT t, 'work', w->>'code', s FROM jsonb_array_elements(d->'works') AS e(w), jsonb_array_elements_text(COALESCE(w->'synonyms', '[]')) AS s
    UNION
    SELECT DISTINCT t, 'row', r->>'key', s FROM jsonb_array_elements(d->'rows') AS e(r), jsonb_array_elements_text(COALESCE(r->'synonyms', '[]')) AS s;

    DELETE FROM prx_407_template_fixes WHERE template_id = t;
    INSERT INTO prx_407_template_fixes (template_id, rule_id, status, sheet, cells, problem, decision)
    SELECT t, f->>'id', f->>'status', f->>'sheet', f->>'cells', f->>'problem', f->>'decision' FROM jsonb_array_elements(d->'fixes') AS e(f);
END
\$body\$;
SQL);
    }

    public function down()
    {
        $this->run_query('DROP TABLE IF EXISTS prx_407_template_fixes, prx_407_synonyms, prx_407_form_row_works, prx_407_form_terms, prx_407_form_rows, prx_407_works, prx_407_templates');
    }
}
