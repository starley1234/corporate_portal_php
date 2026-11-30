<?php defined('SYSPATH') or die('No direct script access.');

/** prx_447_runs: весь SQL таблицы — здесь (сервис SQL не пишет). owner_id — ID сотрудника. */
class Model_Prx447_Run {

    public static function insert(int $owner, string $title, string $name, int $file_id, string $sha, int $size): array
    {
        $row = Prx_Db::one(
            'INSERT INTO prx_447_runs (owner_id, title, original_name, file_id, file_sha256, size_bytes)
             VALUES (:owner, :title, :name, :file, :sha, :size) RETURNING *',
            [':owner' => $owner, ':title' => $title, ':name' => $name, ':file' => $file_id, ':sha' => $sha, ':size' => $size]);
        if ( ! is_array($row)) throw new RuntimeException('prx447: INSERT run без RETURNING');

        return $row;
    }

    public static function get(int $id): ?array
    {
        return Prx_Db::one('SELECT * FROM prx_447_runs WHERE id = :id', [':id' => $id]);
    }

    /** Строка под блокировкой — внутри транзакции сервиса (счётчик этапов, удаление). */
    public static function lock(int $id): ?array
    {
        return Prx_Db::one('SELECT * FROM prx_447_runs WHERE id = :id FOR UPDATE', [':id' => $id]);
    }

    /** Последние прогоны со сводкой этапов (все сотрудники с prx447.view). */
    public static function recent(int $limit): array
    {
        return Prx_Db::select(
            'SELECT r.*, count(s.id) AS stages,
                    count(s.id) FILTER (WHERE s.status IN (\'queued\', \'running\')) AS active,
                    count(s.id) FILTER (WHERE s.status = \'failed\') AS failed
               FROM prx_447_runs r LEFT JOIN prx_447_stages s ON s.run_id = r.id
              GROUP BY r.id ORDER BY r.id DESC LIMIT '.max(1, $limit));
    }

    /** Прогоны сотрудника сверх $keep последних (уборка при новой загрузке). */
    public static function beyond(int $owner, int $keep): array
    {
        return array_map('intval', array_column(Prx_Db::select(
            'SELECT id FROM prx_447_runs WHERE owner_id = :owner ORDER BY id DESC OFFSET '.max(0, $keep),
            [':owner' => $owner]), 'id'));
    }

    public static function set_pages(int $id, int $pages): void
    {
        Prx_Db::execute('UPDATE prx_447_runs SET pages = :pages, updated_at = now() WHERE id = :id', [':id' => $id, ':pages' => $pages]);
    }

    public static function touch(int $id): void
    {
        Prx_Db::execute('UPDATE prx_447_runs SET updated_at = now() WHERE id = :id', [':id' => $id]);
    }

    public static function delete(int $id): int
    {
        return Prx_Db::execute('DELETE FROM prx_447_runs WHERE id = :id', [':id' => $id]);
    }

    /** Какие из file_id ещё нужны модулю (исходные PDF, PNG страниц, артефакты этапов) — для Storage::sweep_orphans. */
    public static function referenced_files(array $ids): array
    {
        if ($ids === []) return [];
        $in = implode(', ', array_map('intval', $ids));

        return array_map('intval', array_column(Prx_Db::select(
            'SELECT file_id AS id FROM prx_447_runs WHERE file_id IN ('.$in.')
             UNION SELECT file_id FROM prx_447_pages WHERE file_id IN ('.$in.')
             UNION SELECT result_file_id FROM prx_447_stages WHERE result_file_id IN ('.$in.')'), 'id'));
    }
}
