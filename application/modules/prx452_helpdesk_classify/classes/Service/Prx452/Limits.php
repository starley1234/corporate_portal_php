<?php defined('SYSPATH') or die('No direct script access.');

final class Service_Prx452_Limits
{
    private const CONFIG = 'prx452_helpdesk_classify';

    public static function get(string $name): int
    {
        return (int) Kohana::$config->load(self::CONFIG)->get($name);
    }

    /** @return array<string, int> */
    public static function all(): array
    {
        return Kohana::$config->load(self::CONFIG)->as_array();
    }

    /**
     * Предел тела запроса в байтах: текст до 4 байт на символ UTF-8 плюс
     * экранирование JSON и срезы. Решение о лимите текста — по символам.
     */
    public static function max_body_bytes(): int
    {
        return self::get('max_content_chars') * 6
            + self::get('max_slices') * self::get('max_categories') * (self::get('max_label_chars') * 6 + 16)
            + 65536;
    }

    public static function assert_request_size(int $bytes): void
    {
        if ($bytes > self::max_body_bytes()) throw new Prx452_Error('request_too_large', 413);
    }

    /** Срезы по умолчанию (config/prx452_slices.php), уже проверенные как вход клиента. */
    public static function default_slices(): array
    {
        return Service_Prx452_Request::slices(Kohana::$config->load('prx452_slices')->as_array(), self::all());
    }
}
