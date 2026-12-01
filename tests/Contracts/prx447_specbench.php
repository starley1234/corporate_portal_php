<?php
/**
 * prx447: белые списки этапов, черновик шаблона (validate prx400), сводки
 * результатов воркера, PNG, JSONB-строки, права, коды ошибок = воркер.
 * Без БД, сети и Kohana — только чистые части сервисов.
 */
if (!defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');
$root = dirname(__DIR__, 2);
$module = $root.'/application/modules/prx447_specbench';

class Kohana { public static $config; }
class Prx447ContractConfig {
    public array $data;
    function __construct(array $data) { $this->data = $data; }
    function load($name) { return $name === 'acl' ? new Prx447ContractConfig(['prx447.view' => ['admin'], 'prx447.run' => ['admin']]) : $this; }
    function get($key, $default = NULL) { return $this->data[$key] ?? $default; }
    function as_array() { return $this->data; }
}
Kohana::$config = new Prx447ContractConfig(require $module.'/config/prx447_specbench.php');
class Log { const ERROR = 3; const WARNING = 4; const INFO = 6; }
class Log_Plain { public static array $events = []; static function event($level, $msg, array $ctx = []) { self::$events[] = strtr($msg, $ctx); } }

require_once $root.'/application/classes/Prx/DomainError.php';
foreach (['Prx/Principal', 'Prx/Actor', 'Prx/Acl'] as $name) require_once $root.'/application/classes/'.$name.'.php';
require $root.'/application/modules/prx400_specflow/classes/Prx400/Error.php';
require $root.'/application/modules/prx400_specflow/classes/Service/Prx400/Templates.php';
foreach (['Prx447/Error', 'Prx447/Messages', 'Policy/Prx447/Bench', 'Service/Prx447/Limits', 'Service/Prx447/Bench', 'Service/Prx447/Worker'] as $name)
    require $module.'/classes/'.$name.'.php';

$n = 0;
function verify447(bool $ok, string $what): void { global $n; $n++; if (!$ok) throw new RuntimeException('prx447 contract #'.$n.': '.$what); }
function error447(string $code, callable $fn): void {
    try { $fn(); } catch (Prx_DomainError $e) { verify447($e->getMessage() === $code, 'код '.$code.', получен '.$e->getMessage()); return; }
    throw new RuntimeException('prx447: ожидалась ошибка '.$code);
}

// OCR: движки и параметры tesseract — белые списки (как engines.py).
[$label, $params] = Service_Prx447_Bench::ocr_stage(['engine' => 'tesseract', 'psm' => '6', 'text_mode' => 'layout']);
verify447($params === ['engine' => 'tesseract', 'psm' => 6, 'text_mode' => 'layout'], 'tesseract params');
verify447(str_contains($label, 'psm 6'), 'label');
verify447(Service_Prx447_Bench::ocr_stage(['engine' => 'pdf_layout', 'psm' => '99'])[1] === ['engine' => 'pdf_layout'], 'psm игнорируется у других движков');
foreach ([['engine' => 'magic'], ['engine' => 'tesseract', 'psm' => '7'], ['engine' => 'tesseract', 'psm' => '6x'],
          ['engine' => 'tesseract', 'text_mode' => 'html'], []] as $bad)
    error447('stage_invalid', fn () => Service_Prx447_Bench::ocr_stage($bad));
$engines_py = (string) file_get_contents($root.'/workers/prx_workers/handlers/prx447_specbench/engines.py');
preg_match('/ENGINES = \(([^)]*)\)/', $engines_py, $m);
verify447(array_keys(Service_Prx447_Bench::ENGINES) === array_map(fn ($s) => trim($s, " \"'"), array_filter(array_map('trim', explode(',', $m[1])))), 'движки PHP = воркер');
preg_match('/PSM = \(([^)]*)\)/', $engines_py, $m);
verify447(array_keys(Service_Prx447_Bench::PSM) === array_map('intval', array_filter(array_map('trim', explode(',', $m[1])))), 'psm PHP = воркер');

// LLM: vision без источника; лишние указания отклоняются.
[$label, $params, $source] = Service_Prx447_Bench::llm_stage(1, ['mode' => 'vision', 'prompt_extra' => "  кол-во в кг \r\n в примечании "]);
verify447($source === NULL && $params['mode'] === 'vision' && $params['prompt_extra'] === "кол-во в кг \n в примечании", 'vision');
error447('stage_invalid', fn () => Service_Prx447_Bench::llm_stage(1, ['mode' => 'audio']));
error447('stage_invalid', fn () => Service_Prx447_Bench::llm_stage(1, ['mode' => 'vision', 'prompt_extra' => str_repeat('я', 2001)]));
error447('source_required', fn () => Service_Prx447_Bench::llm_stage(1, ['mode' => 'hybrid', 'source_stage_id' => 'abc']));
$llm_py = (string) file_get_contents($root.'/workers/prx_workers/handlers/prx447_specbench/llm.py');
verify447(str_contains($llm_py, 'MODES = ("text", "vision", "hybrid")') && array_keys(Service_Prx447_Bench::LLM_MODES) === ['text', 'vision', 'hybrid'], 'режимы LLM = воркер');
verify447(str_contains($llm_py, 'MAX_PROMPT_EXTRA = 2000'), 'предел указаний = воркер');

// Черновик шаблона: проверка prx400, код .draft не спорит со встроенным.
$generic = json_decode((string) file_get_contents($root.'/application/modules/prx400_specflow/config/templates/spec_generic_v1.json'), TRUE);
$draft = Service_Prx447_Bench::draft(json_encode($generic, JSON_UNESCAPED_UNICODE));
verify447($draft['template_id'] === 'spec_generic_v1.draft', 'код черновика: '.$draft['template_id']);
verify447(Service_Prx447_Bench::draft(json_encode(['template_id' => 'x.draft'] + $generic))['template_id'] === 'x.draft', 'суффикс не удваивается');
error447('template_json_invalid', fn () => Service_Prx447_Bench::draft('{"a":'));
error447('template_json_invalid', fn () => Service_Prx447_Bench::draft('[1,2]'));
error447('template_invalid', fn () => Service_Prx447_Bench::draft('{"template_id":"x"}'));
$bad_regex = $generic;
$bad_regex['table_rules']['skip_line_patterns'] = ['(?P<x>a)'];
error447('template_invalid_regex', fn () => Service_Prx447_Bench::draft(json_encode($bad_regex)));
$no_pos = $generic;
unset($no_pos['table_rules']['columns']['pos']);
error447('template_invalid_column', fn () => Service_Prx447_Bench::draft(json_encode($no_pos)));
error447('template_too_large', fn () => Service_Prx447_Bench::draft(str_repeat(' ', 70000)));

// Сводки результатов: только числа и короткие коды, что бы ни прислал воркер.
$s = Service_Prx447_Worker::summary('pages', ['pages' => [['has_text_layer' => TRUE], ['has_text_layer' => FALSE]], 'duration_ms' => 1200]);
verify447($s['pages'] === 2 && $s['text_layer_pages'] === 1 && $s['duration_ms'] === 1200, 'pages summary');
$s = Service_Prx447_Worker::summary('ocr', ['pages' => [['mean_conf' => 80], ['mean_conf' => 90], ['text' => '']], 'chars' => 500, 'provider' => '<script>', 'warnings' => ['a']]);
verify447($s['chars'] === 500 && $s['mean_conf'] === 85.0 && $s['provider'] === '' && $s['warnings'] === 1, 'ocr summary');
$s = Service_Prx447_Worker::summary('template', ['rows' => [[], []], 'error' => 'header_not_found', 'template' => ['id' => 'spec_generic_v1'],
    'header' => ['line' => 3], 'math' => ['row_errors' => [1], 'gaps' => []]]);
verify447($s['rows'] === 2 && $s['error'] === 'header_not_found' && $s['template_id'] === 'spec_generic_v1' && $s['header_line'] === 3 && $s['row_errors'] === 1, 'template summary');
$s = Service_Prx447_Worker::summary('llm', ['rows' => 'not a list', 'failed_pages' => -1, 'model' => str_repeat('m', 200)]);
verify447($s['rows'] === 0 && $s['failed_pages'] === NULL && mb_strlen($s['model']) === 80, 'llm summary');

// PNG: размер из IHDR, не-PNG — отказ.
$png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 1600, 2263)."\x08\x02\x00\x00\x00";
verify447(Service_Prx447_Worker::png_size($png) === [1600, 2263], 'png size');
error447('invalid_image', fn () => Service_Prx447_Worker::png_size('GIF89a'.str_repeat("\0", 30)));
error447('invalid_image', fn () => Service_Prx447_Worker::png_size("\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 0, 10)));

// JSONB из PDO — строка: present() декодирует и не отдаёт лишнего.
$p = Service_Prx447_Bench::present(['id' => '5', 'kind' => 'ocr', 'label' => 'OCR', 'status' => 'failed', 'params' => '{"engine":"tesseract"}',
    'summary' => '{"chars":10}', 'error_code' => 'ocr_unavailable', 'job_id' => 77, 'result_file_id' => 9, 'source_stage_id' => NULL]);
verify447($p['id'] === 5 && $p['params'] === ['engine' => 'tesseract'] && $p['summary'] === ['chars' => 10], 'present decode');
verify447(!isset($p['job_id']) && !isset($p['result_file_id']) && $p['source_stage_id'] === NULL, 'present без служебных полей');
verify447(str_contains($p['error_text'], 'tesseract'), 'текст ошибки');

// Коды ошибок: воркер сообщает только то, что PHP принимает, и наоборот.
$handler = (string) file_get_contents($root.'/workers/prx_workers/handlers/prx447_specbench/handler.py');
preg_match('/REPORTED_CODES = \{(.*?)\}/s', $handler, $m);
preg_match_all('/"([a-z_]+)"/', $m[1], $codes);
$php = Service_Prx447_Bench::FAILED_CODES;
sort($php);
$py = $codes[1];
sort($py);
verify447($php === $py, 'FAILED_CODES = REPORTED_CODES');
foreach (array_merge($php, ['worker_lost', 'job_failed']) as $code) verify447(!str_starts_with(Prx447_Messages::text($code), 'Ошибка:'), 'текст для '.$code);

// Права: гость — 401, без ключа — 403, удаление — только автор.
$admin = new Prx_Actor(7, ['admin']);
$other = new Prx_Actor(8, ['admin']);
verify447(Policy_Prx447_Bench::require_run($admin) === 7, 'admin run');
error447('unauthorized', fn () => Policy_Prx447_Bench::require_view(new Prx_Actor(0, [])));
error447('forbidden', fn () => Policy_Prx447_Bench::require_view(new Prx_Actor(9, ['login'])));
Policy_Prx447_Bench::require_owner($admin, ['owner_id' => 7]);
error447('forbidden', fn () => Policy_Prx447_Bench::require_owner($other, ['owner_id' => 7]));

echo 'prx447 specbench contracts: '.$n." ok\n";
