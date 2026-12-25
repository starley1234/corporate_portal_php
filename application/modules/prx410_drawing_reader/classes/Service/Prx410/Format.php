<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Распознавание формата по содержимому, а не по имени файла.
 * DXF бывает ASCII (группы «0 / SECTION» в начале) и бинарным («AutoCAD Binary DXF»).
 */
final class Service_Prx410_Format
{
    /** Сколько первых байт файла нужно, чтобы определить формат. */
    public const HEAD_BYTES = 4096;

    /** @return string|NULL 'pdf', 'dxf' или NULL, если формат не распознан */
    public static function detect(string $head): ?string
    {
        if (str_starts_with($head, '%PDF-')) return 'pdf';
        if (str_starts_with($head, 'AutoCAD Binary DXF')) return 'dxf';
        if (preg_match('/^[ \t]*0\r?\n[ \t]*SECTION\r?$/m', $head) === 1) return 'dxf';
        return NULL;
    }

    /** MIME для хранения: prx212 не знает DXF, поэтому используется общий тип из его allowlist. */
    public static function mime(string $source): string
    {
        return $source === 'pdf' ? 'application/pdf' : 'application/octet-stream';
    }
}
