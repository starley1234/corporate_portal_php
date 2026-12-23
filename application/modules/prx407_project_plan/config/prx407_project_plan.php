<?php defined('SYSPATH') or die('No direct script access.');

$integer = static function ($raw, int $default, int $min, int $max): int {
    $raw = trim((string) $raw);
    if ( ! preg_match('/\A[1-9][0-9]{0,9}\z/', $raw)) return $default;
    $value = (int) $raw;
    return $value >= $min && $value <= $max ? $value : $default;
};

return [
    'max_files' => $integer(getenv('PRX407_MAX_FILES'), 20, 1, 50),
    'max_file_bytes' => $integer(getenv('PRX407_MAX_FILE_BYTES'), 26214400, 1024, 104857600),
    'max_pages' => $integer(getenv('PRX407_MAX_PAGES'), 200, 1, 1000),
    'max_text_bytes' => $integer(getenv('PRX407_MAX_TEXT_BYTES'), 4194304, 1024, 16777216),
    'max_paragraphs' => 20000,
    'max_chunks' => $integer(getenv('PRX407_MAX_CHUNKS'), 600, 1, 5000),
    'ttl_hours' => $integer(getenv('PRX407_TTL_HOURS'), 720, 1, 8760),
    'approved_ttl_hours' => $integer(getenv('PRX407_APPROVED_TTL_HOURS'), 8760, 24, 87600),
    'task_timeout_sec' => $integer(getenv('PRX407_TASK_TIMEOUT_SEC'), 1200, 60, 3600),
    'max_attempts' => $integer(getenv('PRX407_MAX_ATTEMPTS'), 3, 1, 10),
];
