<?php defined('SYSPATH') or die('No direct script access.');

class pgMigration_Prx_390_004_Inbox extends pgMigration
{
    public function up()
    {
        $this->run_script(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_390_inbox (
    box text NOT NULL, uid bigint NOT NULL, organization_id bigint NOT NULL CHECK (organization_id>0),
    eml bytea, eml_file_id bigint, eml_sha256 text, links jsonb NOT NULL, review boolean NOT NULL,
    created_at timestamptz DEFAULT now(), PRIMARY KEY(box,uid)
);
CREATE INDEX IF NOT EXISTS prx_390_links ON prx_390_inbox USING gin(links jsonb_path_ops);
CREATE INDEX IF NOT EXISTS prx_390_review ON prx_390_inbox(organization_id,created_at DESC) WHERE review;
SQL);
    }

    public function down()
    {
        $this->run_query('DROP TABLE prx_390_inbox');
    }
}
