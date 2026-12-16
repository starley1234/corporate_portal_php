<?php
// Regression: result payloads must be bound before the JSONB cast; an unbound
// :payload token reaches PostgreSQL verbatim and fails the worker callback.
if (!defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');

class Database
{
    const SELECT = 1;
    const UPDATE = 2;
    private static ?self $db = NULL;
    public array $queries = [];

    public static function instance() { return self::$db ?? (self::$db = new self); }
    public function quote($value) { return "'".str_replace("'", "''", (string) $value)."'"; }
    public function query($type, $sql, $objects = FALSE)
    {
        $this->queries[] = $sql;
        if ($type !== self::SELECT) return 1;
        if (strpos($sql, 'INSERT INTO prx_392_suggestions') !== FALSE) return [['id' => 314]];
        return [];
    }
}
require __DIR__.'/fixtures/db_bridge.php';

class Service_Prx392_Runs
{
    public static function run($id) { return ['id' => (int) $id, 'document_id' => 27, 'status' => 'running', 'job_id' => NULL, 'created_by' => 0]; }
    public static function suggestion($id) { return ['id' => (int) $id]; }
}
class Service_Prx391_Documents
{
    public static function types() { return [['code' => 'claim'], ['code' => 'other']]; }
    public static function document_for_processing($id) { return ['reg_no' => 'ВХ-2026-00027']; }
}
class Event { public static function publish($name, $payload, $initiator = NULL) {} }
require dirname(__DIR__, 2).'/application/modules/prx392_analysis/classes/Service/Prx392/Analysis.php';

$raw = [
    'type' => 'claim',
    'type_confidence' => 0.91,
    'summary' => "Письмо \"срочно\", путь /test, O'Connor.",
    'fields' => ['outbound_no' => ['value' => 'A-7', 'quote' => '№ A-7', 'confidence' => 0.9]],
];
Service_Prx392_Analysis::store_result(11, ['result' => $raw]);

$queries = Database::instance()->queries;
$insert = NULL;
foreach ($queries as $sql) {
    if (strpos($sql, 'INSERT INTO prx_392_suggestions') !== FALSE) { $insert = $sql; break; }
}
if (!is_string($insert)) throw new RuntimeException('suggestion INSERT was not issued');
if (strpos($insert, 'CAST(:payload AS jsonb)') !== FALSE || strpos($insert, ':payload') !== FALSE) {
    throw new RuntimeException('unbound payload placeholder reached SQL');
}
if (!preg_match("/CAST\\('((?:''|[^'])*)' AS jsonb\\)/", $insert, $match)) {
    throw new RuntimeException('payload was not bound as JSONB');
}
$json = str_replace("''", "'", $match[1]);
$decoded = json_decode($json, TRUE);
if (!is_array($decoded) || ($decoded['summary'] ?? '') !== $raw['summary'] || ($decoded['fields']['outbound_no']['value'] ?? '') !== 'A-7') {
    throw new RuntimeException('bound suggestion payload changed during SQL compilation');
}

echo "Analysis result storage: bound JSONB payload OK\n";
