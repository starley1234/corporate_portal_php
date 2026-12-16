<?php defined('SYSPATH') or die('No direct script access.');
class pgMigration_Prx_304_001_QuestionSets extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_304_question_sets (
    job_id BIGINT PRIMARY KEY,
    owner_id BIGINT NOT NULL,
    source_file_id BIGINT NOT NULL,
    source_type VARCHAR(8) NOT NULL CHECK (source_type IN ('text','pdf','docx')),
    request_key CHAR(64) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','succeeded','failed')),
    result JSONB NULL,
    error_code VARCHAR(64) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    expires_at TIMESTAMPTZ NOT NULL,
    UNIQUE (owner_id, request_key)
);
CREATE INDEX IF NOT EXISTS prx_304_question_sets_expiry ON prx_304_question_sets (expires_at, job_id);
CREATE INDEX IF NOT EXISTS prx_304_question_sets_owner ON prx_304_question_sets (owner_id, job_id DESC);
SQL);
    }
    public function down() { $this->run_query('DROP TABLE IF EXISTS prx_304_question_sets;'); }
}
