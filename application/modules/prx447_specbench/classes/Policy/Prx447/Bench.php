<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Доступ к стенду prx447. Прогоны видит каждый, у кого prx447.view (стенд —
 * инструмент настройки разбора: результаты коллеги — тоже материал для
 * сравнения); запуск этапов, загрузка и удаление — prx447.run. Удалить
 * прогон может только его автор.
 */
final class Policy_Prx447_Bench
{
    // Ключи application/config/acl.php — в проверках литералами (acl-lint).
    public const VIEW_ACL = 'prx447.view';
    public const RUN_ACL = 'prx447.run';

    public static function require_view(Prx_Actor $actor): int
    {
        if ($actor->isGuest()) throw new Prx447_Error('unauthorized', 401);
        if ( ! $actor->can('prx447.view')) throw new Prx447_Error('forbidden', 403);

        return $actor->id();
    }

    public static function require_run(Prx_Actor $actor): int
    {
        $user = self::require_view($actor);
        if ( ! $actor->can('prx447.run')) throw new Prx447_Error('forbidden', 403);

        return $user;
    }

    public static function require_owner(Prx_Actor $actor, array $run): void
    {
        if ((int) $run['owner_id'] !== self::require_run($actor)) throw new Prx447_Error('forbidden', 403);
    }
}
