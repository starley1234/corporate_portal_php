<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Машинный read API реестра. Организация/глобальный доступ и sensitivity
 * приходят только из проверенного principal; исходное письмо, история,
 * вложения и deadline_quote этим запросам недоступны.
 * Д8: один публичный метод — один параметризованный запрос.
 */
final class Model_Prx391_Api
{
    public static function count_for_api(?int $organization_id, bool $global, bool $sensitive, array $filters): int
    {
        [$where, $params] = self::where($organization_id, $global, $sensitive, $filters);
        $row = Prx_Db::one(
            'SELECT count(*) AS total FROM prx_391_documents d '
            .'LEFT JOIN prx_391_types t ON t.id = d.type_id '
            .'LEFT JOIN prx_391_correspondents c ON c.id = d.correspondent_id '
            .'WHERE '.implode(' AND ', $where),
            $params
        );
        return (int) ($row['total'] ?? 0);
    }

    public static function list_for_api(?int $organization_id, bool $global, bool $sensitive, array $filters): array
    {
        [$where, $params] = self::where($organization_id, $global, $sensitive, $filters);
        $params[':limit'] = (int) $filters['per_page'];
        $params[':offset'] = ((int) $filters['page'] - 1) * (int) $filters['per_page'];

        $columns = 'd.id, d.reg_no, d.subject, t.code AS type_code, t.title AS type_title, '
            .'c.name AS correspondent_name, d.received_at, d.deadline_at, d.deadline_source, '
            .'d.status, d.priority, d.sensitivity, d.risk_level, d.updated_at';
        if ($sensitive)
        {
            $columns .= ', c.inn AS correspondent_inn, c.email AS correspondent_email, '
                .'d.sender_name, d.sender_email, d.sender_inn, d.outbound_no, d.outbound_date, '
                .'d.contract_no, d.amount::text AS amount, d.currency, d.deadline_hint_days, '
                .'d.deadline_hint_unit, d.summary, d.assignee_id, d.assignee_role, d.department';
        }

        return Prx_Db::select(
            'SELECT '.$columns.' FROM prx_391_documents d '
            .'LEFT JOIN prx_391_types t ON t.id = d.type_id '
            .'LEFT JOIN prx_391_correspondents c ON c.id = d.correspondent_id '
            .'WHERE '.implode(' AND ', $where)
            .' ORDER BY d.received_at DESC, d.id DESC LIMIT :limit OFFSET :offset',
            $params
        );
    }

    public static function document_for_api(int $id, ?int $organization_id, bool $global, bool $sensitive): ?array
    {
        $where = ['d.id = :id', "d.status <> 'archived'"];
        $params = [':id' => $id];
        self::append_access_filter($where, $params, $organization_id, $global, $sensitive);
        $columns = 'd.id, d.reg_no, d.subject, t.code AS type_code, t.title AS type_title, '
            .'c.name AS correspondent_name, d.received_at, d.deadline_at, d.deadline_source, '
            .'d.status, d.priority, d.sensitivity, d.risk_level, d.updated_at';
        if ($sensitive)
        {
            $columns .= ', c.inn AS correspondent_inn, c.email AS correspondent_email, '
                .'d.sender_name, d.sender_email, d.sender_inn, d.outbound_no, d.outbound_date, '
                .'d.contract_no, d.amount::text AS amount, d.currency, d.deadline_hint_days, '
                .'d.deadline_hint_unit, d.summary, d.assignee_id, d.assignee_role, d.department';
        }
        return Prx_Db::one(
            'SELECT '.$columns.' FROM prx_391_documents d '
            .'LEFT JOIN prx_391_types t ON t.id = d.type_id '
            .'LEFT JOIN prx_391_correspondents c ON c.id = d.correspondent_id '
            .'WHERE '.implode(' AND ', $where).' LIMIT 1',
            $params
        );
    }

    /** Фильтры приходят только после строгой нормализации в Service. */
    private static function where(?int $organization_id, bool $global, bool $sensitive, array $filters): array
    {
        $where = ["d.status <> 'archived'"];
        $params = [];
        self::append_access_filter($where, $params, $organization_id, $global, $sensitive);

        if (($filters['status'] ?? '') !== '')
        {
            $where[] = 'd.status = :status';
            $params[':status'] = $filters['status'];
        }
        if (($filters['type'] ?? '') !== '')
        {
            $where[] = 't.code = :type';
            $params[':type'] = $filters['type'];
        }
        if (($filters['q'] ?? '') !== '')
        {
            $clauses = [
                'position(lower(:q_subject) in lower(d.subject)) > 0',
                'position(lower(:q_reg_no) in lower(d.reg_no)) > 0',
                'position(lower(:q_correspondent) in lower(coalesce(c.name, \'\'))) > 0',
            ];
            $params[':q_subject'] = $filters['q'];
            $params[':q_reg_no'] = $filters['q'];
            $params[':q_correspondent'] = $filters['q'];
            if ($sensitive)
            {
                $clauses[] = 'position(lower(:q_sender) in lower(coalesce(d.sender_name, \'\'))) > 0';
                $params[':q_sender'] = $filters['q'];
            }
            $where[] = '('.implode(' OR ', $clauses).')';
        }
        return [$where, $params];
    }

    private static function append_access_filter(array &$where, array &$params, ?int $organization_id, bool $global, bool $sensitive): void
    {
        if ( ! $global)
        {
            $where[] = 'd.organization_id = :organization_id';
            $params[':organization_id'] = (int) $organization_id;
        }
        // Unknown/invalid sensitivity labels fail closed, including for the
        // sensitive scope. The latter adds known protected classes only.
        $where[] = $sensitive
            ? "d.sensitivity IN ('public', 'internal', 'personal', 'commercial')"
            : "d.sensitivity IN ('public', 'internal')";
    }
}
