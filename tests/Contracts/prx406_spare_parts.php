<?php
/** PRX406: request normalization, safe JSON-Schema subset, result validation and audit surface. */
if (!defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');
$root = dirname(__DIR__, 2);

final class Prx406FakeConfigItem
{
    private array $value;
    public function __construct(array $value) { $this->value = $value; }
    public function get(string $key, $default = NULL) { return $this->value[$key] ?? $default; }
    public function as_array(): array { return $this->value; }
}
final class Prx406FakeConfig
{
    private array $values;
    public function __construct(array $values) { $this->values = $values; }
    public function load(string $name): Prx406FakeConfigItem { return new Prx406FakeConfigItem($this->values[$name] ?? []); }
}
class Kohana { public static $config; }
Kohana::$config = new Prx406FakeConfig([
    'prx406_spare_parts' => require $root.'/application/modules/prx406_spare_parts/config/prx406_spare_parts.php',
    'prx406_profile' => require $root.'/application/modules/prx406_spare_parts/config/prx406_profile.php',
]);
require_once $root.'/application/classes/Prx/DomainError.php';
require $root.'/application/modules/prx406_spare_parts/classes/Prx406/Error.php';
require $root.'/application/modules/prx406_spare_parts/classes/Service/Prx406/Limits.php';
require $root.'/application/modules/prx406_spare_parts/classes/Service/Prx406/Request.php';
require $root.'/application/modules/prx406_spare_parts/classes/Service/Prx406/Schema.php';
require $root.'/application/modules/prx406_spare_parts/classes/Service/Prx406/Profile.php';

$checks = 0;
function prx406_check(bool $ok, string $what): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('PRX406 contract mismatch: '.$what);
}
function prx406_error(string $code, int $status, callable $fn): void
{
    try { $fn(); }
    catch (Prx406_Error $e)
    {
        prx406_check($e->getMessage() === $code && $e->getCode() === $status, $code.' got '.$e->getMessage().'/'.$e->getCode());
        return;
    }
    throw new RuntimeException('PRX406 expected '.$code);
}

$clean = Service_Prx406_Request::normalize(" \x00Подшипник № 6205\n ");
prx406_check($clean === 'Подшипник № 6205', 'request trims and removes control chars');
prx406_error('text_required', 400, fn () => Service_Prx406_Request::normalize(" \t\n "));
prx406_error('text_required', 400, fn () => Service_Prx406_Request::normalize(['text' => 'not a string']));
prx406_error('invalid_encoding', 400, fn () => Service_Prx406_Request::normalize("bad\xC3\x28"));
prx406_error('content_too_large', 413, fn () => Service_Prx406_Request::normalize(str_repeat('я', 100001)));
prx406_check(Service_Prx406_Request::fingerprint('part', 1) !== Service_Prx406_Request::fingerprint('part', 2), 'profile version participates in idempotency fingerprint');
prx406_check(Service_Prx406_Limits::get('max_content_chars') === 100000, 'content default');
prx406_check(Service_Prx406_Limits::get('max_attempts') === 3, 'attempt default');

$schema = Service_Prx406_Schema::default_schema();
prx406_check(is_array($schema) && $schema['title'] === 'SparePartsLetter', 'seed schema loads');
$valid = json_decode('{"requester":{"organization":"Acme","contact_person":null,"email":null,"phone":null},"subject":null,"items":[{"part_name":"Bearing","part_number":"6205","manufacturer":null,"equipment":null,"quantity":2,"unit":"pcs","details":null,"source_quote":"2 pcs bearing"}],"requested_delivery_date":null,"clarifications":[]}');
prx406_check(Service_Prx406_Schema::validate_result($schema, $valid) === NULL, 'seed schema accepts valid extraction');
$bad_type = json_decode('{"requester":{"organization":null,"contact_person":null,"email":null,"phone":null},"subject":null,"items":[{"part_name":"Bearing","part_number":null,"manufacturer":null,"equipment":null,"quantity":"two","unit":null,"details":null,"source_quote":null}],"requested_delivery_date":null,"clarifications":[]}');
prx406_check(Service_Prx406_Schema::validate_result($schema, $bad_type) === '$.items[0].quantity', 'wrong numeric type is rejected');
$extra = json_decode('{"requester":{"organization":null,"contact_person":null,"email":null,"phone":null},"subject":null,"items":[],"requested_delivery_date":null,"clarifications":[],"private_email":"leak"}');
prx406_check(Service_Prx406_Schema::validate_result($schema, $extra) === '$.private_email', 'unknown root field is rejected');
prx406_check(Service_Prx406_Schema::validate_result($schema, []) === '$', 'non-object result is rejected');

$safe = '{"type":"object","additionalProperties":false,"required":["part"],"properties":{"part":{"type":"string","maxLength":64}}}';
prx406_check(Service_Prx406_Schema::parse($safe)['properties']['part']['maxLength'] === 64, 'safe JSON Schema subset parses');
foreach ([
    '{"type":"object","properties":{"x":{"type":"string","pattern":".*"}}}',
    '{"type":"object","properties":{"x":{"type":"string","$ref":"https://attacker.invalid/schema"}}}',
    '{"type":"object","properties":{"x":{"type":"string"}},"oneOf":[]}',
    '{"type":"object","properties":{"x":{"type":"array"}}}',
    '{"type":"object","properties":{"x":{"type":"object","const":{"a":1},"properties":{"a":{"type":"integer"}}}}}',
    '{"type":"object","properties":{"x":{"type":"string","enum":[{"a":1}]}}}',
    '{"type":"object","properties":{"x":{"type":"number","const":1e309}}}',
    '{"type":"object","properties":{"x":{"type":"number","enum":[1,1e309]}}}',
    '{"type":"object","properties":{"x":{"type":"string","description":"bad\\u0000byte"}}}',
    '{"type":"object","properties":{"bad\\u0000key":{"type":"string"}}}',
] as $unsafe)
{
    prx406_error('invalid_schema', 400, fn () => Service_Prx406_Schema::parse($unsafe));
}
prx406_check(
    Service_Prx406_Schema::parse('{"type":"object","properties":{"x":{"type":"string","description":"literal \\\\u0000"}}}')['properties']['x']['description'] === 'literal \\u0000',
    'escaped literal \\u0000 text remains allowed'
);
prx406_error('invalid_schema', 400, fn () => Service_Prx406_Schema::parse('{"type":["object","string"],"properties":{"x":{"type":"string"}}}'));
prx406_error('schema_too_large', 400, fn () => Service_Prx406_Schema::parse(str_repeat(' ', 65537)));

$enum_schema = Service_Prx406_Schema::parse('{"type":"object","properties":{"value":{"type":"number","enum":[1]}}}');
prx406_check(Service_Prx406_Schema::validate_result($enum_schema, json_decode('{"value":1.0}')) === NULL, 'numeric enum comparison treats 1 and 1.0 as equal');
$integer_schema = Service_Prx406_Schema::parse('{"type":"object","properties":{"count":{"type":"integer"}}}');
prx406_check(Service_Prx406_Schema::validate_result($integer_schema, json_decode('{"count":2.0}')) === NULL, 'JSON Schema integer accepts an integral JSON number');
$unique_schema = Service_Prx406_Schema::parse('{"type":"object","properties":{"items":{"type":"array","uniqueItems":true,"items":{"type":"object","properties":{"a":{"type":"integer"}}}}}}');
$duplicate_items = json_decode('{"items":[{"a":1,"b":2},{"b":2,"a":1}]}');
prx406_check(Service_Prx406_Schema::validate_result($unique_schema, $duplicate_items) === '$.items', 'uniqueItems compares JSON objects independent of key order');

// JSONB may reorder object keys; the version hash must remain stable on read.
$profile_defaults = require $root.'/application/modules/prx406_spare_parts/config/prx406_profile.php';
$canonical_schema = Service_Prx406_Schema::canonical_json($profile_defaults['schema']);
$profile_prompt = trim($profile_defaults['prompt']);
$profile_hash = hash('sha256', $profile_prompt."\n".$canonical_schema);
$reverse_object_keys = function ($value) use (&$reverse_object_keys) {
    if ( ! is_array($value)) return $value;
    if (array_is_list($value)) return array_map($reverse_object_keys, $value);
    $out = [];
    foreach (array_reverse(array_keys($value)) as $key) $out[$key] = $reverse_object_keys($value[$key]);
    return $out;
};
$reordered_schema = $reverse_object_keys($profile_defaults['schema']);
$normalize_profile = new ReflectionMethod(Service_Prx406_Profile::class, 'normalize');
$normalize_profile->setAccessible(TRUE);
$profile_row = [
    'version' => 1, 'prompt' => $profile_prompt,
    'schema_json' => json_encode($reordered_schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    'config_sha256' => $profile_hash, 'created_by' => NULL, 'created_at' => '2026-12-16T00:00:00+00:00',
];
$normalized_profile = $normalize_profile->invoke(NULL, $profile_row);
prx406_check($normalized_profile['config_sha256'] === $profile_hash, 'profile hash survives JSONB object-key reordering');
prx406_check(Service_Prx406_Schema::canonical_json($normalized_profile['schema']) === $canonical_schema, 'profile schema is normalized to canonical order');
$corrupt_profile = $profile_row;
$corrupt_profile['config_sha256'] = str_repeat('f', 64);
prx406_error('profile_unavailable', 503, fn () => $normalize_profile->invoke(NULL, $corrupt_profile));

$migration = file_get_contents($root.'/application/modules/prx406_spare_parts/migrations_pg/pgMigration_Prx_406_001_SpareParts.php');
$extraction_model = file_get_contents($root.'/application/modules/prx406_spare_parts/classes/Model/Prx406/Extraction.php');
$extraction_service = file_get_contents($root.'/application/modules/prx406_spare_parts/classes/Service/Prx406/Extraction.php');
prx406_check(str_contains($extraction_service, 'MAX_INPUT_BYTES = 1048576'), 'UTF-8 input cap matches the worker boundary');
prx406_check(str_contains($extraction_model, "status = \\'queued\\'"), 'terminal results cannot be overwritten by another worker attempt');
prx406_check(str_contains($extraction_service, 'terminal_result($row)'), 'lost worker responses are idempotent for terminal results');
prx406_check(str_contains($migration, 'prx_406_profiles_immutable'), 'prompt/schema rows are append-only');
prx406_check(str_contains($migration, 'created_by BIGINT NULL'), 'profile audit records actor');
prx406_check(str_contains($migration, 'config_sha256 CHAR(64) NOT NULL CHECK'), 'hash is verifiable and can be versioned again on rollback');

$manifest = require $root.'/application/modules/prx406_spare_parts/config/prx_module.php';
prx406_check($manifest['id'] === 406 && $manifest['slug'] === 'prx406_spare_parts', 'unique module identity');
prx406_check($manifest['title'] === 'Разбор входящих в организацию писем на составные сущности', 'module title reflects incoming email entity extraction');
prx406_check(isset($manifest['api_scopes']['prx406.parse']), 'external parse scope is declared');
prx406_check(isset($manifest['worker']['channels']['spare-parts.parse']), 'async channel is declared');

echo "prx406 spare parts contract: $checks checks OK\n";
