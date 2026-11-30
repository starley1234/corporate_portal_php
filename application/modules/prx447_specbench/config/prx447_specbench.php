<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Настройки стенда prx447. Числовые пределы — env с границами (как prx400):
 * мусор или выход за границы → значение по умолчанию. Читать только через
 * Service_Prx447_Limits. PRX447_MAX_PDF_BYTES и PRX447_MAX_RESULT_BYTES
 * читает и воркер (handlers/prx447_specbench/limits.py) — одно значение.
 */
$integer = static function ($raw, int $default, int $min, int $max): int {
    $raw = trim((string) $raw);
    if ( ! preg_match('/\A[0-9]{1,9}\z/', $raw)) return $default;
    $value = (int) $raw;
    return $value >= $min && $value <= $max ? $value : $default;
};
$mib = 1024 ** 2;

return [
    'max_pdf_bytes'    => $integer(getenv('PRX447_MAX_PDF_BYTES'), 20 * $mib, $mib, 100 * $mib),
    'max_result_bytes' => $integer(getenv('PRX447_MAX_RESULT_BYTES'), 16 * $mib, $mib, 64 * $mib),
    // PNG страницы (ширина PRX447_RENDER_WIDTH, по умолчанию 1600 px).
    'max_page_bytes'   => $integer(getenv('PRX447_MAX_PAGE_BYTES'), 8 * $mib, 256 * 1024, 32 * $mib),
    'max_pages'        => $integer(getenv('PRX447_MAX_PAGES'), 30, 1, 200),
    'max_stages'       => $integer(getenv('PRX447_MAX_STAGES'), 40, 4, 200),
    'task_timeout_sec' => $integer(getenv('PRX447_TASK_TIMEOUT_SEC'), 1800, 60, 7200),
    // Черновик шаблона JSON на стенде.
    'max_template_bytes' => $integer(getenv('PRX447_MAX_TEMPLATE_BYTES'), 65536, 4096, 1048576),
    // Хранение: прогонов на стенде у сотрудника; старше — удаляются при новой загрузке.
    'keep_runs'        => $integer(getenv('PRX447_KEEP_RUNS'), 30, 1, 1000),
];
