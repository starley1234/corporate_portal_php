<?php defined('SYSPATH') or die('No direct script access.');

$integer = static function ($raw, int $default, int $min, int $max): int {
    $raw = trim((string) $raw);
    if ( ! preg_match('/\A[1-9][0-9]{0,8}\z/', $raw)) return $default;
    $value = (int) $raw;
    return $value >= $min && $value <= $max ? $value : $default;
};

return [
    'max_content_chars' => $integer(getenv('PRX406_MAX_CONTENT_CHARS'), 100000, 100, 200000),
    'max_request_bytes' => $integer(getenv('PRX406_MAX_REQUEST_BYTES'), 524288, 4096, 2097152),
    'max_prompt_chars' => 16000,
    'max_schema_bytes' => 65536,
    'max_result_bytes' => 1048576,
    'result_ttl_hours' => $integer(getenv('PRX406_TTL_HOURS'), 24, 1, 168),
    'task_timeout_sec' => $integer(getenv('PRX406_TASK_TIMEOUT_SEC'), 300, 30, 3600),
    'max_attempts' => $integer(getenv('PRX406_MAX_ATTEMPTS'), 3, 1, 10),
];
