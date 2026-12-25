<?php
/**
 * prx410_drawing_reader: контракт без БД и без Kohana.
 *
 * Проверяет: манифест и ACL; маршруты и согласованность адреса воркера с
 * handler.py; миграцию; распознавание формата; проверку результата и профиля;
 * пределы из config (включая 150 МБ, как у воркера). Запуск: bin/test --contracts.
 */
if ( ! defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');
$root = dirname(__DIR__, 2);
$module = $root.'/application/modules/prx410_drawing_reader';

// Минимальный Kohana::$config: читает реальный config/prx410_drawing_reader.php.
class Prx410ContractConfig {
    public function load($name) { return $this; }
    public function get($key) {
        global $module;
        $config = require $module.'/config/prx410_drawing_reader.php';
        return $config[$key] ?? NULL;
    }
}
class Kohana { public static $config; }
Kohana::$config = new Prx410ContractConfig;

foreach (['Prx/DomainError'] as $class) {
    require $root.'/application/classes/'.$class.'.php';
}
require $module.'/classes/Prx410/Error.php';
require $module.'/classes/Service/Prx410/Format.php';
require $module.'/classes/Service/Prx410/Limits.php';
// Сервис подключается без зависимостей: typed-свойство очереди не загружает класс.
require $module.'/classes/Service/Prx410/Drawing.php';

$checks = 0;
function verify410($ok, string $what = ''): void
{
    global $checks;
    $checks++;
    if ( ! $ok) throw new RuntimeException('prx410 contract mismatch #'.$checks.($what !== '' ? ' ('.$what.')' : ''));
}
function expect410(callable $fn, string $code): void
{
    try { $fn(); } catch (Prx410_Error $e) { verify410($e->getMessage() === $code, 'code '.$code.', got '.$e->getMessage()); return; }
    verify410(FALSE, 'expected '.$code);
}

// 1. Манифест: id в зарезервированном диапазоне, ACL, канал воркера, очистка.
$manifest = require $module.'/config/prx_module.php';
verify410($manifest['id'] === 410 && $manifest['slug'] === 'prx410_drawing_reader', 'id/slug');
verify410($manifest['acl'] === 'prx410.ui' && $manifest['audience'] === 'auth', 'acl/audience');
verify410(isset($manifest['worker']['channels']['drawing.read']), 'worker channel');
verify410(isset($manifest['schedule']['drawing_read_purge']), 'purge schedule');
verify410(Service_Prx410_Drawing::CHANNEL === 'drawing.read', 'channel constant');

$acl = require $root.'/application/config/acl.php';
verify410(($acl['prx410.ui'] ?? NULL) === ['login'], 'acl grant');

// 2. Маршруты: воркер первым; адрес совпадает с handler.py.
$init = (string) file_get_contents($module.'/init.php');
verify410(strpos($init, "'prx410_drawing_reader/worker/<id>/<action>'") !== FALSE, 'worker route');
verify410(strpos($init, "'action' => 'file|result'") !== FALSE, 'worker actions');
verify410(strpos($init, 'prx410_drawing_reader_worker') < strpos($init, "'prx410_drawing_reader',"), 'route order');
$handler = (string) file_get_contents($root.'/workers/prx_workers/handlers/prx410_drawing_reader/handler.py');
verify410(strpos($handler, 'DEFAULT_PATH = "/prx410_drawing_reader/worker"') !== FALSE, 'handler base path');
verify410(strpos($handler, 'MAX_FILE_BYTES = 150 * 1024 * 1024') !== FALSE, 'handler limit');
verify410(Service_Prx410_Limits::get('max_file_bytes') === 150 * 1024 * 1024, 'php limit equals worker limit');

// 3. Миграция: идемпотентная таблица с префиксом prx_<id>_.
$migration = (string) file_get_contents($module.'/migrations_pg/pgMigration_Prx_410_001_Reads.php');
verify410(strpos($migration, 'CREATE TABLE IF NOT EXISTS prx_410_reads') !== FALSE, 'migration table');
verify410(strpos($migration, 'class pgMigration_Prx_410_001_Reads extends pgMigration') !== FALSE, 'migration class');

// 4. Формат по содержимому.
verify410(Service_Prx410_Format::detect("%PDF-1.7\n...") === 'pdf', 'pdf magic');
verify410(Service_Prx410_Format::detect("  0\r\nSECTION\r\n  2\r\nHEADER\r\n") === 'dxf', 'ascii dxf');
verify410(Service_Prx410_Format::detect("AutoCAD Binary DXF\r\n\x1a\x00") === 'dxf', 'binary dxf');
verify410(Service_Prx410_Format::detect("\x89PNG\r\n") === NULL, 'png rejected');
verify410(Service_Prx410_Format::detect("0\nSECTION-HEADER text, not dxf") === NULL, 'text is not dxf');
verify410(Service_Prx410_Format::mime('pdf') === 'application/pdf', 'pdf mime');
verify410(Service_Prx410_Format::mime('dxf') === 'application/octet-stream', 'dxf mime from prx212 allowlist');

// 5. Проверка результата: маркер версии и формы списков.
$valid = [
    'schema' => 'drawing-result.v1', 'kind' => 'assembly',
    'sheets' => [['no' => 1]], 'entities' => [['id' => 'e1'], ['id' => 'e2']],
    'relations' => [], 'warnings' => [['code' => 'x']],
];
$summary = Service_Prx410_Drawing::validate_result($valid);
verify410($summary === ['kind' => 'assembly', 'sheets' => 1, 'entities' => 2, 'relations' => 0, 'warnings' => 1], 'summary counts');
expect410(fn () => Service_Prx410_Drawing::validate_result(['schema' => 'other'] + $valid), 'result_invalid');
expect410(fn () => Service_Prx410_Drawing::validate_result(array_merge($valid, ['entities' => ['a' => 1]])), 'result_invalid');
expect410(fn () => Service_Prx410_Drawing::validate_result(array_diff_key($valid, ['warnings' => 1])), 'result_invalid');
expect410(fn () => Service_Prx410_Drawing::validate_result('not-an-array'), 'result_invalid');

// 6. Профиль: пусто — по умолчанию; объект — проходит; список и битый JSON — отказ.
verify410(Service_Prx410_Drawing::parse_profile('   ') === NULL, 'empty profile');
verify410(Service_Prx410_Drawing::parse_profile('{"snap_mm": 0.5}') === ['snap_mm' => 0.5], 'object profile');
expect410(fn () => Service_Prx410_Drawing::parse_profile('[1, 2]'), 'profile_invalid');
expect410(fn () => Service_Prx410_Drawing::parse_profile('{bad json'), 'profile_invalid');
expect410(fn () => Service_Prx410_Drawing::parse_profile(str_repeat('a', 32 * 1024 + 1)), 'profile_too_large');

// 7. Шаблон профиля из воркера лежит в модуле и является JSON-объектом.
$template = json_decode((string) file_get_contents($module.'/config/profile.template.json'), TRUE);
verify410(is_array($template) && ! array_is_list($template) && isset($template['snap_mm']), 'profile template');

// 8. Коды ошибок: все коды воркера, которые UI показывает, объявлены в FAILED_CODES.
foreach (['invalid_dxf', 'invalid_pdf', 'vision_config', 'profile_invalid', 'lease_lost', 'worker_endpoint_unavailable'] as $code) {
    verify410(in_array($code, Service_Prx410_Drawing::FAILED_CODES, TRUE), 'failed code '.$code);
}

// 9. Файлы модуля на месте.
foreach (['AGENTS.md', 'views/prx410/index.php', 'views/prx410/view.php',
          'classes/Controller/Prx410/Page.php', 'classes/Controller/Prx410/Worker.php',
          'classes/Policy/Prx410/Read.php', 'classes/Model/Prx410/Read.php', 'classes/Task/Prx410/Purge.php'] as $file) {
    verify410(is_file($module.'/'.$file), $file);
}

echo "prx410 drawing reader: $checks checks OK\n";
