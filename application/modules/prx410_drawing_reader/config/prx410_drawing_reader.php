<?php defined('SYSPATH') or die('No direct script access.');

// Пределы и сроки. Значения по умолчанию и диапазоны синхронизированы с
// workers/prx_workers/handlers/prx410_drawing_reader/handler.py (MAX_FILE_BYTES).
$integer = static function ($raw, int $default, int $min, int $max): int {
    $raw = trim((string) $raw);
    if ( ! preg_match('/\A[1-9][0-9]{0,8}\z/', $raw)) return $default;
    $value = (int) $raw;
    return $value >= $min && $value <= $max ? $value : $default;
};
$mib = 1024 ** 2;

return [
    // Исходный чертёж: DXF или PDF-лист. Больше 150 МБ воркер не принимает.
    'max_file_bytes' => $integer(getenv('PRX410_MAX_FILE_BYTES'), 150 * $mib, $mib, 150 * $mib),
    // Профиль разбора (JSON) — ограничение, не схема: схему проверяет воркер.
    'max_profile_bytes' => 32 * 1024,
    // Результат drawing-result.v1 (JSON). Потолок — 10 МБ: prx212 пишет результат через put() без своего лимита,
    // а его лимит по умолчанию (upload_max_size) как раз 10 МБ. Больше — менять вместе с prx212.
    'max_result_bytes' => $integer(getenv('PRX410_MAX_RESULT_BYTES'), 10 * $mib, $mib, 10 * $mib),
    'result_ttl_hours' => $integer(getenv('PRX410_RESULT_TTL_HOURS'), 24, 1, 168),
    // PDF через VLM идёт по тайлам: таймаут задачи длиннее, чем у OCR.
    'task_timeout_sec' => $integer(getenv('PRX410_TASK_TIMEOUT_SEC'), 900, 60, 7200),
    'max_attempts' => $integer(getenv('PRX410_MAX_ATTEMPTS'), 2, 1, 10),
];
