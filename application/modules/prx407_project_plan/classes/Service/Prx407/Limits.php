<?php defined('SYSPATH') or die('No direct script access.');

/** Лимиты PRX407_*: одно место для UI, API и воркера. */
final class Service_Prx407_Limits
{
    public static function get(string $name): int
    {
        $value = Kohana::$config->load('prx407_project_plan')->get($name);
        if ( ! is_int($value)) throw new LogicException('prx407: нет лимита '.$name);
        return $value;
    }

    /** Сколько PHP примет на самом деле: лимит модуля не выше upload_max_filesize. */
    public static function file_bytes(): int
    {
        return min(self::get('max_file_bytes'), ini_parse_quantity((string) ini_get('upload_max_filesize')) ?: PHP_INT_MAX);
    }

    /** Лимит всего запроса; 64 КБ — на поля формы и границы multipart. */
    public static function request_bytes(): int
    {
        $limit = ini_parse_quantity((string) ini_get('post_max_size'));
        return $limit > 0 ? max(1, $limit - 65536) : PHP_INT_MAX;
    }

    /** Модель, которой пойдёт запрос: входит в ключ кэша. */
    public static function model(): string
    {
        return trim((string) getenv('PRX407_LLM_MODEL')) ?: trim((string) getenv('DEFAULT_LLM_MODEL'));
    }

    public static function embedding_model(): string
    {
        return trim((string) getenv('EMBEDDING_MODEL'));
    }
}
