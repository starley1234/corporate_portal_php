<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Инициализация модуля prx115_semantic (эмбеддинги и семантический поиск).
 */

// --- Роуты -------------------------------------------------------------------
Route::set('prx115_api', 'prx115/api(/<action>(/<id>))')
    ->defaults([
        'controller' => 'Prx115_Api',
        'action'     => 'stats',
    ]);

// Canonical UI route under the full module slug. The separate API above is
// intentionally kept at /prx115/api/*.
Route::set('prx115_semantic_home', 'prx115_semantic(/<action>)')
    ->defaults(['controller' => 'Prx115_Page', 'action' => 'index']);

// Legacy UI alias. /prx115/api/* is matched by the API route before this one.
Route::set('prx115_page_legacy', 'prx115(/<action>)')
    ->defaults(['controller' => 'Prx115_Page', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx115', '/prx115_semantic', ['except' => ['/prx115/api']]));

// --- Очередь -------------------------------------------------------------------
// Канал semantic.index обрабатывает python-воркер (workers/, режим pg):
// получает векторы с эмбеддинг-сервера и пишет их в prx_115_vectors.
