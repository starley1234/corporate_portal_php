<?php defined('SYSPATH') or die('No direct script access.');

/** Планы, их файлы и шаги конвейера. Права и транзакции — в сервисах. */
final class Model_Prx407_Plan
{
    private const FIELDS = 'id, owner_id, template_id, title, status, error_code, dossier::text AS dossier, dossier_edited, warnings::text AS warnings, '
        .'version, approved_by, approved_at, created_at, updated_at, expires_at';

    public static function insert(int $owner, string $template, string $title, int $ttl_hours): int
    {
        return (int) (Prx_Db::one(
            'INSERT INTO prx_407_plans (owner_id, template_id, title, expires_at) '
            .'VALUES (:owner, :template, :title, now() + (:ttl * interval \'1 hour\')) RETURNING id',
            [':owner' => $owner, ':template' => $template, ':title' => $title, ':ttl' => $ttl_hours]
        )['id'] ?? 0);
    }

    public static function find(int $id): ?array
    {
        return Prx_Db::one('SELECT '.self::FIELDS.' FROM prx_407_plans WHERE id = :id AND expires_at > now()', [':id' => $id]);
    }

    /** Блокирует план до конца транзакции: этапы переключает кто-то один. */
    public static function lock(int $id): ?array
    {
        return Prx_Db::one('SELECT '.self::FIELDS.' FROM prx_407_plans WHERE id = :id AND expires_at > now() FOR UPDATE', [':id' => $id]);
    }

    public static function recent(int $owner, int $limit): array
    {
        return Prx_Db::select(
            'SELECT p.id, p.title, p.status, p.version, p.dossier->\'name\'->>\'value\' AS name, p.created_at, p.updated_at, '
            .'(SELECT count(*) FROM prx_407_files f WHERE f.plan_id = p.id) AS files '
            .'FROM prx_407_plans p WHERE p.owner_id = :owner AND p.expires_at > now() ORDER BY p.id DESC LIMIT :limit',
            [':owner' => $owner, ':limit' => $limit]
        );
    }

    public static function set_status(int $id, string $status, ?string $error = NULL): int
    {
        return Prx_Db::execute('UPDATE prx_407_plans SET status = :status, error_code = :error, updated_at = now() WHERE id = :id',
            [':id' => $id, ':status' => $status, ':error' => $error]);
    }

    public static function set_dossier(int $id, array $dossier, bool $edited): int
    {
        return Prx_Db::execute('UPDATE prx_407_plans SET dossier = :dossier::jsonb, dossier_edited = :edited, updated_at = now() WHERE id = :id',
            [':id' => $id, ':dossier' => self::json($dossier), ':edited' => $edited ? 't' : 'f']);
    }

    public static function set_warnings(int $id, array $warnings): int
    {
        return Prx_Db::execute('UPDATE prx_407_plans SET warnings = :warnings::jsonb WHERE id = :id',
            [':id' => $id, ':warnings' => self::json(array_values($warnings))]);
    }

    public static function set_approved(int $id, int $version, int $by, int $ttl_hours): int
    {
        return Prx_Db::execute(
            'UPDATE prx_407_plans SET status = \'approved\', version = :version, approved_by = :by, approved_at = now(), updated_at = now(), '
            .'expires_at = GREATEST(expires_at, now() + (:ttl * interval \'1 hour\')) WHERE id = :id',
            [':id' => $id, ':version' => $version, ':by' => $by, ':ttl' => $ttl_hours]);
    }

    /** Правка снова делает план черновиком; номер последней версии остаётся. */
    public static function reopen(int $id): int
    {
        return Prx_Db::execute('UPDATE prx_407_plans SET status = \'review\', approved_by = NULL, approved_at = NULL, updated_at = now() WHERE id = :id AND status IN (\'review\',\'approved\')',
            [':id' => $id]);
    }

    public static function active_ids(int $limit): array
    {
        return array_map('intval', array_column(Prx_Db::select(
            'SELECT id FROM prx_407_plans WHERE status IN (\'ingest\',\'facts\',\'fill\') AND expires_at > now() ORDER BY updated_at LIMIT :limit',
            [':limit' => $limit]), 'id'));
    }

    public static function expired_ids(int $limit): array
    {
        return array_map('intval', array_column(Prx_Db::select(
            'SELECT id FROM prx_407_plans WHERE expires_at <= now() ORDER BY expires_at LIMIT :limit', [':limit' => $limit]), 'id'));
    }

    public static function delete(int $id): int
    {
        return Prx_Db::execute('DELETE FROM prx_407_plans WHERE id = :id', [':id' => $id]);
    }

    // ------------------------------------------------------------ файлы

    public static function insert_file(int $plan, int $no, array $file): void
    {
        Prx_Db::execute('INSERT INTO prx_407_files (plan_id, no, file_id, name, format, sha256) VALUES (:plan, :no, :file, :name, :format, :sha)',
            [':plan' => $plan, ':no' => $no, ':file' => $file['file_id'], ':name' => $file['name'], ':format' => $file['format'], ':sha' => $file['sha256']]);
    }

    public static function files(int $plan): array
    {
        return Prx_Db::select('SELECT no, file_id, name, format, sha256, pages, status, error_code FROM prx_407_files WHERE plan_id = :plan ORDER BY no', [':plan' => $plan]);
    }

    public static function set_file(int $plan, int $no, string $status, ?int $pages, ?string $error): void
    {
        Prx_Db::execute('UPDATE prx_407_files SET status = :status, pages = :pages, error_code = :error WHERE plan_id = :plan AND no = :no',
            [':plan' => $plan, ':no' => $no, ':status' => $status, ':pages' => $pages, ':error' => $error]);
    }

    /** @return int[] */
    public static function referenced_files(array $file_ids): array
    {
        $ids = array_filter(array_map('intval', $file_ids), static fn (int $id): bool => $id > 0);
        if ($ids === []) return [];
        return array_map('intval', array_column(Prx_Db::select('SELECT file_id FROM prx_407_files WHERE file_id = ANY(:ids::bigint[])',
            [':ids' => '{'.implode(',', $ids).'}']), 'file_id'));
    }

    // ------------------------------------------------------------ шаги

    public static function insert_step(int $plan, string $kind, int $job, array $items): void
    {
        Prx_Db::execute('INSERT INTO prx_407_steps (plan_id, kind, job_id, items) VALUES (:plan, :kind, :job, :items::jsonb)',
            [':plan' => $plan, ':kind' => $kind, ':job' => $job, ':items' => self::json($items)]);
    }

    public static function step_by_job(int $job): ?array
    {
        return Prx_Db::one('SELECT id, plan_id, kind, job_id, items::text AS items, status, error_code FROM prx_407_steps WHERE job_id = :job', [':job' => $job]);
    }

    public static function steps(int $plan, string $kind, string $status): array
    {
        return Prx_Db::select('SELECT id, job_id, items::text AS items, error_code FROM prx_407_steps WHERE plan_id = :plan AND kind = :kind AND status = :status ORDER BY id',
            [':plan' => $plan, ':kind' => $kind, ':status' => $status]);
    }

    public static function step_counts(int $plan): array
    {
        return Prx_Db::select('SELECT kind, status, count(*) AS n FROM prx_407_steps WHERE plan_id = :plan GROUP BY kind, status', [':plan' => $plan]);
    }

    public static function finish_step(int $id, string $status, ?string $error = NULL): int
    {
        return Prx_Db::execute('UPDATE prx_407_steps SET status = :status, error_code = :error, finished_at = now() WHERE id = :id AND status = \'queued\'',
            [':id' => $id, ':status' => $status, ':error' => $error]);
    }

    public static function set_step_items(int $id, array $items): void
    {
        Prx_Db::execute('UPDATE prx_407_steps SET items = CAST(:items AS jsonb) WHERE id = :id', [':id' => $id, ':items' => self::json($items)]);
    }

    public static function delete_steps(int $plan, string $kind, ?string $status = NULL): void
    {
        Prx_Db::execute('DELETE FROM prx_407_steps WHERE plan_id = :plan AND kind = :kind AND (:status = \'\' OR status = :status)',
            [':plan' => $plan, ':kind' => $kind, ':status' => (string) $status]);
    }

    public static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
