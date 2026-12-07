<?php defined('SYSPATH') or die('No direct script access.');

// Лимиты prx452. Источник истины по именам — .env.example (секция prx452).
$integer = static function ($raw, int $default, int $min, int $max): int {
    $raw = trim((string) $raw);
    if ( ! preg_match('/\A[1-9][0-9]{0,8}\z/', $raw)) return $default;
    $value = (int) $raw;
    return $value >= $min && $value <= $max ? $value : $default;
};

return [
    // Текст заявки, символов Unicode. Длиннее — 413 content_too_large, без усечения.
    'max_content_chars' => $integer(getenv('PRX452_MAX_CONTENT_CHARS'), 20000, 100, 200000),
    // Срезов в одном запросе и вариантов в одном срезе.
    'max_slices' => $integer(getenv('PRX452_MAX_SLICES'), 100, 1, 300),
    'max_categories' => $integer(getenv('PRX452_MAX_CATEGORIES'), 50, 2, 200),
    // Длина названия среза и варианта, символов.
    'max_label_chars' => 200,
    'result_ttl_hours' => $integer(getenv('PRX452_TTL_HOURS'), 24, 1, 168),
    'task_timeout_sec' => $integer(getenv('PRX452_TASK_TIMEOUT_SEC'), 300, 30, 3600),
    'max_attempts' => $integer(getenv('PRX452_MAX_ATTEMPTS'), 3, 1, 10),
];
