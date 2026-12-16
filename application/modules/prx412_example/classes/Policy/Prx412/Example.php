<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Политика записи — ответ на вопрос «можно ли этому актору ЭТУ запись».
 *
 * RBAC (`prx412.view` / `prx412.manage`) уже проверен в контроллере, здесь —
 * только объектная часть: админ или автор записи. Принимается Prx_Principal,
 * поэтому то же правило работает и для машинного ключа prx150.
 *
 * requireView()/requireDelete() отвечают 403 (нет права на модуль) или 404
 * (чужая запись): существование чужих записей не раскрываем.
 */
class Policy_Prx412_Example extends Prx_Policy
{
    protected const VIEW_ACL = 'prx412.view';
    protected const EDIT_ACL = 'prx412.manage';

    protected function scope(Prx_Principal $actor, array $row): bool
    {
        if ( ! $actor instanceof Prx_Actor)
        {
            // Машинный ключ эти записи не создаёт и не читает.
            return FALSE;
        }

        return $actor->isAdmin()
            OR ($actor->id() > 0 AND (int) ($row['created_by'] ?? 0) === $actor->id());
    }
}
