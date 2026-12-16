<?php
/** Intake tenant mapping is explicit and preserved into PRX391; sender data never assigns organizations. */
if (!defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');
$root = dirname(__DIR__, 2);
require $root.'/application/classes/Prx/Principal.php';

final class OrgScopeConfigItem
{
    private array $value;
    public function __construct(array $value) { $this->value = $value; }
    public function as_array(): array { return $this->value; }
}
final class OrgScopeConfig
{
    public array $intake = ['organization_id' => 8];
    public function load(string $name): OrgScopeConfigItem { return new OrgScopeConfigItem($name === 'prx390_intake' ? $this->intake : []); }
}
class Kohana { public static $config; }
Kohana::$config = new OrgScopeConfig;
class Service_Prx300_Directory
{
    public static function organization_exists(int $id): bool { return in_array($id, [7, 8], TRUE); }
}
class Prx_Actor implements Prx_Principal
{
    private ?int $organization_id;
    public function __construct(?int $id) { $this->organization_id = $id; }
    public function organizationId(): ?int { return $this->organization_id; }
}
class Storage_Path
{
    public static function relocate_legacy(string $path): string { return $path; }
}
require $root.'/application/modules/prx390_intake/classes/Service/Prx390/Intake.php';
require $root.'/application/modules/prx391_documents/classes/Service/Prx391/Documents.php';

$checks = 0;
function org_check(bool $ok, string $what): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('Docflow organization mismatch: '.$what);
}
function org_throws(callable $fn, string $class): void
{
    try { $fn(); } catch (Throwable $e) { org_check($e instanceof $class, 'expected '.$class.', got '.get_class($e)); return; }
    throw new RuntimeException('Expected exception '.$class);
}

$config_path = $root.'/application/modules/prx390_intake/config/prx390_intake.php';
$old_organization_env = getenv('PRX390_ORGANIZATION_ID');
putenv('PRX390_ORGANIZATION_ID=7');
$env_config = require $config_path;
org_check($env_config['organization_id'] === 7, 'configured folder tenant accepts a positive numeric ID');
putenv('PRX390_ORGANIZATION_ID=0007');
$env_config = require $config_path;
org_check($env_config['organization_id'] === NULL, 'folder tenant rejects non-canonical IDs');
putenv('PRX390_ORGANIZATION_ID=external@example.test');
$env_config = require $config_path;
org_check($env_config['organization_id'] === NULL, 'folder tenant never parses sender-like strings');
if ($old_organization_env === FALSE) putenv('PRX390_ORGANIZATION_ID');
else putenv('PRX390_ORGANIZATION_ID='.$old_organization_env);

$intake_method = new ReflectionMethod(Service_Prx390_Intake::class, '_organization_id_for_intake');
$intake_method->setAccessible(TRUE);
org_check($intake_method->invoke(NULL, 'folder', new Prx_Actor(7)) === 8, 'folder scan uses explicit configured tenant, not the scanning actor');
org_check($intake_method->invoke(NULL, 'upload', new Prx_Actor(7)) === 7, 'manual upload takes tenant from authenticated actor');
org_check($intake_method->invoke(NULL, 'upload', new Prx_Actor(NULL)) === 8, 'actor without tenant falls back to explicit configuration');

// No configured mapping: unknown tenant remains NULL, never guessed from sender fields.
Kohana::$config->intake = ['organization_id' => NULL];
$cached = new ReflectionProperty(Service_Prx390_Intake::class, '_config');
$cached->setAccessible(TRUE);
$cached->setValue(NULL, NULL);
org_check($intake_method->invoke(NULL, 'folder', new Prx_Actor(7)) === NULL, 'unmapped folder message remains unassigned');
org_check($intake_method->invoke(NULL, 'upload', new Prx_Actor(NULL)) === NULL, 'unmapped actor upload remains unassigned');
org_throws(fn () => $intake_method->invoke(NULL, 'upload', new Prx_Actor(999)), InvalidArgumentException::class);

org_check(Service_Prx391_Documents::organization_id_from_message(['organization_id' => '7', 'sender_inn' => '7707083893']) === 7, 'validated envelope tenant is preserved');
org_check(Service_Prx391_Documents::organization_id_from_message(['sender_email' => 'external@example.test', 'sender_inn' => '7707083893']) === NULL, 'sender fields never infer tenant');
org_throws(fn () => Service_Prx391_Documents::organization_id_from_message(['organization_id' => 999]), RuntimeException::class);

$intake_source = file_get_contents($root.'/application/modules/prx390_intake/classes/Service/Prx390/Intake.php');
$registry_source = file_get_contents($root.'/application/modules/prx391_documents/classes/Service/Prx391/Documents.php');
$migration = file_get_contents($root.'/application/modules/prx390_intake/migrations_pg/pgMigration_Prx_390_002_MessageOrganization.php');
org_check(str_contains($intake_source, '(channel_id, organization_id, source, source_ref, sha256'), 'message INSERT persists organization_id');
org_check(str_contains($intake_source, 'ON CONFLICT DO NOTHING') && str_contains($intake_source, '_discard_stored_file'), 'concurrent tenant duplicate is discarded without orphaning a file');
org_check(str_contains($registry_source, 'organization_id, created_by'), 'document INSERT persists organization_id');
org_check(str_contains($migration, 'ADD COLUMN IF NOT EXISTS organization_id BIGINT NULL'), 'tenant migration is nullable for legacy messages');
org_check(str_contains($migration, 'DROP INDEX IF EXISTS prx_390_messages_sha256_uniq'), 'legacy global hash index is replaced');
org_check(str_contains($migration, 'ON prx_390_messages (organization_id, sha256)'), 'dedupe index is scoped by organization');
org_check(str_contains($migration, 'WHERE organization_id IS NULL'), 'unassigned legacy messages have a separate dedupe bucket');

echo "docflow organization scope contract: $checks checks OK\n";
