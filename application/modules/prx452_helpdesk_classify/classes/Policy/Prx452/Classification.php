<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Владелец задания: сотрудник со страницы — отрицательный ID пользователя,
 * ключ prx150 — положительный ID ключа. Так задания UI и API не пересекаются:
 * чужое задание не видно ни по ID, ни по ключу идемпотентности (404).
 */
final class Policy_Prx452_Classification
{
    public static function ownerId(Prx_Principal $principal): int
    {
        if ($principal instanceof Prx_Actor)
        {
            if ($principal->isGuest()) throw new Prx452_Error('unauthorized', 401);
            if ( ! $principal->can('prx452.ui')) throw new Prx452_Error('forbidden', 403);
            return -$principal->id();
        }
        if ($principal instanceof Prx150_Principal)
        {
            if ($principal->id() <= 0) throw new Prx452_Error('unauthorized', 401);
            if ( ! $principal->hasScope(Service_Prx452_Classification::SCOPE))
                throw new Prx452_Error('forbidden', 403);
            return $principal->id();
        }
        throw new Prx452_Error('forbidden', 403);
    }
}
