<?php defined('SYSPATH') or die('No direct script access.');
final class Policy_Prx304_QuestionSet
{
    public const SCOPE = 'prx304.generate';
    public static function ownerId(Prx_Principal $principal): int
    {
        if ($principal instanceof Prx_Actor)
        {
            if ($principal->isGuest()) throw new Prx304_Error('unauthorized', 401);
            if ( ! $principal->can('prx304.ui')) throw new Prx304_Error('forbidden', 403);
            return -$principal->id();
        }
        if ($principal instanceof Prx150_Principal && $principal->id() > 0 && $principal->hasScope(self::SCOPE)) return $principal->id();
        throw new Prx304_Error('forbidden', 403);
    }
}
