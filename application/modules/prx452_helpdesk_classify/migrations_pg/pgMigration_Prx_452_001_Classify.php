<?php defined('SYSPATH') or die('No direct script access.');

/**
 * prx452: задания классификации заявок. Текст заявки и срезы лежат в prx212
 * (file_id), здесь — только ID, статус и результат (названия выбранных
 * категорий). TTL — expires_at, уборка — prx452:purge.
 */
class pgMigration_Prx_452_001_Classify extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_452_classifications (
    id BIGSERIAL PRIMARY KEY,
    job_id BIGINT NOT NULL UNIQUE,
    owner_id BIGINT NOT NULL,
    file_id BIGINT NOT NULL,
    request_key CHAR(64) NOT NULL,
    input_sha256 CHAR(64) NOT NULL,
    ticket_id BIGINT NOT NULL,
    slices_count INTEGER NOT NULL CHECK (slices_count > 0),
    status VARCHAR(16) NOT NULL DEFAULT 'queued'
        CHECK (status IN ('queued','succeeded','failed')),
    result JSONB NULL,
    error_code VARCHAR(64) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    expires_at TIMESTAMPTZ NOT NULL,
    UNIQUE (owner_id, request_key)
);
CREATE INDEX IF NOT EXISTS prx_452_classifications_expiry ON prx_452_classifications (expires_at, id);
CREATE INDEX IF NOT EXISTS prx_452_classifications_file ON prx_452_classifications (file_id);
CREATE INDEX IF NOT EXISTS prx_452_classifications_owner ON prx_452_classifications (owner_id, id DESC);
SQL);
    }

    public function down()
    {
        $this->run_query('DROP TABLE IF EXISTS prx_452_classifications;');
    }
}
