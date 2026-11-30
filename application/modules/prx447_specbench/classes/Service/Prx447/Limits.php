<?php defined('SYSPATH') or die('No direct script access.');

/** Пределы стенда prx447 (config/prx447_specbench.php). */
final class Service_Prx447_Limits
{
    public static function get(string $name): int
    {
        $value = Kohana::$config->load('prx447_specbench')->get($name);
        if ( ! is_int($value)) throw new LogicException('prx447: нет предела '.$name);

        return $value;
    }

    /** Тело запроса больше PDF + запаса на поля формы — отказ до чтения $_FILES. */
    public static function assert_request_size(int $content_length): void
    {
        if ($content_length > self::get('max_pdf_bytes') + 65536) throw new Prx447_Error('file_too_large', 413);
    }

    public static function pdf_label(): string
    {
        return (int) round(self::get('max_pdf_bytes') / 1024 ** 2).' МБ';
    }
}
