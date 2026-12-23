<?php defined('SYSPATH') or die('No direct script access.');

/** Реестр фактов: проверка цитаты, дедупликация, конфликты. Чистая логика без БД. */
final class Service_Prx407_Facts
{
    public const META = ['project_name', 'customer', 'aircraft_type', 'platform', 'stage', 'product'];
    public const NUMERIC = ['labour', 'duration', 'cost', 'factor', 'quantity'];
    public const OTHER = ['executor', 'site', 'requirement', 'deadline'];

    /**
     * Факт от модели → запись или NULL. Без цитаты из этого чанка или без числа в цитате факта нет.
     *
     * @param array<int, string> $texts номер абзаца → текст (абзацы чанка)
     */
    public static function check($raw, int $file_no, array $texts): ?array
    {
        if ( ! is_array($raw)) return NULL;
        $type = $raw['type'] ?? NULL;
        $quote = self::text($raw['quote'] ?? NULL, 1000);
        if ( ! in_array($type, array_merge(self::META, self::NUMERIC, self::OTHER), TRUE) || $quote === NULL) return NULL;
        $paragraph = self::locate($quote, (int) ($raw['paragraph'] ?? 0), $texts);
        if ($paragraph === NULL) return NULL;

        $value = self::text($raw['value'] ?? NULL, 500);
        if (in_array($type, self::NUMERIC, TRUE))
        {
            $number = Prx407_Decimal::parse($value);
            if ($number === NULL || ! in_array($number, Prx407_Text::numbers($quote), TRUE)) return NULL;
            $value = Prx407_Decimal::text($number);
        }
        elseif (in_array($type, self::META, TRUE) && $value === NULL) return NULL;
        // Название и заказчик должны стоять в документе, а не в памяти модели.
        if (in_array($type, ['project_name', 'customer', 'aircraft_type', 'product'], TRUE) && ! Prx407_Text::contains($texts[$paragraph], (string) $value)) return NULL;

        $fact = [
            'file_no' => $file_no, 'paragraph' => $paragraph, 'type' => $type, 'subject' => self::text($raw['subject'] ?? NULL, 500) ?? (string) $value,
            'value' => $value, 'unit' => self::text($raw['unit'] ?? NULL, 64), 'product' => self::text($raw['product'] ?? NULL, 300),
            'executor' => self::text($raw['executor'] ?? NULL, 300), 'site' => self::text($raw['site'] ?? NULL, 300), 'quote' => $quote,
        ];
        $fact['hash'] = hash('sha256', implode("\n", [$type, self::subject_key($fact), (string) $value, (string) Prx407_Units::detect($fact['unit'])]));
        return $fact;
    }

    /** Абзац с цитатой: указанный моделью либо единственный другой, где она есть. */
    public static function locate(string $quote, int $claimed, array $texts): ?int
    {
        if (isset($texts[$claimed]) && Prx407_Text::contains($texts[$claimed], $quote)) return $claimed;
        $found = [];
        foreach ($texts as $no => $text) if (Prx407_Text::contains($text, $quote)) $found[] = (int) $no;
        return count($found) === 1 ? $found[0] : NULL;
    }

    /** @return array<int, array<int, array>> группы фактов, где об одном и том же сказано разное */
    public static function conflicts(array $facts): array
    {
        $groups = [];
        foreach ($facts as $fact)
        {
            if ( ! in_array($fact['type'], ['labour', 'duration', 'cost', 'factor'], TRUE)) continue;
            $groups[$fact['type'].'|'.self::subject_key($fact).'|'.Prx407_Units::detect($fact['unit'])][] = $fact;
        }
        return array_values(array_filter($groups, static fn (array $group): bool => count(array_unique(array_column($group, 'value'))) > 1));
    }

    /** @return array<string, array> «d1:34|120» → цитаты с другим числом о том же */
    public static function rivals(array $facts): array
    {
        $out = [];
        foreach (self::conflicts($facts) as $group)
            foreach ($group as $fact)
                foreach ($group as $other)
                    if ($other['value'] !== $fact['value']) $out['d'.$fact['file_no'].':'.$fact['paragraph'].'|'.$fact['value']][] = Service_Prx407_Dossier::evidence($other);
        return $out;
    }

    /** @return array<string, string> «d1:34» → исполнитель, если абзац называет одного */
    public static function executors(array $facts, array $texts): array
    {
        $out = [];
        foreach ($facts as $f)
        {
            $ref = 'd'.$f['file_no'].':'.$f['paragraph'];
            if (($f['executor'] ?? NULL) !== NULL && Prx407_Text::contains((string) ($texts['d'.$f['file_no']][(int) $f['paragraph']]['text'] ?? ''), $f['executor'])) $out[$ref][$f['executor']] = TRUE;
        }
        return array_map(static fn (array $names): string => (string) array_key_first($names), array_filter($out, static fn (array $names): bool => count($names) === 1));
    }

    private static function subject_key(array $fact): string
    {
        return Prx407_Text::normalize($fact['subject']).'|'.Prx407_Text::normalize((string) $fact['product']);
    }

    public static function text($value, int $max): ?string
    {
        if (is_int($value) || is_float($value)) $value = (string) $value;
        if ( ! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) return NULL;
        $value = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));
        if ($value === '' || in_array(mb_strtolower($value, 'UTF-8'), ['null', 'none', '-', '—', 'нет данных', 'не указано'], TRUE)) return NULL;
        return mb_substr($value, 0, $max, 'UTF-8');
    }
}
