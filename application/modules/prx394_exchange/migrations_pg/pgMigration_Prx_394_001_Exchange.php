<?php defined('SYSPATH') or die('No direct script access.');

class pgMigration_Prx_394_001_Exchange extends pgMigration
{
    public function up()
    {
        $this->run_script(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_394_inbox (
    box text NOT NULL, uid bigint NOT NULL, organization_id bigint NOT NULL CHECK (organization_id>0),
    eml bytea, links jsonb NOT NULL, review boolean NOT NULL, created_at timestamptz DEFAULT now(),
    PRIMARY KEY(box,uid)
);
CREATE INDEX IF NOT EXISTS prx_394_links ON prx_394_inbox USING gin(links jsonb_path_ops);
CREATE TABLE IF NOT EXISTS prx_394_outbox (
    id text NOT NULL, rev integer NOT NULL CHECK (rev>0), organization_id bigint NOT NULL CHECK (organization_id>0),
    target text NOT NULL, payload text NOT NULL, approval text NOT NULL,
    state text NOT NULL DEFAULT 'pending' CHECK(state IN ('pending','retry','leased','delivered','failed')),
    attempts integer NOT NULL DEFAULT 0, due bigint NOT NULL DEFAULT 0, lease text,
    guid uuid, registration text, created_at timestamptz DEFAULT now(), updated_at timestamptz DEFAULT now(),
    PRIMARY KEY(id,rev)
);
CREATE INDEX IF NOT EXISTS prx_394_due ON prx_394_outbox(organization_id,state,due);
CREATE TABLE IF NOT EXISTS prx_394_attempts (
    id text NOT NULL, rev integer NOT NULL, ts bigint NOT NULL, result text NOT NULL,
    FOREIGN KEY(id,rev) REFERENCES prx_394_outbox(id,rev)
);
SQL);
    }

    public function down()
    {
        $this->run_query('DROP TABLE prx_394_attempts, prx_394_outbox, prx_394_inbox');
    }
}
