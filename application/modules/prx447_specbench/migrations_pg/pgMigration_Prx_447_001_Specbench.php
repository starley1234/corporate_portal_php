<?php defined('SYSPATH') or die('No direct script access.');

/**
 * prx447_specbench: прогоны стенда (один PDF), этапы (картинки страниц, OCR,
 * шаблон, LLM) и PNG страниц. Тяжёлые результаты этапов — JSON-артефакты
 * prx212 (result_file_id), в таблице — только сводка для списка.
 */
class pgMigration_Prx_447_001_Specbench extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_447_runs (
    id BIGSERIAL PRIMARY KEY,
    owner_id BIGINT NOT NULL,
    title VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    file_id BIGINT NOT NULL,
    file_sha256 CHAR(64) NOT NULL,
    size_bytes BIGINT NOT NULL,
    pages INT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS prx_447_runs_owner ON prx_447_runs (owner_id, id DESC);

CREATE TABLE IF NOT EXISTS prx_447_stages (
    id BIGSERIAL PRIMARY KEY,
    run_id BIGINT NOT NULL REFERENCES prx_447_runs(id) ON DELETE CASCADE,
    kind VARCHAR(16) NOT NULL CHECK (kind IN ('pages','ocr','template','llm')),
    label VARCHAR(160) NOT NULL,
    params JSONB NOT NULL DEFAULT '{}'::jsonb,
    source_stage_id BIGINT NULL REFERENCES prx_447_stages(id) ON DELETE SET NULL,
    template_id VARCHAR(64) NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'queued'
        CHECK (status IN ('queued','running','done','failed')),
    job_id BIGINT NULL,
    error_code VARCHAR(48) NULL,
    result_file_id BIGINT NULL,
    summary JSONB NOT NULL DEFAULT '{}'::jsonb,
    created_by BIGINT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    started_at TIMESTAMPTZ NULL,
    finished_at TIMESTAMPTZ NULL
);
CREATE INDEX IF NOT EXISTS prx_447_stages_run ON prx_447_stages (run_id, id);
CREATE UNIQUE INDEX IF NOT EXISTS prx_447_stages_job ON prx_447_stages (job_id) WHERE job_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS prx_447_pages (
    run_id BIGINT NOT NULL REFERENCES prx_447_runs(id) ON DELETE CASCADE,
    page INT NOT NULL CHECK (page >= 1),
    file_id BIGINT NOT NULL,
    width INT NOT NULL,
    height INT NOT NULL,
    PRIMARY KEY (run_id, page)
);
SQL);
    }

    public function down()
    {
        $this->run_query('DROP TABLE IF EXISTS prx_447_pages, prx_447_stages, prx_447_runs;');
    }
}
