<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Вход классификации: проверка и нормализация тела запроса.
 *
 *   {"ticket_data": {"ticket_id": 42, "content": "..."},
 *    "category_slices": [{"id": 1, "name": "...", "categories": ["...", ...]}, ...]}
 *
 * `category_slices` можно не передавать — тогда берутся срезы по умолчанию.
 * Чистые функции без БД и Kohana: их проверяет контракт tests/Contracts.
 * Ошибка — Prx452_Error с кодом и полем (`details.field`), без значений
 * из запроса: текст заявки не возвращается ни в ответе, ни в логе.
 */
final class Service_Prx452_Request
{
    /**
     * @param array $limits max_content_chars, max_slices, max_categories, max_label_chars
     * @param callable|null $defaults () => array срезы по умолчанию
     * @return array{ticket_id: int, content: string, category_slices: list<array>}
     */
    public static function normalize($body, array $limits, ?callable $defaults = NULL): array
    {
        if ( ! is_array($body) || ($body !== [] && array_is_list($body))) throw new Prx452_Error('invalid_json', 400);
        $ticket = $body['ticket_data'] ?? NULL;
        if ( ! is_array($ticket) || ($ticket !== [] && array_is_list($ticket)))
            throw new Prx452_Error('ticket_data_required', 400, ['field' => 'ticket_data']);

        $ticket_id = self::ticket_id($ticket['ticket_id'] ?? NULL);

        $content = $ticket['content'] ?? NULL;
        if ( ! is_string($content)) throw new Prx452_Error('content_required', 400, ['field' => 'ticket_data.content']);
        // Кодировку — до регулярок с /u: на битом UTF-8 preg_replace вернёт NULL.
        if ( ! mb_check_encoding($content, 'UTF-8')) throw new Prx452_Error('invalid_encoding', 400, ['field' => 'ticket_data.content']);
        // NUL и прочие управляющие символы, кроме перевода строки и табуляции, модели не нужны.
        $content = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $content));
        if ($content === '') throw new Prx452_Error('content_required', 400, ['field' => 'ticket_data.content']);
        $chars = mb_strlen($content, 'UTF-8');
        if ($chars > (int) $limits['max_content_chars'])
            throw new Prx452_Error('content_too_large', 413, ['field' => 'ticket_data.content', 'max_chars' => (int) $limits['max_content_chars']]);

        $raw_slices = array_key_exists('category_slices', $body) ? $body['category_slices'] : NULL;
        $slices = $raw_slices === NULL
            ? ($defaults !== NULL ? $defaults() : throw new Prx452_Error('category_slices_required', 400, ['field' => 'category_slices']))
            : self::slices($raw_slices, $limits);

        return ['ticket_id' => $ticket_id, 'content' => $content, 'category_slices' => $slices];
    }

    /** ID заявки: целое >= 0 (или строка из цифр — так его отдают многие хелпдески). */
    public static function ticket_id($raw): int
    {
        if (is_int($raw) && $raw >= 0) return $raw;
        if (is_string($raw) && preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/', $raw)) return (int) $raw;
        throw new Prx452_Error('invalid_ticket_id', 400, ['field' => 'ticket_data.ticket_id']);
    }

    /** @return list<array{id: int, name: string, categories: list<string>}> */
    public static function slices($raw, array $limits): array
    {
        if ( ! is_array($raw) || ! array_is_list($raw) || $raw === [])
            throw new Prx452_Error('invalid_category_slices', 400, ['field' => 'category_slices', 'reason' => 'non_empty_array_required']);
        if (count($raw) > (int) $limits['max_slices'])
            throw new Prx452_Error('too_many_slices', 400, ['field' => 'category_slices', 'max' => (int) $limits['max_slices']]);

        $max_label = (int) $limits['max_label_chars'];
        $seen = [];
        $slices = [];
        foreach ($raw as $i => $slice)
        {
            $at = 'category_slices['.$i.']';
            if ( ! is_array($slice) || ($slice !== [] && array_is_list($slice)))
                throw self::bad($at, 'object_required');
            $id = $slice['id'] ?? NULL;
            if ( ! is_int($id) || $id < 0) throw self::bad($at.'.id', 'non_negative_integer_required');
            if (isset($seen[$id])) throw self::bad($at.'.id', 'duplicate_id');
            $seen[$id] = TRUE;

            $name = self::label($slice['name'] ?? NULL, $max_label);
            if ($name === NULL) throw self::bad($at.'.name', 'non_empty_string_required');

            $categories = $slice['categories'] ?? NULL;
            if ( ! is_array($categories) || ! array_is_list($categories) || $categories === [])
                throw self::bad($at.'.categories', 'non_empty_array_required');
            if (count($categories) > (int) $limits['max_categories'])
                throw new Prx452_Error('too_many_categories', 400, ['field' => $at.'.categories', 'max' => (int) $limits['max_categories']]);
            $options = [];
            foreach ($categories as $j => $category)
            {
                $label = self::label($category, $max_label);
                if ($label === NULL) throw self::bad($at.'.categories['.$j.']', 'non_empty_string_required');
                if (in_array($label, $options, TRUE)) throw self::bad($at.'.categories['.$j.']', 'duplicate_category');
                $options[] = $label;
            }
            $slices[] = ['id' => $id, 'name' => $name, 'categories' => $options];
        }
        return $slices;
    }

    /**
     * Каноническое JSON-представление для идемпотентности: тот же ключ и то же
     * содержание (после нормализации) — то же задание.
     */
    public static function fingerprint(array $input): string
    {
        return hash('sha256', json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function label($raw, int $max): ?string
    {
        if ( ! is_string($raw) || ! mb_check_encoding($raw, 'UTF-8')) return NULL;
        $value = trim((string) preg_replace('/\s+/u', ' ', $raw));
        if ($value === '' || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $max) return NULL;
        return $value;
    }

    private static function bad(string $field, string $reason): Prx452_Error
    {
        return new Prx452_Error('invalid_category_slices', 400, ['field' => $field, 'reason' => $reason]);
    }
}
