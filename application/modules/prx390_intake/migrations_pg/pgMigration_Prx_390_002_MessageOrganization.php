<?php defined('SYSPATH') or die('No direct script access.');

/** Явная организация конверта; глобальная дедупликация не должна смешивать tenants. */
class pgMigration_Prx_390_002_MessageOrganization extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
ALTER TABLE prx_390_messages
    ADD COLUMN IF NOT EXISTS organization_id BIGINT NULL;

-- До этой миграции хэш был глобально уникальным. Новые сообщения одной
-- организации дедуплицируются в её пределах; неизвестная организация остаётся
-- в отдельной NULL-группе и не поглощает сообщение известного tenant.
DROP INDEX IF EXISTS prx_390_messages_sha256_uniq;
CREATE UNIQUE INDEX IF NOT EXISTS prx_390_messages_sha256_unassigned_uniq
    ON prx_390_messages (sha256) WHERE organization_id IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS prx_390_messages_org_sha256_uniq
    ON prx_390_messages (organization_id, sha256) WHERE organization_id IS NOT NULL;
SQL);
    }

    public function down()
    {
        $this->run_query(<<<'SQL'
DROP INDEX IF EXISTS prx_390_messages_org_sha256_uniq;
DROP INDEX IF EXISTS prx_390_messages_sha256_unassigned_uniq;
CREATE UNIQUE INDEX IF NOT EXISTS prx_390_messages_sha256_uniq
    ON prx_390_messages (sha256);
ALTER TABLE prx_390_messages DROP COLUMN IF EXISTS organization_id;
SQL);
    }
}
