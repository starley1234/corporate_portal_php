<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Инициализация модуля prx595_useradmin («Пользователи и роли»).
 *
 * Только для администратора: /prx595/admin — управление пользователями
 * (создание, поиск, роли, пароль, блокировка через снятие роли login),
 * /prx595/admin/roles — роли, /prx595/admin/activity — последняя активность
 * системы (включая гостей с кукой ubid: Visitor::uid() = 'g:<ubid>').
 *
 * Таблицы ядра users/roles/roles_users БЕЗ префикса (approved) —
 * без изменения схемы; блокировка = отсутствие роли 'login'.
 */

// Canonical administration and module-home routes.
Route::set('prx595_admin', 'prx595_useradmin/admin(/<action>(/<id>))')
    ->defaults(['controller' => 'Prx595_Admin', 'action' => 'index']);
Route::set('prx595_useradmin_home', 'prx595_useradmin')
    ->defaults(['controller' => 'Prx595_Admin', 'action' => 'index']);

// Legacy admin path retained for compatibility, redirecting safe reads only.
Route::set('prx595_admin_legacy', 'prx595/admin(/<action>(/<id>))')
    ->defaults(['controller' => 'Prx595_Admin', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx595/admin', '/prx595_useradmin/admin'));
