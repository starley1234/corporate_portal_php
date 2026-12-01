<?php defined('SYSPATH') or die('No direct script access.');

/** Выбор оператора отдельно от template_id последнего успешного результата.
 * NULL — старая запись (сервис читает payload её задачи), '' — явный «авто».
 * Не читаем таблицы очереди: совместимость обеспечивает публичный сервис prx120.
 */
class pgMigration_Prx_400_009_RequestedTemplate extends pgMigration
{
    public function up()
    {
        $this->run_query('ALTER TABLE prx_400_specs ADD COLUMN IF NOT EXISTS requested_template_id VARCHAR(64)');
    }

    public function down()
    {
        $this->run_query('ALTER TABLE prx_400_specs DROP COLUMN IF EXISTS requested_template_id');
    }
}
