<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Политика прогона: читать историю может администратор или тот, кто запускал.
 * RBAC страницы (`prx413.view`) уже проверен контроллером — здесь объектная часть.
 */
class Policy_Prx413_Run extends Prx_Policy
{
    protected const VIEW_ACL = 'prx413.view';
    protected const EDIT_ACL = 'prx413.run';

    protected function scope(Prx_Principal $actor, array $row): bool
    {
        if ( ! $actor instanceof Prx_Actor)
        {
            return FALSE;
        }

        return $actor->isAdmin()
            OR ($actor->id() > 0 AND (int) ($row['started_by'] ?? 0) === $actor->id());
    }
}
