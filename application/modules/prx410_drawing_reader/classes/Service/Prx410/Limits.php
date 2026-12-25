<?php defined('SYSPATH') or die('No direct script access.');

/** Пределы из config/prx410_drawing_reader.php (значения из окружения, с диапазонами). */
final class Service_Prx410_Limits
{
    public static function get(string $key): int
    {
        return (int) Kohana::$config->load('prx410_drawing_reader')->get($key);
    }

    /** Шаблон профиля по умолчанию (JSON из воркера, `profile-template`). */
    public static function default_profile_text(): string
    {
        $path = dirname(__DIR__, 3).'/config/profile.template.json';
        $text = is_file($path) ? file_get_contents($path) : FALSE;
        return $text === FALSE ? '{}' : $text;
    }
}
