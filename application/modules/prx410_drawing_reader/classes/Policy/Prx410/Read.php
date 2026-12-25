<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Доступ к заданию: видит автор и администратор. Гость к сервису не допускается
 * (проверяется в контроллере через prx410.ui). Чужой ID отвечает 404, не 403.
 */
final class Policy_Prx410_Read
{
    public static function can_view(Prx_Actor $actor, array $row): bool
    {
        if ($actor->isGuest()) return FALSE;
        return $actor->isAdmin() || ($actor->id() > 0 && (int) $row['created_by'] === $actor->id());
    }
}
