<?php
/**
 * prx451: поиск чувствительных данных без БД и без настоящего Presidio.
 *
 * Проверяет: правила (PCRE + примеры), кодировки, тип содержимого, нарезку
 * 10 МиБ на фрагменты, нормализацию и перекрытия, валидаторы, разбор ответа
 * Presidio и коды ошибок, тело API, а также настоящий cURL multi против
 * локального фейка (tests/Support/presidio_fake.php) — полный путь до JSON
 * в формате контракта. Настоящий Presidio проверяет tests/Smoke/Prx451PresidioLiveTest.php.
 */
if (!defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');
$root = dirname(__DIR__, 2);
$module = $root.'/application/modules/prx451_data_detection';

class Log { const INFO = 6; const ERROR = 3; }
class Log_Plain { public static array $lines = []; public static function event($level, $message, array $values = []) { self::$lines[] = strtr($message, $values); } }
class Event { public static array $published = []; public static function publish($name, array $payload, $initiator) { self::$published[] = [$name, $payload, $initiator]; } }
class Prx451ConfigProbe { public function __construct(private array $data) {} public function as_array(): array { return $this->data; } }
class Prx451ConfigLoader { public array $override = []; public function load($name) { $data = require dirname(__DIR__, 2).'/application/modules/prx451_data_detection/config/'.$name.'.php'; return new Prx451ConfigProbe(array_replace_recursive($data, $this->override)); } }
class Kohana { public static $config; }
Kohana::$config = new Prx451ConfigLoader;

require_once $root.'/application/classes/Prx/DomainError.php';
foreach (['Prx451/Error', 'Service/Prx451/Rules', 'Service/Prx451/Input', 'Service/Prx451/Chunker', 'Service/Prx451/Presidio', 'Service/Prx451/Normalizer', 'Service/Prx451/Detector'] as $class)
{
    require $module.'/classes/'.$class.'.php';
}

$n = 0;
function verify451($ok, string $what = '') { global $n; $n++; if (!$ok) throw new RuntimeException('prx451 contract mismatch #'.$n.($what !== '' ? ' ('.$what.')' : '')); }
function error451(string $code, int $status, callable $fn) {
    try { $fn(); } catch (Prx451_Error $e) { verify451($e->getMessage() === $code && $e->getCode() === $status, "$code/$status got {$e->getMessage()}/{$e->getCode()}"); return; }
    throw new RuntimeException("prx451: expected error $code");
}

// --- 1. Правила: JSON-схема, PCRE-компиляция и примеры ---------------------
$doc = json_decode(file_get_contents($module.'/rules/recognizers.json'), TRUE);
verify451(is_array($doc) && $doc['version'] === 1 && count($doc['rules']) >= 30, 'rules file');
$config = Service_Prx451_Detector::config();
foreach ($doc['rules'] as $rule)
{
    verify451(in_array($rule['category'], $config['categories'], TRUE), 'category '.$rule['id']);
    foreach ($rule['patterns'] as $p)
    {
        // Флаги Presidio: IGNORECASE | DOTALL | MULTILINE; UCP — как Unicode \w в Python.
        verify451(@preg_match('/(*UCP)'.str_replace('/', '\/', $p['regex']).'/isum', '') !== FALSE, 'PCRE compile '.$rule['id'].'/'.$p['name']);
    }
    $all = function (string $text) use ($rule): array {
        $out = [];
        foreach ($rule['patterns'] as $p)
        {
            preg_match_all('/(*UCP)'.str_replace('/', '\/', $p['regex']).'/isum', $text, $m);
            $out = array_merge($out, $m[0]);
        }
        return $out;
    };
    foreach ($rule['examples']['match'] as [$text, $value]) verify451(in_array($value, $all($text), TRUE), 'match '.$rule['id'].': '.$text);
    foreach ($rule['examples']['no_match'] ?? [] as $text) verify451($all($text) === [], 'no_match '.$rule['id'].': '.$text);
}
$rules = Service_Prx451_Rules::all();
verify451(isset($rules['PRX451_PASSWORD_ASSIGNMENT']) && !isset($rules['PRX451_PASSWORD_ASSIGNMENT']['examples']), 'examples are not sent');
$ad_hoc = Service_Prx451_Rules::ad_hoc('en', ['tokens']);
verify451($ad_hoc !== [] && count(array_unique(array_column($ad_hoc, 'supported_entity'))) === count($ad_hoc), 'one entity per recognizer');
verify451(array_unique(array_map(fn ($r) => $rules[$r['supported_entity']]['category'], $ad_hoc)) === ['tokens'], 'category filter');
verify451($ad_hoc[0]['supported_language'] === 'en' && isset($ad_hoc[0]['patterns'][0]['regex'], $ad_hoc[0]['patterns'][0]['score']), 'presidio recognizer shape');
error451('rules_unavailable', 503, fn () => Service_Prx451_Rules::all('/nonexistent/rules.json'));

// --- 2. Кодировки -----------------------------------------------------------
verify451(Service_Prx451_Input::decode('plain ascii')['encoding'] === 'ascii');
verify451(Service_Prx451_Input::decode('Пароль')['encoding'] === 'utf-8');
$bom = Service_Prx451_Input::decode("\xEF\xBB\xBFkey=1");
verify451($bom['text'] === 'key=1' && $bom['encoding'] === 'utf-8', 'BOM stripped');
$latin = Service_Prx451_Input::decode("Jos\xE9 M\xFCller pwd=caf\xE9");
verify451($latin['encoding'] === 'iso-8859-1' && $latin['text'] === 'José Müller pwd=café', 'latin1 auto');
verify451(mb_strlen($latin['text']) === strlen("Jos\xE9 M\xFCller pwd=caf\xE9"), 'latin1 offsets == bytes');
verify451(Service_Prx451_Input::decode("caf\xC3\xA9", 'iso-8859-1')['text'] === 'cafÃ©', 'explicit latin1');
error451('invalid_encoding', 422, fn () => Service_Prx451_Input::decode('Пароль', 'ascii'));
error451('invalid_encoding', 422, fn () => Service_Prx451_Input::decode("caf\xE9", 'utf-8'));
error451('unsupported_encoding', 415, fn () => Service_Prx451_Input::decode("\xFF\xFEp\0a\0"));
error451('invalid_option', 422, fn () => Service_Prx451_Input::decode('x', 'koi8-r'));
error451('unsupported_file', 415, fn () => Service_Prx451_Input::assert_text("PK\x03\x04\0\0binary"));
verify451(Service_Prx451_Input::encoding_option('Latin1') === 'iso-8859-1' && Service_Prx451_Input::encoding_option(NULL) === 'auto');

// --- 3. Тип содержимого -----------------------------------------------------
$ext = $config['extensions'];
$type = fn ($text, $req = NULL, $file = NULL) => Service_Prx451_Input::input_type($text, $req, $file, $file !== NULL, $ext);
verify451($type('{"password": "x"}') === 'json', 'json');
verify451($type('[1,2') === 'text' || $type('[1,2') === 'code', 'broken json is not json');
verify451($type("<?xml version=\"1.0\"?>\n<cfg><password>x</password></cfg>") === 'xml', 'xml');
verify451($type("<!DOCTYPE html><html><body>hi</body></html>") === 'html', 'html');
verify451($type("# Title\n\nSome text\n\n- item one\n- item two\n\n[link](http://x)") === 'markdown', 'markdown');
verify451($type("<?php\n\$password = 'admin123';\n") === 'code', 'php');
verify451($type("import os\ndef main():\n    password = 'x'\n    return password\n") === 'code', 'python');
verify451($type("DB_HOST=localhost\nDB_PASSWORD=secret\nDB_PORT=5432\n") === 'code', 'env');
verify451($type("Привет! Меня зовут Иван. Мой телефон указан ниже.\nСпасибо за внимание.") === 'text', 'prose');
verify451($type('anything', 'code') === 'code' && $type('{"a":1}', NULL, 'settings.yml') === 'code_file', 'explicit & extension');
verify451($type('x', NULL, 'Dockerfile') === 'code_file' && $type('A=1', NULL, '.env') === 'code_file', 'names without extension');
verify451($type('{"a":1}', NULL, 'data.bin') === 'json_file', 'unknown extension → sniff');
error451('invalid_option', 422, fn () => $type('x', 'pdf'));

// --- 4. Нарезка: склейка, смещения в символах, UTF-8 не рвётся ----------------
$line = "Строка с паролем password = 'x' и почтой user@example.com\n";
$big = str_repeat($line, 3000);
$chunks = Service_Prx451_Chunker::split($big, 20000, 2000);
verify451(count($chunks) > 5, 'chunked');
$joined = '';
foreach ($chunks as $i => $c)
{
    verify451(mb_check_encoding($c['text'], 'UTF-8'), 'chunk is valid UTF-8');
    verify451($c['offset'] === mb_strlen($joined), 'offset in chars');
    $own = mb_substr($c['text'], 0, $c['own_length']);
    verify451($i === count($chunks) - 1 || mb_substr($own, -1) === "\n", 'cut at newline');
    $joined .= $own;
}
verify451($joined === $big, 'chunks reassemble');
$nolines = str_repeat('ж', 30000);
$parts = Service_Prx451_Chunker::split($nolines, 10000, 1000);
verify451(implode('', array_map(fn ($c) => mb_substr($c['text'], 0, $c['own_length']), $parts)) === $nolines, 'hard cut keeps characters');
verify451(Service_Prx451_Chunker::split('short', 10000, 100) === [['text' => 'short', 'offset' => 0, 'own_length' => 5]], 'single chunk');

// --- 5. Нормализация, перекрытия, валидаторы, строки --------------------------
$text = "password = 'sk_live_abc123xyz456'\nmail user@example.com\n";
$chunk = [['text' => $text, 'offset' => 0, 'own_length' => mb_strlen($text)]];
$resp = [[
    ['entity_type' => 'PRX451_PASSWORD_ASSIGNMENT', 'start' => 0, 'end' => 33, 'score' => 0.85],
    ['entity_type' => 'PRX451_STRIPE_SECRET_KEY', 'start' => 12, 'end' => 32, 'score' => 0.95],
    ['entity_type' => 'EMAIL_ADDRESS', 'start' => 39, 'end' => 55, 'score' => 1.0],
    ['entity_type' => 'URL', 'start' => 44, 'end' => 55, 'score' => 0.5],
    ['entity_type' => 'DATE_TIME', 'start' => 34, 'end' => 38, 'score' => 0.85],
    ['entity_type' => 'UNKNOWN_ENTITY', 'start' => 0, 'end' => 3, 'score' => 1.0],
]];
$details = Service_Prx451_Normalizer::details($chunk, $resp, $config, $rules);
$types = array_column($details, 'type');
verify451($types === ['password_pattern', 'api_key', 'email'], 'overlaps: '.implode(',', $types));
verify451($details[0]['original_value'] === "password = 'sk_live_abc123xyz456'" && $details[0]['category'] === 'credentials');
verify451($details[1]['original_value'] === 'sk_live_abc123xyz456' && $details[1]['category'] === 'api_keys' && $details[1]['rule'] === 'stripe_secret_key');
verify451($details[2]['original_value'] === 'user@example.com' && $details[2]['rule'] === 'presidio:EMAIL_ADDRESS');
$lined = Service_Prx451_Normalizer::add_lines($text, $details);
verify451(array_column($lined, 'line') === [1, 1, 2], 'lines');
$only = Service_Prx451_Normalizer::details($chunk, $resp, $config, $rules, ['categories' => ['personal_data']]);
verify451(array_column($only, 'type') === ['email'], 'category filter');
$strict = Service_Prx451_Normalizer::details($chunk, $resp, $config, $rules, ['min_score' => 0.9]);
verify451(array_column($strict, 'type') === ['api_key', 'email'], 'min_score');
// Перекрытие фрагментов: находка, начавшаяся в «чужой» части, отбрасывается.
$two = [['text' => 'aaaa user@example.com', 'offset' => 100, 'own_length' => 4]];
verify451(Service_Prx451_Normalizer::details($two, [[['entity_type' => 'EMAIL_ADDRESS', 'start' => 5, 'end' => 21, 'score' => 1.0]]], $config, $rules) === [], 'overlap belongs to next chunk');
$shift = Service_Prx451_Normalizer::details([['text' => 'ab user@example.com', 'offset' => 100, 'own_length' => 19]], [[['entity_type' => 'EMAIL_ADDRESS', 'start' => 3, 'end' => 19, 'score' => 1.0]]], $config, $rules);
verify451($shift[0]['start_index'] === 103 && $shift[0]['end_index'] === 119, 'global offsets');
// Один и тот же диапазон двумя правилами одной категории — одна находка, самая уверенная.
$dup = Service_Prx451_Normalizer::resolve([
    ['type' => 'phone', 'category' => 'personal_data', 'start_index' => 0, 'end_index' => 10, 'score' => 0.7, 'original_value' => 'x', 'rule' => 'phone_ru'],
    ['type' => 'phone', 'category' => 'personal_data', 'start_index' => 0, 'end_index' => 10, 'score' => 0.75, 'original_value' => 'x', 'rule' => 'presidio:PHONE_NUMBER'],
], []);
verify451(count($dup) === 1 && $dup[0]['rule'] === 'presidio:PHONE_NUMBER', 'same span dedupe');
// URL без схемы — домен; дата без цифр — шум NER.
$net = Service_Prx451_Normalizer::details([['text' => 'see corp.example.ru today', 'offset' => 0, 'own_length' => 25]],
    [[['entity_type' => 'URL', 'start' => 4, 'end' => 19, 'score' => 0.5], ['entity_type' => 'DATE_TIME', 'start' => 20, 'end' => 25, 'score' => 0.85]]], $config, $rules);
verify451(array_column($net, 'type') === ['domain'], 'domain & date noise');
// Валидаторы.
verify451(Service_Prx451_Normalizer::validate('jwt', 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.sig') === TRUE);
verify451(Service_Prx451_Normalizer::validate('jwt', 'eyJub3Rqc29uOi.eyJzdWIiOiIxIn0.sig') === FALSE);
verify451(Service_Prx451_Normalizer::validate('snils', '112-233-445 95') === TRUE && Service_Prx451_Normalizer::validate('snils', '112-233-445 96') === FALSE);
verify451(Service_Prx451_Normalizer::validate('swift_bic', 'SABRRUMM') === TRUE && Service_Prx451_Normalizer::validate('swift_bic', 'PASSWORD') === FALSE);
verify451(Service_Prx451_Normalizer::validate('unknown', 'x') === NULL);
// Подсветка: плоская разметка без вложенных находок.
$seg = Service_Prx451_Normalizer::segments('ab cd ef', [
    ['start_index' => 3, 'end_index' => 5], ['start_index' => 0, 'end_index' => 2], ['start_index' => 3, 'end_index' => 4],
]);
verify451(array_column($seg, 'text') === ['ab', ' ', 'cd', ' ef'] && array_column($seg, 'index') === [1, NULL, 0, NULL], 'segments');
verify451(Service_Prx451_Normalizer::summary($details, $config['categories']) === ['credentials' => 1, 'tokens' => 0, 'api_keys' => 1, 'personal_data' => 1, 'financial' => 0, 'network' => 0]);

// --- 6. Ответ Presidio и коды ошибок -----------------------------------------
$ok = Service_Prx451_Presidio::parse(200, '[{"entity_type":"EMAIL_ADDRESS","start":0,"end":5,"score":1,"analysis_explanation":null}]', 5);
verify451($ok === [['entity_type' => 'EMAIL_ADDRESS', 'start' => 0, 'end' => 5, 'score' => 1.0]], 'parse');
verify451(Service_Prx451_Presidio::parse(200, '[]', 0) === []);
foreach ([[401, 'presidio_auth', 503], [403, 'presidio_auth', 503], [413, 'presidio_rejected', 502], [500, 'presidio_error', 502], [302, 'presidio_invalid_response', 502]] as [$status, $code, $http])
{
    error451($code, $http, fn () => Service_Prx451_Presidio::parse($status, '<html>secret upstream page</html>', 10));
}
error451('presidio_invalid_response', 502, fn () => Service_Prx451_Presidio::parse(200, 'not json', 10));
error451('presidio_invalid_response', 502, fn () => Service_Prx451_Presidio::parse(200, '{"error":"x"}', 10));
error451('presidio_invalid_response', 502, fn () => Service_Prx451_Presidio::parse(200, '[{"entity_type":"X","start":"0","end":5,"score":1}]', 10));
error451('presidio_invalid_response', 502, fn () => Service_Prx451_Presidio::parse(200, '[{"entity_type":"X","start":3,"end":20,"score":1}]', 10));

// --- 7. Параметры, тело API, лимит запроса -----------------------------------
$opt = Service_Prx451_Detector::options(['language' => 'EN', 'categories' => 'tokens, api_keys', 'min_score' => '0.7', 'unknown' => 'x'], $config);
verify451($opt['language'] === 'en' && $opt['categories'] === ['tokens', 'api_keys'] && $opt['min_score'] === 0.7 && $opt['input_type'] === 'auto');
verify451(Service_Prx451_Detector::options([], $config)['categories'] === NULL);
foreach ([['language' => 'xx'], ['categories' => ['nope']], ['min_score' => '2'], ['min_score' => 'abc'], ['language' => ['en']], ['input_type' => 'exe']] as $bad)
{
    error451('invalid_option', 422, fn () => Service_Prx451_Detector::options($bad, $config));
}
$req = Service_Prx451_Detector::presidio_request($config, $rules, 'en', ['network']);
verify451(in_array('IP_ADDRESS', $req['entities'], TRUE) && !in_array('EMAIL_ADDRESS', $req['entities'], TRUE) && in_array('PRX451_HOST_PORT', $req['entities'], TRUE), 'entities follow categories');
verify451($req['language'] === 'en' && $req['return_decision_process'] === FALSE && !isset($req['text']));
Service_Prx451_Detector::assert_request_size(1000, '2M', 0);
error451('text_too_large', 413, fn () => Service_Prx451_Detector::assert_request_size(3000000, '2M', 0));
error451('text_too_large', 413, fn () => Service_Prx451_Detector::assert_request_size(5000, '0', 4096));

class Controller_Prx150_Machine { public $request, $response, $answer;
    protected function respond(callable $fn): void { throw new LogicException('GET must not authenticate'); }
    protected function _json_response($data, $status) { $this->answer = [$data, $status]; }
    public function after() {} }
class Request { const POST = 'POST'; function method() { return 'GET'; } }
class Prx451ResponseProbe { public $values = []; function headers($k, $v = NULL) { $this->values[$k] = $v; } function status() { return 405; } }
require $module.'/classes/Controller/Prx451/Api.php';
[$t, $o] = Controller_Prx451_Api::body('{"text":"pwd=1","language":"en","encoding":"iso-8859-1"}', 'application/json', []);
verify451($t === 'pwd=1' && $o === ['language' => 'en'], 'json body (encoding dropped)');
[$t, $o] = Controller_Prx451_Api::body('', 'application/x-www-form-urlencoded', ['text' => 'abc', 'input_type' => 'code']);
verify451($t === 'abc' && $o === ['input_type' => 'code'], 'form body');
error451('invalid_json', 400, fn () => Controller_Prx451_Api::body('{broken', 'application/json', []));
error451('invalid_json', 400, fn () => Controller_Prx451_Api::body('["list"]', 'application/json', []));
error451('text_required', 400, fn () => Controller_Prx451_Api::body('{"text":""}', 'application/json', []));
error451('text_required', 400, fn () => Controller_Prx451_Api::body('{"text":["x"]}', 'application/json', []));
$api = new Controller_Prx451_Api; $api->request = new Request; $api->response = new Prx451ResponseProbe; $api->action_analyze();
verify451($api->answer[1] === 405 && $api->answer[0]['error']['code'] === 'method_not_allowed' && $api->response->values['Allow'] === 'POST', 'GET → 405 before key check');

// --- 8. Настоящий cURL multi против локального фейка Presidio ------------------
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, FALSE);
fclose($socket);
$port = (int) substr(strrchr($address, ':'), 1);
@unlink(sys_get_temp_dir().'/prx451_fake_'.$port.'.count');
$server = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', $address, __DIR__.'/../Support/presidio_fake.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, NULL, ['PHP_CLI_SERVER_WORKERS' => '4']);
try
{
    for ($i = 0; $i < 100; $i++) { $probe = @stream_socket_client('tcp://'.$address, $e1, $e2, 0.1); if ($probe) { fclose($probe); break; } usleep(20000); }
    Kohana::$config->override = ['presidio' => ['base_url' => 'http://'.$address, 'timeout' => 10, 'total_timeout' => 30]];

    $sample = "<?php\n// config\n\$password = 'admin123';\nstripe.api_key = 'sk_live_abc123xyz456';\n\$contact = 'user@example.com';\n";
    $result = Service_Prx451_Detector::analyze($sample, [], 7, NULL, 'config.php');
    verify451($result['status'] === 'success' && $result['input_type'] === 'code_file' && $result['encoding'] === 'ascii', 'envelope');
    verify451($result['input_length'] === mb_strlen($sample) && $result['found_count'] === count($result['details']), 'counts');
    $byType = [];
    foreach ($result['details'] as $d)
    {
        verify451(mb_substr($sample, $d['start_index'], $d['end_index'] - $d['start_index']) === $d['original_value'], 'coordinates match original');
        verify451(array_keys($d) === ['type', 'category', 'start_index', 'end_index', 'original_value', 'score', 'rule', 'line'], 'detail keys');
        $byType[$d['type']] = $d;
    }
    verify451(isset($byType['password_pattern'], $byType['api_key'], $byType['email']), 'found: '.implode(',', array_keys($byType)));
    verify451($byType['password_pattern']['original_value'] === "password = 'admin123'" && $byType['password_pattern']['line'] === 3);
    verify451($byType['api_key']['original_value'] === 'sk_live_abc123xyz456' && $byType['api_key']['category'] === 'api_keys');
    verify451(!isset($byType['domain']) && !isset($byType['url']), 'domain inside email suppressed');
    $event = end(Event::$published);
    verify451($event[0] === 'prx451.content.analyzed' && $event[2] === 7 && $event[1]['found_count'] === $result['found_count'], 'event');
    verify451(strpos(json_encode($event), 'admin123') === FALSE && strpos(implode("\n", Log_Plain::$lines), 'admin123') === FALSE, 'no values in event/log');

    // Кириллица: смещения в символах, а не в байтах.
    $ru = "Привет, пишите на почту иван@пример.рф или ivan@example.com. Пароль: Zx12345";
    $res = Service_Prx451_Detector::analyze($ru);
    foreach ($res['details'] as $d) verify451(mb_substr($ru, $d['start_index'], $d['end_index'] - $d['start_index']) === $d['original_value'], 'utf-8 offsets');
    verify451(in_array('Пароль: Zx12345', array_column($res['details'], 'original_value'), TRUE), 'cyrillic password');

    // 10 МиБ: нарезка на фрагменты, параллельные запросы, координаты по всему тексту.
    @unlink(sys_get_temp_dir().'/prx451_fake_'.$port.'.count');
    $block = str_repeat("filler line without secrets number ".str_repeat('x', 40)."\n", 200);
    $huge = '';
    $expect = [];
    while (strlen($huge) < 10 * 1024 * 1024 - 100000)
    {
        $huge .= $block;
        $expect[] = mb_strlen($huge) + strlen('token: ');
        $huge .= "token: ghp_1234567890abcdefghijklmnopqrstuvwxyz\n";
    }
    $started = microtime(TRUE);
    $res = Service_Prx451_Detector::analyze($huge, ['categories' => ['api_keys']]);
    $spent = microtime(TRUE) - $started;
    clearstatcache();
    $requests = (int) @filesize(sys_get_temp_dir().'/prx451_fake_'.$port.'.count');
    $expected = count(Service_Prx451_Chunker::split($huge, (int) $config['limits']['chunk_bytes'], (int) $config['limits']['chunk_overlap_bytes']));
    verify451($expected >= 100 && $requests === $expected, "one request per chunk: $requests of $expected");
    verify451(array_column($res['details'], 'start_index') === $expect, 'every token exactly once across chunk borders');
    verify451($res['input_length'] === mb_strlen($huge) && $res['input_type'] === 'text', 'huge envelope');
    echo sprintf("  10 MiB: %d фрагментов, %d находок, %.1f с\n", $requests, $res['found_count'], $spent);

    error451('text_too_large', 413, fn () => Service_Prx451_Detector::analyze(str_repeat('a', 10 * 1024 * 1024 + 1)));
    error451('text_required', 400, fn () => Service_Prx451_Detector::analyze(''));
    $blank = Service_Prx451_Detector::analyze("   \n\t  ");
    verify451($blank['found_count'] === 0 && $blank['details'] === [], 'whitespace only → no request');

    // Отказы контейнера — fail-closed, без деталей контейнера.
    foreach (['http500' => ['presidio_error', 502], 'garbage' => ['presidio_invalid_response', 502], 'offset' => ['presidio_invalid_response', 502], 'auth' => ['presidio_auth', 503]] as $mode => [$code, $status])
    {
        Kohana::$config->override['presidio']['base_url'] = 'http://'.$address.'/'.$mode;
        error451($code, $status, fn () => Service_Prx451_Detector::analyze('mail user@example.com'));
    }
    Kohana::$config->override['presidio'] = ['base_url' => 'http://'.$address.'/slow', 'timeout' => 1];
    error451('presidio_timeout', 504, fn () => Service_Prx451_Detector::analyze('x y z'));
    Kohana::$config->override['presidio'] = ['base_url' => 'http://127.0.0.1:1', 'timeout' => 5];
    error451('presidio_unavailable', 503, fn () => Service_Prx451_Detector::analyze('x y z'));
    Kohana::$config->override['presidio'] = ['base_url' => 'ftp://host'];
    error451('presidio_config', 503, fn () => Service_Prx451_Detector::analyze('x y z'));
    verify451(Service_Prx451_Detector::health()['ok'] === FALSE, 'health on bad config');
    Kohana::$config->override['presidio'] = ['base_url' => 'http://'.$address];
    verify451(Service_Prx451_Detector::health()['ok'] === TRUE, 'health ok');
}
finally
{
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    @unlink(sys_get_temp_dir().'/prx451_fake_'.$port.'.count');
}

echo "prx451 detection contract: $n checks OK\n";
