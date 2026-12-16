<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Схема модуля: одна таблица журнала примеров.
 *
 * Правила: имя таблицы — `prx_<id>_*`, миграция идемпотентна (IF NOT EXISTS),
 * после первого релиза применённую миграцию не меняют — добавляют следующую.
 */
class pgMigration_Prx_412_001_Example extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_412_examples (
    id BIGSERIAL PRIMARY KEY,
    note TEXT NOT NULL CHECK (length(note) BETWEEN 1 AND 500),
    created_by BIGINT NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS prx_412_examples_author ON prx_412_examples (created_by, id DESC);
SQL);
    }

    public function down()
    {
        $this->run_query('DROP TABLE IF EXISTS prx_412_examples;');
    }
}
