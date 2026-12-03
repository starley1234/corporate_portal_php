<?php
/**
 * Локальный фейк Presidio Analyzer для tests/Contracts/prx451_detection.php.
 *
 * Исполняет присланные ad_hoc_recognizers через PCRE с флагами Presidio
 * (IGNORECASE | DOTALL | MULTILINE), отдаёт смещения в символах Unicode и
 * встроенный EMAIL_ADDRESS/URL — как настоящий контейнер на уровне контракта.
 * Context-усиление не моделируется. Режим отказа выбирается префиксом пути:
 *   /http500/analyze, /garbage/analyze, /offset/analyze, /slow/analyze, /auth/analyze.
 */
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$mode = trim(dirname($path), '/');

if ($path === '/health' OR substr($path, -7) === '/health')
{
    echo 'Presidio Analyzer service is up';
    return;
}

if ($mode === 'auth') { http_response_code(401); echo '{"error":"unauthorized"}'; return; }
if ($mode === 'http500') { http_response_code(500); echo '{"error":"No matching recognizers were found to serve the request."}'; return; }
if ($mode === 'garbage') { header('Content-Type: text/html'); echo '<html>internal stack trace</html>'; return; }
if ($mode === 'slow') { sleep(3); echo '[]'; return; }

$request = json_decode((string) file_get_contents('php://input'), TRUE);
if ( ! is_array($request) OR ! is_string($request['text'] ?? NULL) OR empty($request['language']))
{
    http_response_code(500);
    echo '{"error":"No text provided"}';
    return;
}

// Счётчик запросов — тест проверяет нарезку больших текстов на фрагменты.
$counter = sys_get_temp_dir().'/prx451_fake_'.($_SERVER['SERVER_PORT'] ?? '0').'.count';
// Один байт на запрос, дописывание под LOCK_EX атомарно: число запросов = размер файла.
file_put_contents($counter, '.', FILE_APPEND | LOCK_EX);

$text = $request['text'];
$wanted = $request['entities'] ?? NULL;
$results = [];
$push = static function (string $entity, int $byte_start, string $match, float $score) use (&$results, $text, $wanted) {
    if ($wanted !== NULL AND ! in_array($entity, $wanted, TRUE)) return;
    $start = mb_strlen(substr($text, 0, $byte_start), 'UTF-8');
    $results[] = ['entity_type' => $entity, 'start' => $start, 'end' => $start + mb_strlen($match, 'UTF-8'), 'score' => $score, 'analysis_explanation' => NULL];
};

foreach ($request['ad_hoc_recognizers'] ?? [] as $recognizer)
{
    foreach ($recognizer['patterns'] as $pattern)
    {
        if (preg_match_all('/(*UCP)'.str_replace('/', '\/', $pattern['regex']).'/isum', $text, $m, PREG_OFFSET_CAPTURE))
        {
            foreach ($m[0] as [$match, $offset]) if ($match !== '') $push($recognizer['supported_entity'], $offset, $match, (float) $pattern['score']);
        }
    }
}

if (preg_match_all('/\b[\w.+-]+@[\w-]+(?:\.[\w-]+)+\b/u', $text, $m, PREG_OFFSET_CAPTURE))
{
    foreach ($m[0] as [$match, $offset])
    {
        $push('EMAIL_ADDRESS', $offset, $match, 1.0);
        $at = strpos($match, '@');
        $push('URL', $offset + $at + 1, substr($match, $at + 1), 0.5); // как Presidio: домен внутри email
    }
}
if (preg_match_all('~https?://[^\s"\'<>]+~u', $text, $m, PREG_OFFSET_CAPTURE))
{
    foreach ($m[0] as [$match, $offset]) $push('URL', $offset, $match, 0.6);
}

if ($mode === 'offset')
{
    $results[] = ['entity_type' => 'EMAIL_ADDRESS', 'start' => 0, 'end' => mb_strlen($text, 'UTF-8') + 5, 'score' => 1.0];
}

header('Content-Type: application/json');
echo json_encode($results, JSON_UNESCAPED_UNICODE);
