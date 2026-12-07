<?php defined('SYSPATH') or die('No direct script access.');

/**
 * prx400_specflow: откуда взялся раздел строки.
 *
 * section_source = 'document' — заголовок раздела напечатан рядом со строкой;
 * 'inherited' — заголовок остался на прошлом листе (продолжение таблицы),
 * строка унаследовала раздел. Нужен, чтобы: (1) оператор видел, что раздел
 * не подтверждён на этом листе; (2) пересчёт флагов после правки не терял
 * признак; (3) XML/JSON отдавали это явно, а не угадывали по номеру листа.
 * DEFAULT 'document' — старые строки считаются «раздел рядом со строкой».
 */
class pgMigration_Prx_400_010_SectionSource extends pgMigration
{
    public function up()
    {
        $this->run_query("ALTER TABLE prx_400_rows ADD COLUMN IF NOT EXISTS section_source VARCHAR(16) NOT NULL DEFAULT 'document'");
        $this->run_query("ALTER TABLE prx_400_rows DROP CONSTRAINT IF EXISTS prx_400_rows_section_source_check");
        $this->run_query("ALTER TABLE prx_400_rows ADD CONSTRAINT prx_400_rows_section_source_check
            CHECK (section_source IN ('document', 'inherited'))");
    }

    public function down()
    {
        $this->run_query('ALTER TABLE prx_400_rows DROP CONSTRAINT IF EXISTS prx_400_rows_section_source_check');
        $this->run_query('ALTER TABLE prx_400_rows DROP COLUMN IF EXISTS section_source');
    }
}
