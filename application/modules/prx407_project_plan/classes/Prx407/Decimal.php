<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Неотрицательная десятичная арифметика на целых: значения до 4 знаков.
 * bcmath в песочнице и CI нет, а float даёт 0.1 + 0.2 ≠ 0.3 и расходится с Excel на округлении.
 * Значение — целое число десятитысячных.
 */
final class Prx407_Decimal
{
    public const SCALE = 10000;
    public const MAX = 999999999999999; // 99 999 999 999,9999

    /** Строка или число → десятитысячные; NULL — не число, отрицательное или вне диапазона. */
    public static function parse($value): ?int
    {
        if (is_int($value)) $value = (string) $value;
        elseif (is_float($value)) $value = is_finite($value) ? number_format($value, 6, '.', '') : '';
        if ( ! is_string($value)) return NULL;
        // Пробелы — разделители разрядов: «1 234,5», в том числе неразрывные.
        $value = preg_replace('/(?<=\d)[ \x{00A0}\x{202F}\x{2009}](?=\d{3}(?!\d))/u', '', trim($value));
        if ( ! is_string($value) || ! preg_match('/\A(\d{1,12})(?:[.,](\d{1,12}))?\z/', $value, $m)) return NULL;
        $fraction = $m[2] ?? '';
        $units = (int) $m[1] * self::SCALE + (int) str_pad(substr($fraction, 0, 4), 4, '0');
        if (isset($fraction[4]) && (int) $fraction[4] >= 5) $units++;
        return $units <= self::MAX ? $units : NULL;
    }

    public static function mul(int $a, int $b): int
    {
        // Делим до умножения целую часть: произведение двух MAX не помещается в int64.
        $whole = intdiv($a, self::SCALE);
        $rest = $a % self::SCALE;
        if ($b !== 0 && $whole > intdiv(PHP_INT_MAX, 2 * $b)) throw new Prx407_Error('value_out_of_range', 422);
        return $whole * $b + intdiv($rest * $b + intdiv(self::SCALE, 2), self::SCALE);
    }

    /** a × num / den с округлением половины вверх. */
    public static function ratio(int $a, int $num, int $den): int
    {
        if ($den < 1 || $num < 0 || ($num !== 0 && $a > intdiv(PHP_INT_MAX - $den, $num))) throw new Prx407_Error('value_out_of_range', 422);
        return intdiv($a * $num + intdiv($den, 2), $den);
    }

    /** Строка для БД и XLSX: «1234.5». */
    public static function text(int $value): string
    {
        $fraction = rtrim(str_pad((string) ($value % self::SCALE), 4, '0', STR_PAD_LEFT), '0');
        return intdiv($value, self::SCALE).($fraction === '' ? '' : '.'.$fraction);
    }

    /** Число для JSON. */
    public static function number(int $value): int|float
    {
        return $value % self::SCALE === 0 ? intdiv($value, self::SCALE) : (float) self::text($value);
    }
}
