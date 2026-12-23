<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Приведение единиц документа к единице строки формы. Считает только код.
 *
 * Однозначное (тыс. руб., минуты, %) переводится само. Человеко-часы, рабочие дни
 * и смены — по правилам пересчёта досье; что пересчёт был условным, видно по `rule`.
 */
final class Prx407_Units
{
    /** Правила по умолчанию: рабочий день 8 ч, 1 чел.-ч = 1 н.час. Меняются в досье. */
    public const DEFAULTS = ['hours_per_day' => '8', 'norm_hours_per_person_hour' => '1'];

    private const KNOWN = [
        'руб' => 'rub', 'рублей' => 'rub', 'рубля' => 'rub', 'рубль' => 'rub', 'р' => 'rub', '₽' => 'rub', 'rub' => 'rub',
        'тысруб' => 'krub', 'тысрублей' => 'krub', 'тысячрублей' => 'krub', 'тыср' => 'krub', 'тр' => 'krub', 'тыс₽' => 'krub', 'тысячруб' => 'krub',
        'млнруб' => 'mrub', 'млнрублей' => 'mrub', 'миллионоврублей' => 'mrub', 'миллионарублей' => 'mrub', 'млнр' => 'mrub', 'млн₽' => 'mrub',
        'млрдруб' => 'grub', 'млрдрублей' => 'grub',
        'мин' => 'minute', 'минут' => 'minute', 'минуты' => 'minute', 'минута' => 'minute',
        'ч' => 'hour', 'час' => 'hour', 'часа' => 'hour', 'часов' => 'hour', 'h' => 'hour',
        'сут' => 'day24', 'сутки' => 'day24', 'суток' => 'day24',
        'дн' => 'workday', 'день' => 'workday', 'дня' => 'workday', 'дней' => 'workday', 'рабдн' => 'workday', 'рабочихдней' => 'workday', 'рабочихдня' => 'workday', 'рабдней' => 'workday',
        'смена' => 'workday', 'смены' => 'workday', 'смен' => 'workday',
        'машч' => 'mhour', 'машчас' => 'mhour', 'машчаса' => 'mhour', 'машчасов' => 'mhour', 'машиночас' => 'mhour', 'машиночаса' => 'mhour', 'машиночасов' => 'mhour',
        'нч' => 'nhour', 'нчас' => 'nhour', 'нчаса' => 'nhour', 'нчасов' => 'nhour', 'нормоч' => 'nhour', 'нормочас' => 'nhour', 'нормочаса' => 'nhour', 'нормочасов' => 'nhour', 'нормчас' => 'nhour', 'нормчасов' => 'nhour', 'нормч' => 'nhour',
        'челч' => 'phour', 'челчас' => 'phour', 'челчаса' => 'phour', 'челчасов' => 'phour', 'человекочас' => 'phour', 'человекочаса' => 'phour', 'человекочасов' => 'phour',
        'челдн' => 'pday', 'челдень' => 'pday', 'челдня' => 'pday', 'челдней' => 'pday', 'человекодень' => 'pday', 'человекодня' => 'pday', 'человекодней' => 'pday',
        '%' => 'percent', 'процент' => 'percent', 'процента' => 'percent', 'процентов' => 'percent',
        'доля' => 'share', '' => 'none',
    ];

    public static function detect(?string $unit): ?string
    {
        $key = str_replace('ё', 'е', mb_strtolower(trim((string) $unit), 'UTF-8'));
        $key = (string) preg_replace('/[\s\x{00A0}\x{202F}.,\-–—\/*()·]+/u', '', $key);
        return self::KNOWN[$key] ?? NULL;
    }

    /**
     * Единица числа по самому тексту: сразу за числом, в подписи перед ним или дальше до следующего числа.
     *
     * @return array{found:bool, units:string[], adjacent:bool} found — число в тексте есть; units — единицы у него; adjacent — вплотную
     */
    public static function beside(string $text, int $number): array
    {
        $out = ['found' => FALSE, 'units' => [], 'adjacent' => FALSE];
        $numbers = Prx407_Text::number_spans($text);
        $mentions = self::mentions($text);
        foreach ($numbers as $i => [$value, $start, $end])
        {
            if ($value !== $number) continue;
            $out['found'] = TRUE;
            $from = $i > 0 ? $numbers[$i - 1][2] : 0;
            $to = $numbers[$i + 1][1] ?? strlen($text);
            $before = $after = [];
            foreach ($mentions as [$unit, $at, $until])
            {
                if ($at >= $end && $until <= $to)
                {
                    if (preg_match('/\A[\s\x{00A0}\x{202F}\-]*\z/u', substr($text, $end, $at - $end))) return ['found' => TRUE, 'units' => [$unit], 'adjacent' => TRUE];
                    $after[] = $unit;
                }
                // «24 ч, 55» — единица принадлежит прошлому числу; «Стоимость, руб.: 55» — нашему.
                elseif ($at >= $from && $until <= $start && ! preg_match('/\d[\s\x{00A0}\x{202F}\-]*\z/u', substr($text, 0, $at))) $before[] = $unit;
            }
            $out['units'] = array_merge($out['units'], $before !== [] ? [end($before)] : array_slice($after, 0, 1));
        }
        return $out;
    }

    /** Есть ли единица того же вида в подписи («Стоимость, тыс. руб.»), а не при чужом числе. */
    public static function labels(string $text, string $kind): bool
    {
        foreach (self::mentions($text) as [$unit, $at])
            if (self::detect($unit) === $kind && ! preg_match('/\d[\s\x{00A0}\x{202F}\-]*\z/u', substr($text, 0, $at))) return TRUE;
        return FALSE;
    }

    /** Известные единицы текста, самые длинные из возможных: «тыс. руб.», а не «руб.». @return array<int, array{0:string, 1:int, 2:int}> */
    private static function mentions(string $text): array
    {
        preg_match_all('/\p{L}+|[%₽]/u', $text, $m, PREG_OFFSET_CAPTURE);
        $words = $m[0];
        $out = [];
        for ($i = 0; $i < count($words); $i++)
            for ($size = 3; $size > 0; $size--)
            {
                if ( ! isset($words[$i + $size - 1])) continue;
                [$last, $at] = $words[$i + $size - 1];
                $start = $words[$i][1];
                $unit = substr($text, $start, $at + strlen($last) - $start);
                if (self::detect($unit) === NULL) continue;
                $out[] = [$unit, $start, $start + strlen($unit)];
                $i += $size - 1;
                break;
            }
        return $out;
    }

    /**
     * @param int   $value десятитысячные (Prx407_Decimal)
     * @param array $rules hours_per_day, norm_hours_per_person_hour — строки; `source` = default|dossier
     * @return array{value:?int, reason:?string, rule:?string} rule — по какому правилу досье пересчитано
     */
    public static function convert(int $value, ?string $unit, string $target, array $rules = []): array
    {
        $from = self::detect($unit);
        $ok = static fn (int $result, ?string $rule = NULL): array => ['value' => $result, 'reason' => NULL, 'rule' => $rule];
        $no = static fn (string $reason): array => ['value' => NULL, 'reason' => $reason, 'rule' => NULL];
        if ($from === NULL) return $no('unit_unknown');

        $rules += self::DEFAULTS;
        $day = Prx407_Decimal::parse($rules['hours_per_day']);
        $norm = Prx407_Decimal::parse($rules['norm_hours_per_person_hour']);
        if ( ! $day || ! $norm) return $no('unit_needs_factor');

        switch ($target.':'.$from)
        {
            case 'kilo_rub:rub': return $ok(Prx407_Decimal::ratio($value, 1, 1000));
            case 'kilo_rub:krub': return $ok($value);
            case 'kilo_rub:mrub': return $ok(Prx407_Decimal::ratio($value, 1000, 1));
            case 'kilo_rub:grub': return $ok(Prx407_Decimal::ratio($value, 1000000, 1));

            case 'machine_hour:minute': return $ok(Prx407_Decimal::ratio($value, 1, 60));
            case 'machine_hour:hour':
            case 'machine_hour:mhour': return $ok($value);
            case 'machine_hour:day24': return $ok(Prx407_Decimal::ratio($value, 24, 1));
            case 'machine_hour:workday': return $ok(Prx407_Decimal::mul($value, $day), 'hours_per_day');

            case 'norm_hour:nhour': return $ok($value);
            // «Трудоёмкость 120 часов» — часы работы человека, а не станка.
            case 'norm_hour:hour':
            case 'norm_hour:phour': return $ok(Prx407_Decimal::mul($value, $norm), 'norm_hours_per_person_hour');
            case 'norm_hour:pday': return $ok(Prx407_Decimal::mul(Prx407_Decimal::mul($value, $day), $norm), 'hours_per_day');

            case 'ratio:percent': return $ok(Prx407_Decimal::ratio($value, 1, 100));
            case 'ratio:share': return $ok($value);
            case 'ratio:none': return $value <= Prx407_Decimal::SCALE ? $ok($value) : $no('unit_unknown');
        }

        return $no('unit_unknown');
    }
}
