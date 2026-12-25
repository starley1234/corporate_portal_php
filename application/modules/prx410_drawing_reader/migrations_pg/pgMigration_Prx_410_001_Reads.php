<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Схема чтения чертежей: одна строка на задание.
 *
 * Имя таблицы — prx_<id>_*, миграция идемпотентна. Имя исходного файла не
 * хранится (как в prx395): в БД только владелец, вид, формат и ссылки на файлы.
 * Сводка результата (счётчики) хранится в summary, чтобы список не читал файлы.
 */
class pgMigration_Prx_410_001_Reads extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_410_reads (
    id BIGSERIAL PRIMARY KEY,
    job_id BIGINT UNIQUE,
    created_by BIGINT NOT NULL CHECK (created_by > 0),
    kind TEXT NOT NULL CHECK (kind IN ('assembly', 'electrical')),
    source TEXT NOT NULL CHECK (source IN ('dxf', 'pdf')),
    file_id BIGINT NOT NULL,
    file_sha256 CHAR(64) NOT NULL,
    result_file_id BIGINT,
    summary JSONB,
    expires_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS prx_410_reads_author ON prx_410_reads (created_by, id DESC);
CREATE INDEX IF NOT EXISTS prx_410_reads_expires ON prx_410_reads (expires_at);
SQL);
    }

    public function down()
    {
        $this->run_query('DROP TABLE IF EXISTS prx_410_reads;');
    }
}
