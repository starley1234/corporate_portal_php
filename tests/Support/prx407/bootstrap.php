<?php
/** Классы prx407 без Kohana и БД; шаблон читается из seed/template.json. */
if ( ! defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 3).'/system/');
define('PRX407_ROOT', dirname(__DIR__, 3));
require_once PRX407_ROOT.'/application/classes/Prx/DomainError.php';
spl_autoload_register(static function (string $class): void {
    $file = PRX407_ROOT.'/application/modules/prx407_project_plan/classes/'.str_replace('_', '/', $class).'.php';
    if (is_file($file)) require_once $file;
});

function prx407_template(): Service_Prx407_Template
{
    $data = json_decode(file_get_contents(PRX407_ROOT.'/application/modules/prx407_project_plan/seed/template.json'), TRUE, 16, JSON_THROW_ON_ERROR);
    $rows = [];
    foreach ($data['rows'] as $r)
        $rows[$r['key']] = [
            'row_key' => $r['key'], 'form' => $r['form'], 'code' => $r['code'], 'title' => $r['title'], 'parent_key' => $r['parent'] ?? NULL,
            'kind' => $r['kind'], 'unit' => $r['unit'] ?? NULL, 'stage' => $r['stage'] ?? NULL, 'executor' => $r['executor'] ?? NULL,
            'is_placeholder' => $r['is_placeholder'] ?? FALSE, 'platforms' => $r['platforms'] ?? [], 'sheet_row' => $r['sheet_row'] ?? NULL,
        ];
    $terms = array_map(static fn (array $t): array => [$t[0], $t[1], $t[2] ?? NULL], $data['terms']);
    return new Service_Prx407_Template($data['id'], $data['source']['sha256'], $rows, $terms);
}

final class Prx407_Check
{
    public static int $count = 0;
    public static function same($expected, $actual, string $message): void
    {
        self::$count++;
        if ($expected !== $actual) {
            fwrite(STDERR, "FAIL: $message\n  ожидалось ".var_export($expected, TRUE)."\n  получено  ".var_export($actual, TRUE)."\n");
            exit(1);
        }
    }
    public static function throws(string $code, callable $fn, string $message): void
    {
        try { $fn(); } catch (Prx_DomainError $e) { self::same($code, $e->getMessage(), $message); return; }
        self::same($code, '(нет исключения)', $message);
    }
    public static function done(string $name): void { echo "$name: ".self::$count." checks OK\n"; }
}
