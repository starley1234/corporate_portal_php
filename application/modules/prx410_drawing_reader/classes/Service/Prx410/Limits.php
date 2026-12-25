<?php defined('SYSPATH') or die('No direct script access.');

/** Пределы из config/prx410_drawing_reader.php (значения из окружения, с диапазонами). */
final class Service_Prx410_Limits
{
    /** Запас на поля multipart сверх файла: проверка по Content-Length до разбора тела. */
    public const MULTIPART_OVERHEAD_BYTES = 1048576;

    public static function get(string $key): int
    {
        return (int) Kohana::$config->load('prx410_drawing_reader')->get($key);
    }

    public static function assert_request_size(int $bytes): void
    {
        if ($bytes > self::get('max_file_bytes') + self::MULTIPART_OVERHEAD_BYTES)
            throw new Prx410_Error('file_too_large', 413);
    }

    /** Шаблон профиля по умолчанию (JSON из воркера, `profile-template`). */
    public static function default_profile_text(): string
    {
        $path = dirname(__DIR__, 3).'/config/profile.template.json';
        $text = is_file($path) ? file_get_contents($path) : FALSE;
        return $text === FALSE ? '{}' : $text;
    }
}
