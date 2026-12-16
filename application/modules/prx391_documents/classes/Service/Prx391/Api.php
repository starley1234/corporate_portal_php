<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Внешний read-only контракт реестра. Для обычного ключа результат ограничен
 * organization_id ключа и грифами public/internal. Глобальный и чувствительный
 * доступ требуют отдельных scopes prx150; пользовательские actor-права сюда
 * не переносятся.
 */
final class Service_Prx391_Api
{
    const SCOPE = Policy_Prx391_Document::API_READ;

    public static function list(Prx_Principal $principal, array $raw_filters = []): array
    {
        $access = self::access($principal);
        $filters = self::filters($raw_filters);
        $total = Model_Prx391_Api::count_for_api(
            $access['organization_id'], $access['global'], $access['sensitive'], $filters
        );
        $rows = Model_Prx391_Api::list_for_api(
            $access['organization_id'], $access['global'], $access['sensitive'], $filters
        );

        return [
            'items' => array_map([self::class, 'normalize_row'], $rows),
            'page' => $filters['page'],
            'per_page' => $filters['per_page'],
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $filters['per_page'])),
        ];
    }

    public static function document(Prx_Principal $principal, int $id): array
    {
        if ($id < 1) throw new Prx391_Error('not_found', 404);
        $access = self::access($principal);
        $row = Model_Prx391_Api::document_for_api(
            $id, $access['organization_id'], $access['global'], $access['sensitive']
        );
        if ( ! $row) throw new Prx391_Error('not_found', 404);
        return self::normalize_row($row);
    }

    /** Exposed as a pure policy boundary for contract tests. */
    public static function access(Prx_Principal $principal): array
    {
        return Policy_Prx391_Document::machineAccess($principal);
    }

    private static function filters(array $raw): array
    {
        if (array_diff(array_keys($raw), ['q', 'status', 'type', 'page', 'per_page']) !== [])
            throw new Prx391_Error('invalid_filter', 400);

        $status = self::query_string($raw['status'] ?? '', 'status', 24);
        if ($status !== '' && ($status === 'archived'
            || ! array_key_exists($status, Service_Prx391_Documents::statuses())))
        {
            throw new Prx391_Error('invalid_filter', 400, ['field' => 'status']);
        }

        $type = self::query_string($raw['type'] ?? '', 'type', 40);
        if ($type !== '' && ! preg_match('/\A[a-z0-9_-]{1,40}\z/', $type))
        {
            throw new Prx391_Error('invalid_filter', 400, ['field' => 'type']);
        }

        $query = self::query_string($raw['q'] ?? '', 'q', 100);
        $page = self::positive_int($raw['page'] ?? 1, 'page', 100000);
        $per_page = self::positive_int($raw['per_page'] ?? 40, 'per_page', 100);
        return ['status' => $status, 'type' => $type, 'q' => $query, 'page' => $page, 'per_page' => $per_page];
    }

    private static function query_string($raw, string $field, int $max_chars): string
    {
        if ($raw === NULL) return '';
        if ( ! is_string($raw)) throw new Prx391_Error('invalid_filter', 400, ['field' => $field]);
        if ( ! mb_check_encoding($raw, 'UTF-8')) throw new Prx391_Error('invalid_filter', 400, ['field' => $field]);
        $value = trim($raw);
        if (mb_strlen($value, 'UTF-8') > $max_chars)
        {
            throw new Prx391_Error('invalid_filter', 400, ['field' => $field, 'max_chars' => $max_chars]);
        }
        return $value;
    }

    private static function positive_int($raw, string $field, int $max): int
    {
        if (is_int($raw)) $value = $raw;
        elseif (is_string($raw) && preg_match('/\A[1-9][0-9]{0,8}\z/', $raw)) $value = (int) $raw;
        else throw new Prx391_Error('invalid_filter', 400, ['field' => $field]);
        if ($value < 1 || $value > $max)
            throw new Prx391_Error('invalid_filter', 400, ['field' => $field, 'max' => $max]);
        return $value;
    }

    private static function normalize_row(array $row): array
    {
        foreach (['id', 'assignee_id', 'deadline_hint_days'] as $field)
        {
            if (array_key_exists($field, $row) && $row[$field] !== NULL) $row[$field] = (int) $row[$field];
        }
        foreach (['received_at', 'deadline_at', 'outbound_date', 'updated_at'] as $field)
        {
            if (array_key_exists($field, $row) && $row[$field] !== NULL) $row[$field] = (string) $row[$field];
        }
        return $row;
    }
}
