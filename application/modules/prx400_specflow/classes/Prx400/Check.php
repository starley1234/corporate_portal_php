<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Построчные флаги строки: белый список типов и санитайз значения.
 *
 * Флаги приходят от воркера только контекстом документа (gap — пропуск номера
 * позиции); остальные считает сервер (Service_Prx400_Checks). Новый тип флага
 * добавляется здесь, в Checks::SERVER_FLAGS (если считает сервер) и в
 * Messages::WARNINGS — иначе он молча выпадет из результата.
 */
final class Prx400_Check {

    public const TYPES = ['math_row', 'gap', 'unit_fractional', 'unit_mismatch', 'section_inherited'];

    /** Числа в санитайзе — в допустимом диапазоне строки (как Checks::number). */
    private const POS_PATH = '/\A\d{1,4}(?:\.\d{1,4}){0,7}\z/';

    /**
     * Привести флаг к контракту: тип из белого списка, только известные поля.
     * Неизвестный тип → NULL (флаг отбрасывается, чужие данные не проходят).
     */
    public static function clean($flag): ?array
    {
        if ( ! is_array($flag)) return NULL;
        $type = (string) ($flag['type'] ?? '');
        if ( ! in_array($type, self::TYPES, TRUE)) return NULL;
        $out = ['type' => $type];
        if (isset($flag['expected']) AND is_numeric($flag['expected']) AND is_finite((float) $flag['expected']))
        {
            $out['expected'] = (float) $flag['expected'];
        }
        if (isset($flag['after_pos']) AND (is_int($flag['after_pos'])
                OR (is_string($flag['after_pos']) AND preg_match(self::POS_PATH, $flag['after_pos']))))
        {
            $out['after_pos'] = $flag['after_pos'];
        }
        if (isset($flag['unit']) AND is_string($flag['unit'])) $out['unit'] = mb_substr($flag['unit'], 0, 16);
        // section_inherited: с какого листа пришёл раздел (нумерация в файле)
        if (isset($flag['from_page']) AND is_int($flag['from_page']) AND $flag['from_page'] >= 1 AND $flag['from_page'] <= 100000)
        {
            $out['from_page'] = $flag['from_page'];
        }
        if (isset($flag['section']) AND is_string($flag['section'])) $out['section'] = mb_substr($flag['section'], 0, 255);

        return $out;
    }
}
