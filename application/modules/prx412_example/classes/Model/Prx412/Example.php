<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Model — только запросы (Д8): один публичный метод = один запрос, только
 * именованные параметры `:name`. Никаких прав, событий, Storage и HTTP —
 * это слои выше. Имя класса повторяет путь (Kohana-автозагрузка).
 */
class Model_Prx412_Example
{
    /** Последние записи журнала (для администратора). */
    public static function list_recent(int $limit = 50): array
    {
        return Prx_Db::select(
            'SELECT id, note, created_by, created_at
             FROM prx_412_examples
             ORDER BY id DESC
             LIMIT :limit',
            [':limit' => max(1, $limit)]);
    }

    /** Последние записи конкретного автора (фильтр в SQL по индексу). */
    public static function list_by_author(int $created_by, int $limit = 50): array
    {
        return Prx_Db::select(
            'SELECT id, note, created_by, created_at
             FROM prx_412_examples
             WHERE created_by = :created_by
             ORDER BY id DESC
             LIMIT :limit',
            [':created_by' => $created_by, ':limit' => max(1, $limit)]);
    }

    /** Создание записи; возвращает id (0 — не создана). */
    public static function insert_one(int $created_by, string $note): int
    {
        $row = Prx_Db::one(
            'INSERT INTO prx_412_examples (created_by, note)
             VALUES (:created_by, :note)
             RETURNING id',
            [':created_by' => $created_by, ':note' => $note]);

        return $row ? (int) $row['id'] : 0;
    }

    /** Одна запись по id или NULL. */
    public static function find(int $id): ?array
    {
        return Prx_Db::one(
            'SELECT id, note, created_by, created_at FROM prx_412_examples WHERE id = :id',
            [':id' => $id]);
    }

    /** Удаление; возвращает число удалённых строк. */
    public static function delete_one(int $id): int
    {
        return Prx_Db::execute(
            'DELETE FROM prx_412_examples WHERE id = :id',
            [':id' => $id]);
    }
}
