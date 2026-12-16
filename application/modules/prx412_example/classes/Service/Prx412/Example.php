<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Сценарий модуля: проверка входа, права через политику, транзакция и событие.
 * SQL живёт в Model_Prx412_Example — по одному запросу на метод (Д8).
 *
 * Событие публикуется только через фасад Event::publish() и несёт только ID:
 * подписчик при необходимости перечитывает объект сам и проверяет свои права.
 */
class Service_Prx412_Example
{
    /** Предел длины заметки, символов Unicode. */
    public const MAX_NOTE_CHARS = 500;

    /**
     * Записи, видимые актору: RBAC — в контроллере, объектный фильтр — здесь.
     */
    public function list_for(Prx_Actor $actor): array
    {
        $policy = new Policy_Prx412_Example;

        return array_values(array_filter(
            Model_Prx412_Example::list_recent(50),
            static fn (array $row): bool => $policy->view($actor, $row)
        ));
    }

    /**
     * Добавить запись в журнал примеров.
     *
     * @throws Prx412_Error пустая или слишком длинная заметка
     */
    public function add(Prx_Actor $actor, string $note): int
    {
        $actor->require('prx412.manage');

        $note = trim(preg_replace('/\s+/u', ' ', $note) ?? '');
        if ($note === '')
        {
            throw new Prx412_Error('Заметка не может быть пустой', 400);
        }
        if (mb_strlen($note, 'UTF-8') > self::MAX_NOTE_CHARS)
        {
            throw new Prx412_Error('Заметка длиннее '.self::MAX_NOTE_CHARS.' символов', 413);
        }

        $id = Prx_Db::transaction(
            static fn (): int => Model_Prx412_Example::insert_one($actor->id(), $note)
        );

        Event::publish('prx412.example.created', ['example_id' => $id], $actor->id());

        return $id;
    }

    /**
     * Удалить запись: право на объект решает политика, а не авторство в контроллере.
     */
    public function remove(Prx_Actor $actor, int $id): void
    {
        $actor->require('prx412.manage');

        $row = Model_Prx412_Example::find($id);
        if ( ! $row)
        {
            throw HTTP_Exception::factory(404, 'Запись не найдена');
        }

        (new Policy_Prx412_Example)->requireDelete($actor, $row);

        Prx_Db::transaction(static fn (): int => Model_Prx412_Example::delete_one($id));

        Event::publish('prx412.example.deleted', ['example_id' => $id], $actor->id());
    }
}
