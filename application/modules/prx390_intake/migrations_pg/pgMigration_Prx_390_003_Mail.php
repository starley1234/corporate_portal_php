<?php defined('SYSPATH') or die('No direct script access.');

class pgMigration_Prx_390_003_Mail extends pgMigration
{
    public function up()
    {
        $this->run_query("INSERT INTO prx_390_channels(code,title,kind) VALUES ('imap','Почта','imap') ON CONFLICT DO NOTHING");
        $this->run_query('ALTER TABLE prx_390_messages ADD COLUMN mail_context text');
    }

    public function down()
    {
        $this->run_query('ALTER TABLE prx_390_messages DROP COLUMN mail_context');
        $this->run_query("DELETE FROM prx_390_channels WHERE code='imap'");
    }
}
