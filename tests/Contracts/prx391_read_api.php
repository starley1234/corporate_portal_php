<?php
/** PRX391 machine API: key scopes, org/sensitivity policy and SQL-level allowlists. */
if (!defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');
$root = dirname(__DIR__, 2);
require $root.'/application/classes/Prx/Principal.php';

class Prx_Actor implements Prx_Principal
{
    private int $user_id;
    private array $role_list;
    public function __construct(int $id, array $roles) { $this->user_id = $id; $this->role_list = $roles; }
    public function id(): int { return $this->user_id; }
    public function organizationId(): ?int { return 7; }
    public function isGuest(): bool { return $this->user_id < 1; }
    public function can(string $ability): bool { return in_array('admin', $this->role_list, TRUE) || $ability === 'prx391.view'; }
    public function roles(): array { return $this->role_list; }
}
class Prx_Db
{
    public static array $queries = [];
    public static function one(string $sql, array $params = []): ?array
    {
        self::$queries[] = ['kind' => 'one', 'sql' => $sql, 'params' => $params];
        return stripos($sql, 'count(*)') !== FALSE ? ['total' => 4] : NULL;
    }
    public static function select(string $sql, array $params = []): array
    {
        self::$queries[] = ['kind' => 'select', 'sql' => $sql, 'params' => $params];
        return [];
    }
    public static function reset(): void { self::$queries = []; }
}
class Service_Prx391_Documents
{
    public static function statuses(): array
    {
        return ['new' => 'Новый', 'in_review' => 'На разборе', 'in_work' => 'В работе', 'on_hold' => 'Ожидание', 'closed' => 'Закрыт', 'archived' => 'Архив'];
    }
}
require $root.'/application/classes/Prx/Policy.php';
require $root.'/application/classes/Prx/DomainError.php';
require $root.'/application/modules/prx150_api_hub/classes/Prx150/Principal.php';
require $root.'/application/modules/prx391_documents/classes/Prx391/Error.php';
require $root.'/application/modules/prx391_documents/classes/Policy/Prx391/Document.php';
require $root.'/application/modules/prx391_documents/classes/Model/Prx391/Api.php';
require $root.'/application/modules/prx391_documents/classes/Service/Prx391/Api.php';

$checks = 0;
function prx391_check(bool $ok, string $what): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('PRX391 read API mismatch: '.$what);
}
function prx391_denied(string $code, int $status, callable $fn): void
{
    try { $fn(); }
    catch (Prx391_Error $e)
    {
        prx391_check($e->getMessage() === $code && $e->getCode() === $status, $code.' got '.$e->getMessage().'/'.$e->getCode());
        return;
    }
    throw new RuntimeException('Expected PRX391 denial '.$code);
}

$policy = new Policy_Prx391_Document;
$org_key = new Prx150_Principal(12, 'org A integration', 7, ['prx391.read']);
$access = Service_Prx391_Api::access($org_key);
prx391_check($access === ['organization_id' => 7, 'global' => FALSE, 'sensitive' => FALSE], 'ordinary key is org-bound');
prx391_check($policy->view($org_key, ['organization_id' => 7, 'sensitivity' => 'public']), 'same organization public record');
prx391_check($policy->view($org_key, ['organization_id' => 7, 'sensitivity' => 'internal']), 'same organization internal record');
prx391_check(!$policy->view($org_key, ['organization_id' => 8, 'sensitivity' => 'public']), 'cross-organization record denied');
prx391_check(!$policy->view($org_key, ['organization_id' => 7, 'sensitivity' => 'personal']), 'sensitive class denied without extra scope');
prx391_check(!$policy->view($org_key, ['organization_id' => 7, 'sensitivity' => 'unknown']), 'unknown sensitivity fails closed');

$sensitive_key = new Prx150_Principal(13, 'org A sensitive integration', 7, ['prx391.read', 'prx391.read_sensitive']);
prx391_check($policy->view($sensitive_key, ['organization_id' => 7, 'sensitivity' => 'commercial']), 'sensitive scope permits known protected class');
prx391_check(!$policy->view($sensitive_key, ['organization_id' => 7, 'sensitivity' => 'secret']), 'sensitive scope does not allow unknown class');

$with_global_scope_but_bound = new Prx150_Principal(14, 'bound key', 7, ['prx391.read', 'prx391.read_all']);
prx391_check(Service_Prx391_Api::access($with_global_scope_but_bound)['global'] === FALSE, 'read_all does not widen an org-bound key');
prx391_check(!$policy->view($with_global_scope_but_bound, ['organization_id' => 8, 'sensitivity' => 'public']), 'org-bound read_all still cannot cross organizations');
$global_key = new Prx150_Principal(15, 'global integration', NULL, ['prx391.read', 'prx391.read_all']);
prx391_check(Service_Prx391_Api::access($global_key)['global'] === TRUE, 'global access needs explicit scope');
prx391_check($policy->view($global_key, ['organization_id' => NULL, 'sensitivity' => 'internal']), 'approved global key can read legacy unassigned internal record');
prx391_check(!$policy->view($global_key, ['organization_id' => NULL, 'sensitivity' => 'personal']), 'global scope does not grant sensitive fields/griffs');
$global_sensitive = new Prx150_Principal(16, 'global sensitive integration', NULL, ['prx391.read', 'prx391.read_all', 'prx391.read_sensitive']);
prx391_check($policy->view($global_sensitive, ['organization_id' => 8, 'sensitivity' => 'personal']), 'both explicit global and sensitivity scopes are required');

prx391_denied('organization_required', 403, fn () => Service_Prx391_Api::access(new Prx150_Principal(17, 'unbound', NULL, ['prx391.read'])));
prx391_denied('forbidden', 403, fn () => Service_Prx391_Api::access(new Prx150_Principal(18, 'wrong scope', 7, ['prx391.read_sensitive'])));
prx391_denied('forbidden', 403, fn () => Service_Prx391_Api::access(new Prx150_Principal(0, 'invalid', NULL, ['*'])));
prx391_denied('forbidden', 403, fn () => Service_Prx391_Api::access(new Prx150_Principal(19, 'missing base', NULL, ['prx391.read_all'])));

// Actor rule remains the same as the pre-existing Policy_Prx391_Document matrix.
$ordinary_actor = new Prx_Actor(21, ['login']);
$lawyer_actor = new Prx_Actor(22, ['docflow_lawyer']);
prx391_check($policy->view($ordinary_actor, ['sensitivity' => 'internal']), 'ordinary actor reads internal');
prx391_check(!$policy->view($ordinary_actor, ['sensitivity' => 'personal']), 'ordinary actor cannot read sensitive');
prx391_check($policy->view($lawyer_actor, ['sensitivity' => 'commercial']), 'docflow lawyer actor keeps existing sensitive access');

// List and count use the exact same org/sensitivity/archived boundary.
Prx_Db::reset();
$list = Service_Prx391_Api::list($org_key, ['status' => 'new', 'type' => 'letter', 'q' => 'Acme', 'page' => '2', 'per_page' => '25']);
prx391_check($list['total'] === 4 && $list['page'] === 2 && $list['per_page'] === 25, 'filtered list metadata');
$count_sql = Prx_Db::$queries[0]['sql'];
$list_sql = Prx_Db::$queries[1]['sql'];
prx391_check(str_contains($count_sql, 'd.organization_id = :organization_id') && str_contains($count_sql, "d.sensitivity IN ('public', 'internal')"), 'count is organization- and sensitivity-scoped');
prx391_check(str_contains($list_sql, "d.status <> 'archived'") && str_contains($list_sql, 'd.organization_id = :organization_id'), 'list excludes archived and foreign org');
prx391_check(!str_contains($list_sql, 'd.sender_name') && !str_contains($list_sql, 'correspondent_email') && !str_contains($list_sql, 'd.summary'), 'base fields exclude sensitive projection');
prx391_check(Prx_Db::$queries[1]['params'][':organization_id'] === 7, 'org filter is bound, not interpolated');

Prx_Db::reset();
Service_Prx391_Api::list($sensitive_key, ['q' => 'contact']);
$sensitive_sql = Prx_Db::$queries[1]['sql'];
prx391_check(str_contains($sensitive_sql, 'd.sender_name') && str_contains($sensitive_sql, 'c.inn AS correspondent_inn'), 'sensitive projection is scope-gated');
prx391_check(str_contains($sensitive_sql, "d.sensitivity IN ('public', 'internal', 'personal', 'commercial')"), 'only known sensitivity classes are returned');
prx391_check(str_contains($sensitive_sql, 'q_sender'), 'sensitive search adds sender only when permitted');

Prx_Db::reset();
Service_Prx391_Api::list($global_key, []);
$global_sql = Prx_Db::$queries[1]['sql'];
prx391_check(!str_contains($global_sql, 'd.organization_id = :organization_id'), 'only approved global key omits org predicate');
prx391_check(str_contains($global_sql, "d.sensitivity IN ('public', 'internal')"), 'global read does not disable sensitivity boundary');

Prx_Db::reset();
prx391_denied('not_found', 404, fn () => Service_Prx391_Api::document($org_key, 99));
$detail_sql = Prx_Db::$queries[0]['sql'];
prx391_check(str_contains($detail_sql, "d.status <> 'archived'") && str_contains($detail_sql, 'd.organization_id = :organization_id'), 'detail hides archived and cross-org IDs');

foreach ([
    ['status' => 'archived'], ['type' => 'letter;DROP'], ['page' => '0'], ['per_page' => '101'], ['q' => ['x']], ['unexpected' => '1'],
] as $filters)
{
    prx391_denied('invalid_filter', 400, fn () => Service_Prx391_Api::list($org_key, $filters));
}

echo "prx391 read API contract: $checks checks OK\n";
