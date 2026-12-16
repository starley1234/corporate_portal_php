<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Схема самопроверки: набор галочек администратора и история прогонов.
 *
 * Прогон хранится вместе с результатами проверок: через месяц нужно понимать,
 * что именно было проверено и что ответило, а не только «успешно».
 * Старые прогоны удаляются пачкой (RETENTION_RUNS), результаты — каскадом.
 */
class pgMigration_Prx_413_001_Selfcheck extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_413_selections (
    module_name VARCHAR(64) PRIMARY KEY,
    enabled BOOLEAN NOT NULL DEFAULT TRUE,
    updated_by BIGINT NOT NULL DEFAULT 0,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS prx_413_runs (
    id BIGSERIAL PRIMARY KEY,
    started_by BIGINT NOT NULL DEFAULT 0,
    status VARCHAR(16) NOT NULL DEFAULT 'running'
        CHECK (status IN ('running', 'passed', 'warning', 'failed', 'error')),
    modules_total INTEGER NOT NULL DEFAULT 0,
    checks_total INTEGER NOT NULL DEFAULT 0,
    checks_ok INTEGER NOT NULL DEFAULT 0,
    checks_warn INTEGER NOT NULL DEFAULT 0,
    checks_fail INTEGER NOT NULL DEFAULT 0,
    duration_ms INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS prx_413_run_items (
    id BIGSERIAL PRIMARY KEY,
    run_id BIGINT NOT NULL REFERENCES prx_413_runs (id) ON DELETE CASCADE,
    module_name VARCHAR(64) NOT NULL,
    check_key VARCHAR(64) NOT NULL,
    title VARCHAR(200) NOT NULL,
    status VARCHAR(16) NOT NULL CHECK (status IN ('ok', 'warn', 'fail', 'skip')),
    message TEXT NOT NULL DEFAULT '',
    duration_ms INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS prx_413_runs_started ON prx_413_runs (created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS prx_413_run_items_run ON prx_413_run_items (run_id, module_name, id);
SQL);
    }

    public function down()
    {
        $this->run_query('DROP TABLE IF EXISTS prx_413_run_items; DROP TABLE IF EXISTS prx_413_runs; DROP TABLE IF EXISTS prx_413_selections;');
    }
}
