<?php defined('SYSPATH') or die('No direct script access.');

/** Текст документа: нормализация, чанки, поиск цитаты и чисел в источнике. */
final class Prx407_Text
{
    /** Размер чанка в токенах; оценка для русского текста — 3 символа на токен. */
    public const CHUNK_MIN = 500;
    public const CHUNK_MAX = 1000;
    private const CHARS_PER_TOKEN = 3;

    public static function tokens(string $text): int
    {
        return intdiv(mb_strlen($text, 'UTF-8') + self::CHARS_PER_TOKEN - 1, self::CHARS_PER_TOKEN);
    }

    /** Для сравнения с источником: регистр, пробелы, тире, кавычки и мягкие переносы не важны. */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = str_replace(["\u{00AD}", "\u{200B}", "\u{FEFF}"], '', $text);
        $text = strtr($text, ['ё' => 'е', '–' => '-', '—' => '-', '−' => '-', '‑' => '-', '«' => '"', '»' => '"', '“' => '"', '”' => '"', '„' => '"', '…' => '...']);
        return trim((string) preg_replace('/[\s\x{00A0}\x{202F}\x{2009}]+/u', ' ', $text));
    }

    /**
     * Соседние абзацы → чанки 500–1000 токенов. Абзац не режется: его длину ограничивает ингест.
     *
     * @param array<int, array{no:int, text:string}> $paragraphs
     * @return array<int, array{no:int, first:int, last:int, tokens:int}>
     */
    public static function chunks(array $paragraphs): array
    {
        $out = [];
        $open = NULL;
        foreach ($paragraphs as $p)
        {
            $size = self::tokens($p['text']) + 3; // якорь [n]
            if ($open !== NULL && ($open['tokens'] >= self::CHUNK_MIN && $open['tokens'] + $size > (self::CHUNK_MIN + self::CHUNK_MAX) / 2
                || $open['tokens'] + $size > self::CHUNK_MAX))
            {
                $out[] = $open;
                $open = NULL;
            }
            $open ??= ['no' => count($out) + 1, 'first' => $p['no'], 'last' => $p['no'], 'tokens' => 0];
            $open['last'] = $p['no'];
            $open['tokens'] += $size;
        }
        if ($open !== NULL) $out[] = $open;
        return $out;
    }

    public static function contains(string $text, string $quote): bool
    {
        $quote = self::normalize($quote);
        return mb_strlen($quote, 'UTF-8') >= 2 && str_contains(self::normalize($text), $quote);
    }

    /** @return int[] все числа текста в десятитысячных */
    public static function numbers(string $text): array
    {
        return array_values(array_unique(array_column(self::number_spans($text), 0)));
    }

    /** @return array<int, array{0:int, 1:int, 2:int}> число в десятитысячных, начало и конец в байтах */
    public static function number_spans(string $text): array
    {
        preg_match_all('/(?<![\d.,])\d{1,12}(?:[ \x{00A0}\x{202F}\x{2009}]\d{3}(?!\d))*(?:[.,]\d{1,12})?(?![\d]|[.,]\d)/u', $text, $m, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m[0] as [$raw, $at])
            if (($n = Prx407_Decimal::parse((string) preg_replace('/[ \x{00A0}\x{202F}\x{2009}]/u', '', $raw))) !== NULL) $out[] = [$n, $at, $at + strlen($raw)];
        return $out;
    }

    /** Слова для поиска: основа слова — первые 6 букв, стоп-слова и короткое отброшены, сокращения и числа целиком. */
    public static function words(string $text): array
    {
        static $stop = ['для', 'при', 'или', 'что', 'как', 'его', 'это', 'под', 'над', 'без', 'про', 'том', 'числе', 'части', 'также', 'работ', 'работы', 'проведен', 'проведение', 'подготовка', 'разработка', 'участие'];
        preg_match_all('/[\p{L}\d]+/u', self::normalize($text), $m);
        $out = [];
        foreach ($m[0] as $word)
        {
            $len = mb_strlen($word, 'UTF-8');
            if ($len < 2 || in_array($word, $stop, TRUE)) continue;
            $out[] = ctype_digit($word) || $len <= 5 ? $word : mb_substr($word, 0, 6, 'UTF-8');
        }
        return array_values(array_unique($out));
    }

    /** Имя файла для показа: без путей и управляющих символов. */
    public static function filename(string $name): string
    {
        $name = mb_check_encoding($name, 'UTF-8') ? $name : 'document';
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $name));
        return mb_substr($name !== '' ? $name : 'document', 0, 255, 'UTF-8');
    }
}
