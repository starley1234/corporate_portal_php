<?php defined('SYSPATH') or die('No direct script access.');

final class Service_Prx406_Limits
{
    private const CONFIG = 'prx406_spare_parts';

    public static function get(string $key): int
    {
        return (int) Kohana::$config->load(self::CONFIG)->get($key);
    }

    public static function all(): array
    {
        return Kohana::$config->load(self::CONFIG)->as_array();
    }

    public static function assert_request_size(int $bytes): void
    {
        if ($bytes < 0 || $bytes > self::get('max_request_bytes'))
        {
            throw new Prx406_Error('request_too_large', 413, ['max_bytes' => self::get('max_request_bytes')]);
        }
    }
}
