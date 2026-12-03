<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Нарезка большого текста на фрагменты для Presidio.
 *
 * spaCy обрабатывает не больше 1 млн символов за раз и требует ~1 ГБ памяти на
 * 100 тыс. символов, поэтому 10 МиБ уходят частями. Граница ищется по переводу
 * строки, затем по пробелу, иначе — по границе символа UTF-8. Каждый фрагмент
 * дополнительно захватывает `overlap` байт следующего: сущность, начавшаяся до
 * границы, видна целиком. Находки, начавшиеся в перекрытии, принадлежат
 * следующему фрагменту (`own_length`) — так нет дублей.
 *
 * Работает на байтах (strlen/substr) и считает символы один раз на фрагмент:
 * mb_substr с большими смещениями на 10 МиБ был бы квадратичным.
 */
class Service_Prx451_Chunker
{
    /**
     * @return list<array{text: string, offset: int, own_length: int}>
     *         offset и own_length — в символах Unicode (как start/end у Presidio)
     */
    public static function split(string $text, int $chunk_bytes, int $overlap_bytes): array
    {
        $length = strlen($text);

        if ($length <= $chunk_bytes)
        {
            return [['text' => $text, 'offset' => 0, 'own_length' => mb_strlen($text, 'UTF-8')]];
        }

        $chunks = [];
        $position = 0;
        $offset = 0;

        while ($position < $length)
        {
            $end = min($length, $position + $chunk_bytes);

            if ($end < $length)
            {
                $end = self::boundary($text, $position, $end, max(1, intdiv($chunk_bytes, 5)));
            }

            $extended = $end < $length ? self::char_boundary($text, min($length, $end + $overlap_bytes)) : $length;
            $own = mb_strlen(substr($text, $position, $end - $position), 'UTF-8');

            $chunks[] = [
                'text' => substr($text, $position, $extended - $position),
                'offset' => $offset,
                'own_length' => $own,
            ];

            $offset += $own;
            $position = $end;
        }

        return $chunks;
    }

    /** Лучшая граница в окне перед $end: перевод строки, пробел, граница символа. */
    protected static function boundary(string $text, int $start, int $end, int $window): int
    {
        $from = max($start + 1, $end - $window);
        $slice = substr($text, $from, $end - $from);

        $newline = strrpos($slice, "\n");
        if ($newline !== FALSE)
        {
            return $from + $newline + 1;
        }

        foreach ([' ', "\t", ',', ';', '>'] as $separator)
        {
            $found = strrpos($slice, $separator);
            if ($found !== FALSE)
            {
                return $from + $found + 1;
            }
        }

        $cut = self::char_boundary($text, $end);

        return $cut > $start ? $cut : $end;
    }

    /** Сдвинуть позицию назад, пока она внутри многобайтового символа UTF-8. */
    protected static function char_boundary(string $text, int $position): int
    {
        $length = strlen($text);

        while ($position > 0 AND $position < $length AND (ord($text[$position]) & 0xC0) === 0x80)
        {
            $position--;
        }

        return $position;
    }
}
