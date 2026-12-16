<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Маршруты документации архитектуры.
 *
 *   /prx101_architecture           — собранная страница (HTML)
 *   /prx101_architecture/guide     — памятка программиста
 *   /architecture/data.json        — существующий машиночитаемый API (без изменений)
 */
// Existing machine-readable endpoint: keep its URL and behavior unchanged.
Route::set('prx101_architecture_data', 'architecture/data.json')
    ->defaults([
        'directory'  => 'Prx101',
        'controller' => 'Architecture',
        'action'     => 'data',
    ]);

// Canonical UI pages under the module slug.
Route::set('prx101_architecture_guide', 'prx101_architecture/guide')
    ->defaults(['directory' => 'Prx101', 'controller' => 'Architecture', 'action' => 'guide']);
Route::set('prx101_architecture', 'prx101_architecture')
    ->defaults(['directory' => 'Prx101', 'controller' => 'Architecture', 'action' => 'index']);

// Legacy UI aliases. The API endpoint above is not attached to these filters.
Route::set('prx101_architecture_guide_legacy', 'architecture/guide')
    ->defaults(['directory' => 'Prx101', 'controller' => 'Architecture', 'action' => 'guide'])
    ->filter(Prx_Route::legacy_ui_alias('/architecture/guide', '/prx101_architecture/guide'));
Route::set('prx101_architecture_legacy', 'architecture')
    ->defaults(['directory' => 'Prx101', 'controller' => 'Architecture', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/architecture', '/prx101_architecture', ['exact_only' => TRUE]));
