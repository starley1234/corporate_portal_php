<?php defined('SYSPATH') or die('No direct script access.');

/** Загруженные файлы: разбор $_FILES, лимиты и формат по содержимому. */
final class Service_Prx407_Upload
{
    private const EXTENSIONS = ['pdf', 'docx', 'xlsx', 'txt'];

    /**
     * @param mixed $files элемент $_FILES: один файл или files[]
     * @param array $key   лимиты ключа API (Prx150_Principal::fileLimits()); строже общих
     * @return array<int, array{name:string, format:string, sha256:string, path:string}>
     */
    public static function accept($files, array $key = []): array
    {
        // Запрос больше post_max_size PHP отдаёт пустым: без проверки это выглядело бы как «файлов нет».
        if ($files === NULL && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > Service_Prx407_Limits::request_bytes())
            throw new Prx407_Error('request_too_large', 413, ['max_bytes' => Service_Prx407_Limits::request_bytes()]);
        $out = [];
        foreach (self::flatten($files) as $file)
        {
            if (($file['error'] ?? NULL) === UPLOAD_ERR_NO_FILE) continue;
            if (in_array($file['error'] ?? NULL, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], TRUE)) throw self::error('file_too_large', 413, $file);
            if (($file['error'] ?? NULL) !== UPLOAD_ERR_OK || ! is_uploaded_file((string) $file['tmp_name'])) throw self::error('invalid_file', 400, $file);
            $out[] = self::inspect((string) $file['tmp_name'], (string) $file['name']);
        }
        $out = self::unique($out);
        if (count($out) > ($key['max_files_per_request'] ?? PHP_INT_MAX)) throw new Prx407_Error('too_many_files', 413, ['max' => $key['max_files_per_request']]);
        foreach ($out as $file)
        {
            if (filesize($file['path']) > ($key['max_file_bytes'] ?? PHP_INT_MAX)) throw new Prx407_Error('file_too_large', 413, ['file' => $file['name'], 'max_bytes' => $key['max_file_bytes']]);
            if ( ! empty($key['allowed_formats']) && ! in_array($file['format'], $key['allowed_formats'], TRUE)) throw new Prx407_Error('unsupported_file', 415, ['file' => $file['name'], 'formats' => $key['allowed_formats']]);
        }
        return $out;
    }

    /** Один и тот же документ, приложенный дважды, не удваивает факты. */
    public static function unique(array $files): array
    {
        $files = array_values(array_column($files, NULL, 'sha256'));
        if ($files === []) throw new Prx407_Error('files_required', 400);
        if (count($files) > Service_Prx407_Limits::get('max_files')) throw new Prx407_Error('too_many_files', 413, ['max' => Service_Prx407_Limits::get('max_files')]);
        return $files;
    }

    public static function inspect(string $path, string $name): array
    {
        $name = Prx407_Text::filename($name);
        $size = @filesize($path);
        $max = Service_Prx407_Limits::get('max_file_bytes');
        if ( ! $size) throw new Prx407_Error('invalid_file', 400, ['file' => $name]);
        if ($size > $max) throw new Prx407_Error('file_too_large', 413, ['file' => $name, 'max_bytes' => $max]);

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $head = (string) file_get_contents($path, FALSE, NULL, 0, 8192);
        $matches = [
            'pdf' => str_contains(substr($head, 0, 1024), '%PDF-'),
            'docx' => str_starts_with($head, "PK\x03\x04"),
            'xlsx' => str_starts_with($head, "PK\x03\x04"),
            'txt' => ! str_contains($head, "\0"),
        ];
        if ( ! in_array($extension, self::EXTENSIONS, TRUE) || ! $matches[$extension])
            throw new Prx407_Error('unsupported_file', 415, ['file' => $name, 'formats' => self::EXTENSIONS]);
        $sha = hash_file('sha256', $path);
        if ($sha === FALSE) throw new Prx407_Error('storage_unavailable', 503);
        return ['name' => $name, 'format' => $extension, 'sha256' => $sha, 'path' => $path];
    }

    private static function flatten($files): array
    {
        if ( ! is_array($files) || ! isset($files['tmp_name'])) return [];
        if ( ! is_array($files['tmp_name'])) return [$files];
        $out = [];
        foreach ($files['tmp_name'] as $i => $tmp)
        {
            if ( ! is_string($tmp)) throw new Prx407_Error('invalid_file', 400);
            $out[] = ['tmp_name' => $tmp, 'name' => $files['name'][$i] ?? '', 'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE];
        }
        return $out;
    }

    private static function error(string $code, int $status, array $file): Prx407_Error
    {
        return new Prx407_Error($code, $status, ['file' => Prx407_Text::filename((string) ($file['name'] ?? ''))]);
    }
}
