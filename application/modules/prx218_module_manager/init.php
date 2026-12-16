<?php defined('SYSPATH') or die('No direct script access.');
/**
 * Init file for Module Manager (Registry)
 * Module ID: 218
 * Prefix: prx218_
 */

/**
 * Canonical UI paths use /prx218_module_manager; machine API remains at
 * /prx218/api/* and is intentionally not moved.
 */

// Existing API endpoint — URL and behavior unchanged.
Route::set('prx218_module_manager_api', 'prx218/api(/<action>(/<id>))')
    ->defaults([
        'directory'  => 'Prx218',
        'controller' => 'Api',
        'action'     => 'index',
    ]);

// Canonical scanner UI and module-manager UI.
Route::set('prx218_module_manager_scanner', 'prx218_module_manager/scanner(/<action>(/<id>))')
    ->defaults(['directory' => 'Prx218', 'controller' => 'Scanner', 'action' => 'index']);
Route::set('prx218_module_manager_home', 'prx218_module_manager')
    ->defaults(['directory' => 'Prx218', 'controller' => 'Index', 'action' => 'index']);
Route::set('prx218_module_manager_admin', 'prx218_module_manager(/<controller>(/<action>(/<id>)))')
    ->defaults(['directory' => 'Prx218', 'controller' => 'Index', 'action' => 'index']);

// Legacy home alias kept for existing module-home bookmarks.
Route::set('prx218_module_manager_legacy_home', 'prx218')
    ->defaults(['controller' => 'ModuleHome', 'action' => 'index', 'module_id' => '218'])
    ->filter(Prx_Route::legacy_ui_alias('/prx218', '/prx218_module_manager', ['exact_only' => TRUE]));

// Legacy UI routes. API above is deliberately not attached to the redirect.
Route::set('prx218_module_manager_scanner_legacy', 'prx218/scanner(/<action>(/<id>))')
    ->defaults(['directory' => 'Prx218', 'controller' => 'Scanner', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx218/scanner', '/prx218_module_manager/scanner'));
Route::set('prx218_module_manager_admin_legacy', 'prx218(/<controller>(/<action>(/<id>)))')
    ->defaults(['directory' => 'Prx218', 'controller' => 'Index', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx218', '/prx218_module_manager', ['except' => ['/prx218/api']]));

/**
 * 2. Регистрация событий (Events)
 * Модуль подписывается на системные события и объявляет свои.
 */

// Смена статуса модуля любым путём (UI, API) — в аудит. Payload — ID и скаляры:
// подписчик при необходимости перечитывает модуль через сервис.
Event::listen('prx218.module.status_changed', function ($payload, $event_name, $initiator_id) {
    if (class_exists('Audit')) {
        Audit::log('module_manager', 'status_change', $payload['module_id'], [
            'from' => $payload['old_status'],
            'to'   => $payload['new_status'],
        ]);
    }
});

// Сканер нашёл новый модуль — сбрасываем кэш списка реестра.
Event::listen('prx218.scanner.module_discovered', function ($payload, $event_name, $initiator_id) {
    Kohana_Cache::instance()->delete('prx218_modules_list');
});

/**
 * 3. Дополнительные настройки
 * Можно добавить проверку на существование необходимых таблиц в режиме Development
 */
if (Kohana::$environment === Kohana::DEVELOPMENT) {
    // Логика проверки миграций или структуры БД при необходимости
}
