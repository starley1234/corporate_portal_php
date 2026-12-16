<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Инициализация модуля миграций (prx111_migrations).
 *
 * UI: /prx111_migrations. Машинный API /migrate_pg/api/* остаётся прежним.
 */

// Canonical module UI page.
Route::set('prx111_migrations', 'prx111_migrations')
    ->defaults([
        'controller' => 'Migrate',
        'action'     => 'index',
        'directory'  => 'Prx111',
    ]);

// Legacy UI alias. The API route below intentionally remains at its existing URL.
Route::set('prx111_migrations_legacy', 'migrate_pg')
    ->defaults([
        'controller' => 'Migrate',
        'action'     => 'index',
        'directory'  => 'Prx111',
    ])
    ->filter(Prx_Route::legacy_ui_alias('/migrate_pg', '/prx111_migrations', ['exact_only' => TRUE]));

// JSON API: path and contract unchanged.
Route::set('prx111_api', 'migrate_pg/api/<action>')
    ->defaults([
        'directory'  => 'Prx111',
        'controller' => 'Api',
        'action'     => 'status',
    ]);
