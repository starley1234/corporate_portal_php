<?php defined('SYSPATH') or die('No direct script access.');

/** Чужие задания не раскрываются; UI-пользователь и ключ — разные владельцы. */
final class Policy_Prx406_Extraction
{
    public static function ownerId(Prx_Principal $principal): int
    {
        if ($principal instanceof Prx_Actor)
        {
            if ($principal->isGuest()) throw new Prx406_Error('unauthorized', 401);
            if ( ! $principal->can('prx406.ui')) throw new Prx406_Error('forbidden', 403);
            return -$principal->id();
        }
        if ($principal instanceof Prx150_Principal)
        {
            if ($principal->id() < 1) throw new Prx406_Error('unauthorized', 401);
            if ( ! $principal->hasScope(Service_Prx406_Extraction::SCOPE))
                throw new Prx406_Error('forbidden', 403);
            return $principal->id();
        }
        throw new Prx406_Error('forbidden', 403);
    }
}
