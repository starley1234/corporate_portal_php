<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Маршруты самопроверки. Всё под префиксом модуля: /prx413_selfcheck.
 * Запуск и сохранение набора — POST (CSRF проверяет Prx_PostGuard).
 */
Route::set('prx413_selfcheck_run_view', 'prx413_selfcheck/run/<id>', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['directory' => 'Prx413', 'controller' => 'Page', 'action' => 'view']);

Route::set('prx413_selfcheck_run', 'prx413_selfcheck/run')
    ->defaults(['directory' => 'Prx413', 'controller' => 'Page', 'action' => 'run']);

Route::set('prx413_selfcheck_settings', 'prx413_selfcheck/settings')
    ->defaults(['directory' => 'Prx413', 'controller' => 'Page', 'action' => 'settings']);

Route::set('prx413_selfcheck', 'prx413_selfcheck')
    ->defaults(['directory' => 'Prx413', 'controller' => 'Page', 'action' => 'index']);
