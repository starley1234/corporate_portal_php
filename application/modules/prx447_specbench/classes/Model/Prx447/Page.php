<?php defined('SYSPATH') or die('No direct script access.');

/** prx_447_pages: PNG страниц прогона (артефакты prx212). */
class Model_Prx447_Page {

    /** Текущая картинка страницы под блокировкой (повтор этапа «страницы» заменяет её). */
    public static function lock_file(int $run_id, int $page): ?int
    {
        $row = Prx_Db::one('SELECT file_id FROM prx_447_pages WHERE run_id = :run AND page = :page FOR UPDATE',
            [':run' => $run_id, ':page' => $page]);

        return $row !== NULL ? (int) $row['file_id'] : NULL;
    }

    public static function upsert(int $run_id, int $page, int $file_id, int $width, int $height): void
    {
        Prx_Db::execute(
            'INSERT INTO prx_447_pages (run_id, page, file_id, width, height) VALUES (:run, :page, :file, :w, :h)
             ON CONFLICT (run_id, page) DO UPDATE SET file_id = EXCLUDED.file_id, width = EXCLUDED.width, height = EXCLUDED.height',
            [':run' => $run_id, ':page' => $page, ':file' => $file_id, ':w' => $width, ':h' => $height]);
    }

    public static function get(int $run_id, int $page): ?array
    {
        return Prx_Db::one('SELECT * FROM prx_447_pages WHERE run_id = :run AND page = :page', [':run' => $run_id, ':page' => $page]);
    }

    public static function for_run(int $run_id): array
    {
        return Prx_Db::select('SELECT page, width, height FROM prx_447_pages WHERE run_id = :run ORDER BY page', [':run' => $run_id]);
    }

    public static function files_for_run(int $run_id): array
    {
        return array_map('intval', array_column(Prx_Db::select(
            'SELECT file_id FROM prx_447_pages WHERE run_id = :run', [':run' => $run_id]), 'file_id'));
    }
}
