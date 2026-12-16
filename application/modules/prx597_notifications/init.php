<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Инициализация модуля prx597_notifications («Центр уведомлений»).
 *
 * UI: /prx597_notifications и /prx597_notifications/admin/*.
 * API, вебхуки, отписка и их контракты остаются на /prx597/*.
 */

// Канал приходит как действие: /prx597/hook/telegram → action_telegram.
// Регэксп не давит подсунуть чужой канал (иначе 404 на маршруте).
Route::set('prx597_hook', 'prx597/hook/<action>', ['action' => '(telegram|max)'])
    ->defaults(['controller' => 'Prx597_Hook']);

// Машинные и внешние endpoints: их адреса не входят в UI-миграцию.
Route::set('prx597_api', 'prx597/api(/<action>)')
    ->defaults(['controller' => 'Prx597_Api', 'action' => 'unread']);
Route::set('prx597_unsub', 'prx597/unsub')
    ->defaults(['controller' => 'Prx597_Unsub', 'action' => 'index']);

// Canonical UI routes.
Route::set('prx597_notifications_admin', 'prx597_notifications/admin(/<action>)')
    ->defaults(['controller' => 'Prx597_Admin', 'action' => 'index']);
Route::set('prx597_notifications_home', 'prx597_notifications')
    ->defaults(['controller' => 'Prx597_Notifications', 'action' => 'index']);

// Legacy UI aliases. API, hook, and unsubscribe paths above remain separate.
Route::set('prx597_admin_legacy', 'prx597/admin(/<action>)')
    ->defaults(['controller' => 'Prx597_Admin', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx597/admin', '/prx597_notifications/admin'));
Route::set('prx597_page_legacy', 'prx597')
    ->defaults(['controller' => 'Prx597_Notifications', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx597', '/prx597_notifications', ['exact_only' => TRUE]));
