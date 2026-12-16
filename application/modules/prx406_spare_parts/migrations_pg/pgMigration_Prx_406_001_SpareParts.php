<?php defined('SYSPATH') or die('No direct script access.');

/** Аудируемые версии профиля разбора и приватные async-задания. */
class pgMigration_Prx_406_001_SpareParts extends pgMigration
{
    public function up()
    {
        $this->run_query(<<<'SQL'
CREATE TABLE IF NOT EXISTS prx_406_profiles (
    version INTEGER PRIMARY KEY CHECK (version > 0),
    prompt TEXT NOT NULL,
    schema_json JSONB NOT NULL CHECK (jsonb_typeof(schema_json) = 'object'),
    config_sha256 CHAR(64) NOT NULL CHECK (config_sha256 ~ '^[a-f0-9]{64}$'),
    created_by BIGINT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE OR REPLACE FUNCTION prx_406_profiles_immutable()
RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'prx406 prompt/schema versions are append-only';
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS prx_406_profiles_immutable ON prx_406_profiles;
CREATE TRIGGER prx_406_profiles_immutable
    BEFORE UPDATE OR DELETE ON prx_406_profiles
    FOR EACH ROW EXECUTE FUNCTION prx_406_profiles_immutable();

CREATE TABLE IF NOT EXISTS prx_406_extractions (
    id BIGSERIAL PRIMARY KEY,
    job_id BIGINT NOT NULL UNIQUE,
    owner_id BIGINT NOT NULL,
    file_id BIGINT NOT NULL,
    request_key CHAR(64) NOT NULL CHECK (request_key ~ '^[a-f0-9]{64}$'),
    input_sha256 CHAR(64) NOT NULL CHECK (input_sha256 ~ '^[a-f0-9]{64}$'),
    profile_version INTEGER NOT NULL REFERENCES prx_406_profiles(version) ON DELETE RESTRICT,
    content_chars INTEGER NOT NULL CHECK (content_chars > 0),
    status VARCHAR(16) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','succeeded','failed')),
    result JSONB NULL,
    error_code VARCHAR(64) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    expires_at TIMESTAMPTZ NOT NULL,
    UNIQUE (owner_id, request_key)
);
CREATE INDEX IF NOT EXISTS prx_406_extractions_expiry ON prx_406_extractions (expires_at, job_id);
CREATE INDEX IF NOT EXISTS prx_406_extractions_file ON prx_406_extractions (file_id);
CREATE INDEX IF NOT EXISTS prx_406_extractions_owner ON prx_406_extractions (owner_id, job_id DESC);
SQL);

        // Seed version 1 from the exact checked-in baseline config. Future edits
        // are immutable inserts made by Service_Prx406_Profile::save().
        $defaults = require APPPATH.'modules/prx406_spare_parts/config/prx406_profile.php';
        $prompt = trim((string) $defaults['prompt']);
        $schema = Service_Prx406_Schema::canonical_json($defaults['schema']);
        $hash = hash('sha256', $prompt."\n".$schema);
        $this->run_query(
            'INSERT INTO prx_406_profiles (version, prompt, schema_json, config_sha256, created_by) VALUES '
            .'(1, '.$this->_q($prompt).', '.$this->_q($schema).'::jsonb, '.$this->_q($hash).', NULL) '
            .'ON CONFLICT (version) DO NOTHING'
        );
    }

    public function down()
    {
        $this->run_query('DROP TABLE IF EXISTS prx_406_extractions');
        $this->run_query('DROP TRIGGER IF EXISTS prx_406_profiles_immutable ON prx_406_profiles');
        $this->run_query('DROP TABLE IF EXISTS prx_406_profiles');
        $this->run_query('DROP FUNCTION IF EXISTS prx_406_profiles_immutable()');
    }

    private function _q(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
