<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Владелец и доступ к заданию для двух входов: сотрудник (сессия, Prx_Actor)
 * и машинный ключ prx150 (Prx150_Principal). Чужой ID — 404 у вызывающего кода.
 */
final class Policy_Prx410_Read
{
    /**
     * Внутренний ключ владельца, как в prx395: ключ prx150 → ID ключа (> 0),
     * сотрудник → -ID пользователя (< 0). Пространства не пересекаются.
     */
    public static function ownerId(Prx_Principal $principal): int
    {
        if ($principal instanceof Prx150_Principal)
        {
            if ($principal->id() <= 0) throw new Prx410_Error('unauthorized', 401);
            if ( ! $principal->hasScope(Service_Prx410_Drawing::SCOPE)) throw new Prx410_Error('forbidden', 403);
            return $principal->id();
        }
        if ($principal instanceof Prx_Actor)
        {
            if ($principal->isGuest()) throw new Prx410_Error('unauthorized', 401);
            if ( ! $principal->can(Service_Prx410_Drawing::ABILITY)) throw new Prx410_Error('forbidden', 403);
            return -$principal->id();
        }
        throw new Prx410_Error('forbidden', 403);
    }

    /** Видит задание владелец (сотрудник или ключ, который его создал); админ — задания сотрудников. */
    public static function can_view(Prx_Principal $principal, array $row): bool
    {
        if ($principal instanceof Prx150_Principal)
        {
            return $principal->id() > 0 && (int) ($row['api_client_id'] ?? 0) === $principal->id();
        }
        if ($principal instanceof Prx_Actor)
        {
            if ($principal->isGuest()) return FALSE;
            return $principal->isAdmin()
                || ($principal->id() > 0 && (int) ($row['created_by'] ?? 0) === $principal->id());
        }
        return FALSE;
    }
}
