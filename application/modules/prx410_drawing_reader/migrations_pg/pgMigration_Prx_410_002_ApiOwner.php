<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Владелец задания из машинного API: ключ prx150 вместо пользователя.
 *
 * ID ключа и ID сотрудника — разные пространства, поэтому владелец хранится в
 * двух колонках и ровно одна из них заполнена. Миграция 001 не меняется.
 */
class pgMigration_Prx_410_002_ApiOwner extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
ALTER TABLE prx_410_reads ADD COLUMN IF NOT EXISTS api_client_id BIGINT;
ALTER TABLE prx_410_reads ALTER COLUMN created_by DROP NOT NULL;
ALTER TABLE prx_410_reads DROP CONSTRAINT IF EXISTS prx_410_reads_api_client_id_check;
ALTER TABLE prx_410_reads ADD CONSTRAINT prx_410_reads_api_client_id_check CHECK (api_client_id IS NULL OR api_client_id > 0);
ALTER TABLE prx_410_reads DROP CONSTRAINT IF EXISTS prx_410_reads_created_by_check;
ALTER TABLE prx_410_reads ADD CONSTRAINT prx_410_reads_created_by_check CHECK (created_by IS NULL OR created_by > 0);
ALTER TABLE prx_410_reads DROP CONSTRAINT IF EXISTS prx_410_reads_owner_check;
ALTER TABLE prx_410_reads ADD CONSTRAINT prx_410_reads_owner_check CHECK ((created_by IS NULL) <> (api_client_id IS NULL));
CREATE INDEX IF NOT EXISTS prx_410_reads_api_client ON prx_410_reads (api_client_id, id DESC);
SQL);
    }

    public function down()
    {
        $this->run_query(<<<'SQL'
DELETE FROM prx_410_reads WHERE created_by IS NULL;
DROP INDEX IF EXISTS prx_410_reads_api_client;
ALTER TABLE prx_410_reads DROP CONSTRAINT IF EXISTS prx_410_reads_owner_check;
ALTER TABLE prx_410_reads DROP CONSTRAINT IF EXISTS prx_410_reads_created_by_check;
ALTER TABLE prx_410_reads ALTER COLUMN created_by SET NOT NULL;
ALTER TABLE prx_410_reads ADD CONSTRAINT prx_410_reads_created_by_check CHECK (created_by > 0);
ALTER TABLE prx_410_reads DROP COLUMN IF EXISTS api_client_id;
SQL);
    }
}
