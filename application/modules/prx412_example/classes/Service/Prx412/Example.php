<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Сценарий модуля: проверка входа, прав, владения, транзакция и событие.
 * SQL живёт в Model_Prx412_Example — по одному запросу на метод (Д8).
 *
 * Для простого модуля с одним условием (автор или админ) проверка доступа к
 * записи остаётся прямо здесь, без отдельного файла Policy. Если правил станет
 * несколько (организация, подразделение, машинные ключи prx150) — выносите их
 * в `classes/Policy/PrxNNN/<Сущность>.php` на базе `Prx_Policy`.
 *
 * Событие публикуется только через фасад Event::publish() и несёт только ID:
 * подписчик при необходимости перечитывает объект сам и проверяет свои права.
 */
class Service_Prx412_Example
{
    /** Предел длины заметки, символов Unicode. */
    public const MAX_NOTE_CHARS = 500;

    /**
     * Записи, видимые актору: фильтр идёт в SQL, чтобы LIMIT 50 не скрывал
     * старые записи автора за чужими.
     */
    public function list_for(Prx_Actor $actor): array
    {
        if ($actor->isGuest() || ! $actor->can('prx412.view'))
        {
            return [];
        }

        if ($actor->isAdmin())
        {
            return Model_Prx412_Example::list_recent(50);
        }

        return Model_Prx412_Example::list_by_author($actor->id(), 50);
    }

    /**
     * Добавить запись в журнал примеров.
     *
     * @throws Prx412_Error код invalid_utf8 (400), empty_note (400) или note_too_long (413)
     */
    public function add(Prx_Actor $actor, string $note): int
    {
        $actor->require('prx412.manage');

        $normalized = preg_replace('/\s+/u', ' ', $note);
        if ($normalized === NULL)
        {
            throw new Prx412_Error('invalid_utf8', 400);
        }

        $note = trim($normalized);
        if ($note === '')
        {
            throw new Prx412_Error('empty_note', 400);
        }
        if (mb_strlen($note, 'UTF-8') > self::MAX_NOTE_CHARS)
        {
            throw new Prx412_Error('note_too_long', 413, ['max_chars' => self::MAX_NOTE_CHARS]);
        }

        $id = Prx_Db::transaction(
            static fn (): int => Model_Prx412_Example::insert_one($actor->id(), $note)
        );
        if ($id <= 0)
        {
            throw new RuntimeException('Insert did not return example id');
        }

        Event::publish('prx412.example.created', ['example_id' => $id], $actor->id());

        return $id;
    }

    /**
     * Удалить запись: может только автор или администратор.
     * Чужая и несуществующая записи отвечают 404, чтобы не раскрывать чужие ID.
     */
    public function remove(Prx_Actor $actor, int $id): void
    {
        $actor->require('prx412.manage');

        $row = Model_Prx412_Example::find($id);
        if ( ! $row || ! $this->can_manage_row($actor, $row))
        {
            throw HTTP_Exception::factory(404, 'Запись не найдена');
        }

        Prx_Db::transaction(static fn (): int => Model_Prx412_Example::delete_one($id));

        Event::publish('prx412.example.deleted', ['example_id' => $id], $actor->id());
    }

    private function can_manage_row(Prx_Actor $actor, array $row): bool
    {
        return $actor->isAdmin()
            || ($actor->id() > 0 && (int) ($row['created_by'] ?? 0) === $actor->id());
    }
}
