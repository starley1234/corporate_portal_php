<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Входные данные prx451: байты → UTF-8 текст, кодировка и тип содержимого.
 *
 * Текст не меняется: ни нормализации переводов строк, ни декодирования HTML.
 * Единственное преобразование — ISO-8859-1 → UTF-8 (один байт = один символ,
 * поэтому смещения совпадают с позициями в исходном файле) и снятие UTF-8 BOM.
 */
class Service_Prx451_Input
{
    public const INPUT_TYPES = ['text', 'code', 'json', 'xml', 'html', 'markdown'];
    public const ENCODINGS = ['auto', 'utf-8', 'ascii', 'iso-8859-1'];

    /**
     * @return array{text: string, encoding: string}
     */
    public static function decode(string $bytes, string $encoding = 'auto'): array
    {
        $encoding = self::encoding_option($encoding);

        if (strncmp($bytes, "\xFF\xFE", 2) === 0 OR strncmp($bytes, "\xFE\xFF", 2) === 0)
        {
            // UTF-16/32 по BOM: в контракте только UTF-8, ASCII и ISO-8859-1.
            throw new Prx451_Error('unsupported_encoding', 415, ['supported' => ['utf-8', 'ascii', 'iso-8859-1']]);
        }

        $bom = strncmp($bytes, "\xEF\xBB\xBF", 3) === 0;

        if ($bom)
        {
            if ( ! in_array($encoding, ['auto', 'utf-8'], TRUE))
            {
                throw new Prx451_Error('invalid_encoding', 422, ['encoding' => $encoding]);
            }
            $bytes = substr($bytes, 3);
            $encoding = 'utf-8';
        }

        $ascii = ! preg_match('/[\x80-\xFF]/', $bytes);

        switch ($encoding)
        {
            case 'ascii':
                if ( ! $ascii) throw new Prx451_Error('invalid_encoding', 422, ['encoding' => 'ascii']);
                return ['text' => $bytes, 'encoding' => 'ascii'];

            case 'utf-8':
                if ( ! mb_check_encoding($bytes, 'UTF-8')) throw new Prx451_Error('invalid_encoding', 422, ['encoding' => 'utf-8']);
                return ['text' => $bytes, 'encoding' => ($ascii AND ! $bom) ? 'ascii' : 'utf-8'];

            case 'iso-8859-1':
                return ['text' => $ascii ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1'), 'encoding' => 'iso-8859-1'];
        }

        if ($ascii)
        {
            return ['text' => $bytes, 'encoding' => 'ascii'];
        }

        if (mb_check_encoding($bytes, 'UTF-8'))
        {
            return ['text' => $bytes, 'encoding' => 'utf-8'];
        }

        // Не UTF-8: по контракту остаётся ISO-8859-1, где валиден любой байт.
        return ['text' => mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1'), 'encoding' => 'iso-8859-1'];
    }

    public static function encoding_option($value): string
    {
        if ($value === NULL OR $value === '')
        {
            return 'auto';
        }
        if ( ! is_string($value))
        {
            throw new Prx451_Error('invalid_option', 422, ['field' => 'encoding']);
        }

        $value = strtolower(trim($value));
        $aliases = ['utf8' => 'utf-8', 'us-ascii' => 'ascii', 'latin1' => 'iso-8859-1', 'latin-1' => 'iso-8859-1', 'iso8859-1' => 'iso-8859-1'];
        $value = $aliases[$value] ?? $value;

        if ( ! in_array($value, self::ENCODINGS, TRUE))
        {
            throw new Prx451_Error('invalid_option', 422, ['field' => 'encoding', 'allowed' => self::ENCODINGS]);
        }

        return $value;
    }

    /** Двоичный файл (NUL в начале) — не текст: 415, а не мусорные находки. */
    public static function assert_text(string $bytes): void
    {
        if (strpos(substr($bytes, 0, 8192), "\0") !== FALSE)
        {
            throw new Prx451_Error('unsupported_file', 415, ['expected' => 'text']);
        }
    }

    /**
     * Тип содержимого: явный параметр → расширение файла → содержимое.
     * Загруженный файл получает суффикс `_file` (`code_file`, `json_file`).
     */
    public static function input_type(string $text, $requested = NULL, ?string $filename = NULL, bool $is_file = FALSE, array $extensions = []): string
    {
        $type = self::input_type_option($requested);

        if ($type === 'auto' AND $filename !== NULL)
        {
            $type = self::type_by_extension($filename, $extensions) ?? 'auto';
        }

        if ($type === 'auto')
        {
            $type = self::sniff($text);
        }

        return $type.($is_file ? '_file' : '');
    }

    public static function input_type_option($value): string
    {
        if ($value === NULL OR $value === '' OR $value === 'auto')
        {
            return 'auto';
        }
        if ( ! is_string($value))
        {
            throw new Prx451_Error('invalid_option', 422, ['field' => 'input_type']);
        }

        $value = strtolower(trim($value));
        $value = ['md' => 'markdown', 'plain' => 'text'][$value] ?? $value;

        if ( ! in_array($value, self::INPUT_TYPES, TRUE))
        {
            throw new Prx451_Error('invalid_option', 422, ['field' => 'input_type', 'allowed' => array_merge(['auto'], self::INPUT_TYPES)]);
        }

        return $value;
    }

    public static function type_by_extension(string $filename, array $extensions): ?string
    {
        $base = strtolower(basename(str_replace('\\', '/', $filename)));
        $ext = pathinfo($base, PATHINFO_EXTENSION);

        // Файлы без расширения с говорящим именем: Dockerfile, .env, .npmrc.
        if ($ext === '' OR $base[0] === '.')
        {
            $ext = ltrim($ext !== '' ? $ext : $base, '.');
        }

        foreach ($extensions as $type => $list)
        {
            if (in_array($ext, (array) $list, TRUE))
            {
                return (string) $type;
            }
        }

        return NULL;
    }

    /** Эвристика по первым 64 КиБ: JSON → XML/HTML → Markdown → код → текст. */
    public static function sniff(string $text): string
    {
        $head = ltrim(substr($text, 0, 65536));

        if ($head === '')
        {
            return 'text';
        }

        if (($head[0] === '{' OR $head[0] === '[') AND json_validate($text))
        {
            return 'json';
        }

        if (preg_match('/\A<!doctype\s+html|\A<html[\s>]/i', $head)
            OR ($head[0] === '<' AND preg_match('/<(?:head|body|div|span|script|style|table|form|a|p|br)[\s>\/]/i', substr($head, 0, 4096))))
        {
            return 'html';
        }

        if (strncmp($head, '<?xml', 5) === 0 OR (preg_match('/\A<[A-Za-z_][\w:.-]*[^>]*>/', $head) AND substr(rtrim($text), -1) === '>'))
        {
            return 'xml';
        }

        $lines = preg_split('/\R/', $head, 400) ?: [];
        $lines = array_values(array_filter($lines, static fn ($line) => trim($line) !== ''));
        $total = max(1, count($lines));

        if (strpos($head, '<?php') !== FALSE)
        {
            return 'code';
        }

        $md = 0;
        $code = 0;
        foreach ($lines as $line)
        {
            if (preg_match('/^(?:#{1,6}\s+\S|```|~~~|>\s|\s{0,3}[-*+]\s+\S|\s{0,3}\d+\.\s+\S|\|.+\|\s*$)/', $line) OR preg_match('/\[[^\]]+\]\([^)]+\)/', $line))
            {
                $md++;
            }

            if (preg_match('/^\s*(?:def|class|function|import|from\s+\S+\s+import|package|public|private|protected|const|let|var|return|if\s*\(|for\s*\(|while\s*\(|#include|using|namespace|export|module|fn|func|echo|SELECT|INSERT|UPDATE|CREATE)\b/i', $line)
                OR preg_match('/[;{}]\s*$/', $line)
                OR (preg_match('/^\s*[A-Za-z_][A-Za-z0-9_.-]*\s*[:=]\s*\S/', $line) AND ! preg_match('/[.!?]\s*$/', $line))
                OR preg_match('/(?:=>|->|::|===|!==|&&|\|\|)/', $line))
            {
                $code++;
            }
        }

        if ($md >= 2 AND $md >= $code / 2)
        {
            return 'markdown';
        }

        if ($code / $total >= 0.3)
        {
            return 'code';
        }

        return 'text';
    }

    /**
     * Загруженный файл: ошибка загрузки, размер, двоичность. Имя в лог не пишем.
     *
     * @return array{bytes: string, name: string}
     */
    public static function read_upload($upload, int $max_bytes): array
    {
        if ( ! is_array($upload))
        {
            throw new Prx451_Error('text_required', 400);
        }

        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);

        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], TRUE))
        {
            throw new Prx451_Error('text_too_large', 413, ['limit_bytes' => $max_bytes]);
        }

        if ($error !== UPLOAD_ERR_OK)
        {
            throw new Prx451_Error($error === UPLOAD_ERR_NO_FILE ? 'text_required' : 'upload_unavailable', 400);
        }

        $tmp = (string) ($upload['tmp_name'] ?? '');

        if ($tmp === '' OR ! is_uploaded_file($tmp))
        {
            throw new Prx451_Error('text_required', 400);
        }

        $size = (int) filesize($tmp);

        if ($size <= 0)
        {
            throw new Prx451_Error('text_required', 400);
        }

        if ($size > $max_bytes)
        {
            throw new Prx451_Error('text_too_large', 413, ['limit_bytes' => $max_bytes]);
        }

        $bytes = (string) file_get_contents($tmp);
        self::assert_text($bytes);

        return ['bytes' => $bytes, 'name' => mb_substr((string) ($upload['name'] ?? ''), 0, 255)];
    }
}
