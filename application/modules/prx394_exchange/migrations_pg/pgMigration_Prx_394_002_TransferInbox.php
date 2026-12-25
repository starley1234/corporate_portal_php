<?php defined('SYSPATH') or die('No direct script access.');

class pgMigration_Prx_394_002_TransferInbox extends pgMigration
{
    public function up()
    {
        $this->run_script(<<<'SQL'
LOCK TABLE prx_394_inbox IN ACCESS EXCLUSIVE MODE;
INSERT INTO prx_390_inbox(box,uid,organization_id,eml,links,review,created_at)
SELECT box,uid,organization_id,eml,links,review OR jsonb_array_length(links)<>1,created_at FROM prx_394_inbox;
DROP TABLE prx_394_inbox;
CREATE INDEX IF NOT EXISTS prx_394_history ON prx_394_attempts(id,rev,ts DESC);
SQL);
    }

    public function down()
    {
        throw new RuntimeException('Нельзя откатить архив EML без восстановления резервной копии');
    }
}
