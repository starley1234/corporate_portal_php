<?php defined('SYSPATH') or die('No direct script access.');

/** Планы: файлы, абзацы, факты, ячейки, правки и версии. Удаление плана удаляет всё. */
class pgMigration_Prx_407_002_Plans extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_407_plans (
    id BIGSERIAL PRIMARY KEY,
    owner_id BIGINT NOT NULL CHECK (owner_id <> 0),
    template_id VARCHAR(64) NOT NULL REFERENCES prx_407_templates(id),
    title VARCHAR(300) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT 'ingest' CHECK (status IN ('ingest','facts','fill','review','approved','failed')),
    error_code VARCHAR(64) NULL,
    dossier JSONB NOT NULL DEFAULT '{}',
    dossier_edited BOOLEAN NOT NULL DEFAULT FALSE,
    warnings JSONB NOT NULL DEFAULT '[]',
    version INTEGER NOT NULL DEFAULT 0 CHECK (version >= 0),
    approved_by BIGINT NULL,
    approved_at TIMESTAMPTZ NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    expires_at TIMESTAMPTZ NOT NULL
);
CREATE INDEX IF NOT EXISTS prx_407_plans_owner ON prx_407_plans (owner_id, id DESC);
CREATE INDEX IF NOT EXISTS prx_407_plans_expiry ON prx_407_plans (expires_at);
CREATE INDEX IF NOT EXISTS prx_407_plans_active ON prx_407_plans (id) WHERE status IN ('ingest','facts','fill');

CREATE TABLE IF NOT EXISTS prx_407_files (
    id BIGSERIAL PRIMARY KEY,
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    no SMALLINT NOT NULL CHECK (no > 0),
    file_id BIGINT NOT NULL,
    name VARCHAR(255) NOT NULL,
    format VARCHAR(8) NOT NULL CHECK (format IN ('pdf','docx','xlsx','txt')),
    sha256 CHAR(64) NOT NULL CHECK (sha256 ~ '^[a-f0-9]{64}$'),
    pages INTEGER NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','ready','failed')),
    error_code VARCHAR(64) NULL,
    UNIQUE (plan_id, no),
    UNIQUE (plan_id, sha256)
);
CREATE INDEX IF NOT EXISTS prx_407_files_file ON prx_407_files (file_id);

CREATE TABLE IF NOT EXISTS prx_407_paragraphs (
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    file_no SMALLINT NOT NULL,
    no INTEGER NOT NULL CHECK (no > 0),
    page INTEGER NULL,
    locator VARCHAR(100) NULL,
    text TEXT NOT NULL,
    PRIMARY KEY (plan_id, file_no, no)
);

CREATE TABLE IF NOT EXISTS prx_407_chunks (
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    file_no SMALLINT NOT NULL,
    no INTEGER NOT NULL,
    first_paragraph INTEGER NOT NULL,
    last_paragraph INTEGER NOT NULL CHECK (last_paragraph >= first_paragraph),
    tokens INTEGER NOT NULL,
    vector TEXT NULL,
    vector_model VARCHAR(200) NULL,
    PRIMARY KEY (plan_id, file_no, no)
);

-- Векторы строк формы общие для всех планов: описание строк не секретно.
CREATE TABLE IF NOT EXISTS prx_407_row_vectors (
    template_id VARCHAR(64) NOT NULL,
    row_key VARCHAR(64) NOT NULL,
    model VARCHAR(200) NOT NULL,
    text_sha256 CHAR(64) NOT NULL,
    vector TEXT NOT NULL,
    PRIMARY KEY (template_id, row_key, model),
    FOREIGN KEY (template_id, row_key) REFERENCES prx_407_form_rows(template_id, row_key) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS prx_407_steps (
    id BIGSERIAL PRIMARY KEY,
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    kind VARCHAR(8) NOT NULL CHECK (kind IN ('ingest','facts','fill')),
    job_id BIGINT NOT NULL UNIQUE,
    items JSONB NOT NULL,
    status VARCHAR(8) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','done','failed')),
    error_code VARCHAR(64) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    finished_at TIMESTAMPTZ NULL
);
CREATE INDEX IF NOT EXISTS prx_407_steps_plan ON prx_407_steps (plan_id, kind, status);

CREATE TABLE IF NOT EXISTS prx_407_facts (
    id BIGSERIAL PRIMARY KEY,
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    file_no SMALLINT NOT NULL,
    paragraph INTEGER NOT NULL,
    type VARCHAR(16) NOT NULL,
    subject TEXT NOT NULL,
    value TEXT NULL,
    unit VARCHAR(64) NULL,
    product TEXT NULL,
    executor TEXT NULL,
    site TEXT NULL,
    quote TEXT NOT NULL,
    fact_hash CHAR(64) NOT NULL,
    mentions INTEGER NOT NULL DEFAULT 1,
    conflict BOOLEAN NOT NULL DEFAULT FALSE,
    UNIQUE (plan_id, fact_hash)
);

CREATE TABLE IF NOT EXISTS prx_407_plan_rows (
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    row_key VARCHAR(64) NOT NULL,
    applicable BOOLEAN NULL,
    executor VARCHAR(300) NULL,
    title VARCHAR(300) NULL,
    source VARCHAR(8) NOT NULL DEFAULT 'auto' CHECK (source IN ('auto','manual')),
    PRIMARY KEY (plan_id, row_key)
);

CREATE TABLE IF NOT EXISTS prx_407_cells (
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    row_key VARCHAR(64) NOT NULL,
    col VARCHAR(8) NOT NULL CHECK (col ~ '^(system|p[1-9])$'),
    value NUMERIC(15,4) NULL CHECK (value >= 0),
    state VARCHAR(16) NOT NULL CHECK (state IN ('from_document','manual','needs_review')),
    reason VARCHAR(32) NULL,
    confidence NUMERIC(4,3) NULL CHECK (confidence BETWEEN 0 AND 1),
    source_value VARCHAR(100) NULL,
    rule VARCHAR(32) NULL,
    evidence JSONB NOT NULL DEFAULT '[]',
    PRIMARY KEY (plan_id, row_key, col),
    CHECK (state = 'needs_review' OR value IS NOT NULL),
    CHECK ((state = 'needs_review') = (reason IS NOT NULL))
);

CREATE TABLE IF NOT EXISTS prx_407_llm_cache (
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    cache_key CHAR(64) NOT NULL,
    answer JSONB NOT NULL,
    PRIMARY KEY (plan_id, cache_key)
);

CREATE TABLE IF NOT EXISTS prx_407_edits (
    id BIGSERIAL PRIMARY KEY,
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    actor_id BIGINT NOT NULL,
    target VARCHAR(80) NOT NULL,
    before_value TEXT NULL,
    after_value TEXT NULL,
    version INTEGER NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS prx_407_edits_plan ON prx_407_edits (plan_id, id DESC);

CREATE TABLE IF NOT EXISTS prx_407_versions (
    plan_id BIGINT NOT NULL REFERENCES prx_407_plans(id) ON DELETE CASCADE,
    version INTEGER NOT NULL CHECK (version > 0),
    snapshot JSONB NOT NULL,
    snapshot_sha256 CHAR(64) NOT NULL,
    created_by BIGINT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (plan_id, version)
);
SQL);
    }

    public function down()
    {
        $this->run_query('DROP TABLE IF EXISTS prx_407_versions, prx_407_edits, prx_407_llm_cache, prx_407_cells, prx_407_plan_rows, prx_407_facts, prx_407_steps, prx_407_row_vectors, prx_407_chunks, prx_407_paragraphs, prx_407_files, prx_407_plans');
    }
}
