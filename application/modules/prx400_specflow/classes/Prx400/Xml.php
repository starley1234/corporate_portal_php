<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Минимальный XML-райтер для внешнего API prx400 (без ext-домов и SimpleXML:
 * тот же принцип, что у Prx_Spreadsheet — только то, что нужно контракту).
 *
 * Работает с обёрткой {@see Prx400_Xml_Node}: элемент = имя, атрибуты,
 * дети и текст. Так схему документа (Header/BillOfMaterials/…) можно описать
 * декларативно и отдать одним из двух рендереров — XML и JSON-зеркало.
 *
 * Безопасность: имена элементов/атрибутов — только из белого списка [A-Za-z_][\w.-]*,
 * значения экранируются и чистятся от управляющих символов, недопустимых в
 * XML 1.0 (текст из OCR приходит любым). Никаких DTD/сущностей: значение
 * «&xxe;» остаётся текстом.
 */
final class Prx400_Xml {

    private const NAME = '/\A[A-Za-z_][A-Za-z0-9_.-]*\z/';

    /** Собрать узел: имя, атрибуты (порядок сохраняется), дети, текст. */
    public static function node(string $name, array $attributes = [], array $children = [], ?string $text = NULL): array
    {
        self::assert_name($name);
        $attrs = [];
        foreach ($attributes as $key => $value)
        {
            if ($value === NULL) continue;
            self::assert_name((string) $key);
            $attrs[(string) $key] = $value;
        }
        $kids = [];
        foreach ($children as $child)
        {
            if ( ! is_array($child) OR ! isset($child['name'])) throw new InvalidArgumentException('prx400 xml: child без имени');
            $kids[] = $child;
        }

        return ['name' => $name, 'attributes' => $attrs, 'children' => $kids, 'text' => $text];
    }

    /** Документ: пролог + корень + перевод строки. $declaration=FALSE — фрагмент. */
    public static function render(array $root, bool $declaration = TRUE): string
    {
        return ($declaration ? '<?xml version="1.0" encoding="UTF-8"?>'."\n" : '').self::open($root)."\n";
    }

    /** Только экранирование текста (для CSV/логов и тестов). */
    public static function escape(string $value): string
    {
        $value = self::clean($value);

        return strtr($value, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&apos;']);
    }

    /** Управляющие символы, недопустимые в XML 1.0, и переводы строк → пробел. */
    private static function clean(string $value): string
    {
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
        if ($value === NULL) return ''; // битый UTF-8: отдаём пустое значение, а не ломаем весь ответ

        return str_replace(["\r\n", "\r", "\n", "\t"], ' ', $value);
    }

    private static function open(array $node): string
    {
        $xml = '<'.$node['name'];
        foreach ($node['attributes'] as $key => $value)
        {
            $xml .= ' '.$key.'="'.self::escape(self::scalar($value)).'"';
        }
        if ($node['children'] === [] AND ($node['text'] === NULL OR $node['text'] === ''))
        {
            return $xml.'/>';
        }
        $xml .= '>';
        $xml .= self::escape(self::scalar($node['text']));
        foreach ($node['children'] as $child)
        {
            $xml .= self::open($child);
        }

        return $xml.'</'.$node['name'].'>';
    }

    /** Скаляр в строку: bool → true/false, число — без лишних нулей, NULL → ''. */
    public static function scalar($value): string
    {
        if ($value === NULL) return '';
        if (is_bool($value)) return $value ? 'true' : 'false';
        if (is_float($value)) return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.') ?: '0';
        if (is_int($value)) return (string) $value;

        return (string) $value;
    }

    private static function assert_name(string $name): void
    {
        if ( ! preg_match(self::NAME, $name))
        {
            throw new InvalidArgumentException('prx400 xml: недопустимое имя элемента «'.$name.'»');
        }
    }
}
