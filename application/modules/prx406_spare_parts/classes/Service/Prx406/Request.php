<?php defined('SYSPATH') or die('No direct script access.');

/** Чистая валидация письма; его содержимое никогда не включается в ошибку/лог. */
final class Service_Prx406_Request
{
    public static function normalize($raw): string
    {
        if ( ! is_string($raw)) throw new Prx406_Error('text_required', 400, ['field' => 'text']);
        if ( ! mb_check_encoding($raw, 'UTF-8')) throw new Prx406_Error('invalid_encoding', 400, ['field' => 'text']);
        $text = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $raw));
        if ($text === '') throw new Prx406_Error('text_required', 400, ['field' => 'text']);
        $chars = mb_strlen($text, 'UTF-8');
        if ($chars > Service_Prx406_Limits::get('max_content_chars'))
        {
            throw new Prx406_Error('content_too_large', 413, [
                'field' => 'text', 'max_chars' => Service_Prx406_Limits::get('max_content_chars'),
            ]);
        }
        return $text;
    }

    /** Идемпотентность включает точную версию профиля, применяемую к заданию. */
    public static function fingerprint(string $text, int $profile_version): string
    {
        return hash('sha256', json_encode(
            ['text' => $text, 'profile_version' => $profile_version],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ));
    }
}
