<?php defined('SYSPATH') or die('No direct script access.');

/** План видит только владелец: сотрудник (ID < 0) или ключ API (ID > 0). Администратору чужие планы тоже закрыты. */
final class Policy_Prx407_Plan extends Prx_Policy
{
    protected const VIEW_ACL = 'prx407.ui';
    protected const EDIT_ACL = 'prx407.ui';
    public const SCOPE = 'prx407.plan';

    public static function owner_id(Prx_Principal $principal): int
    {
        if ($principal instanceof Prx_Actor)
        {
            if ($principal->isGuest()) throw new Prx407_Error('unauthorized', 401);
            if ( ! $principal->can('prx407.ui')) throw new Prx407_Error('forbidden', 403);
            return -$principal->id();
        }
        if ($principal instanceof Prx150_Principal)
        {
            if ($principal->id() < 1) throw new Prx407_Error('unauthorized', 401);
            if ( ! $principal->hasScope(self::SCOPE)) throw new Prx407_Error('forbidden', 403);
            return $principal->id();
        }
        throw new Prx407_Error('forbidden', 403);
    }

    /** Своя запись; чужая и отсутствующая одинаково дают 404. */
    public static function require_own(Prx_Principal $principal, ?array $plan): array
    {
        if ($plan === NULL || ! (new self)->view($principal, $plan)) throw new Prx407_Error('not_found', 404);
        return $plan;
    }

    protected function scope(Prx_Principal $actor, array $row): bool
    {
        return (int) $row['owner_id'] === self::owner_id($actor);
    }
}
