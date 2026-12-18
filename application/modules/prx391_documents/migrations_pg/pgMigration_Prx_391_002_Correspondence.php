<?php defined('SYSPATH') or die('No direct script access.');

class pgMigration_Prx_391_002_Correspondence extends pgMigration
{
    public function up()
    {
        $this->run_query("INSERT INTO prx_391_types(code,title,sort) VALUES
            ('official_letter','Официальное письмо',71), ('request','Запрос',72),
            ('closing_document','Закрывающий документ',73), ('act','Акт выполненных работ',74),
            ('upd','Универсальный передаточный документ',75) ON CONFLICT DO NOTHING");
    }

    public function down()
    {
        // Не удаляем виды: они могут быть настроены до миграции или уже использоваться.
    }
}
