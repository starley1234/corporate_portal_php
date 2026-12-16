<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Маршруты модуля. URL = префикс + слаг: /prx412_example.
 *
 * Два общих маршрута вместо отдельного Route::set() на каждую страницу/действие:
 * новые action_* в Page или Api начинают работать без правки init.php.
 * Внешний машинный контракт (если бы он был) стал бы третьим маршрутом
 * на /api/v1/… с ключами prx150.
 */

// Внутренний JSON API: /prx412_example/api, /prx412_example/api/<action>(/<id>).
Route::set('prx412_example_api', 'prx412_example/api(/<action>(/<id>))', [
    'action' => '[a-z_]+',
    'id' => '[1-9][0-9]{0,17}',
])->defaults(['directory' => 'Prx412', 'controller' => 'Api', 'action' => 'index']);

// Общий маршрут модуля: /prx412_example, /prx412_example/delete/<id>.
Route::set('prx412_example', 'prx412_example(/<action>(/<id>))', [
    'action' => '[a-z_]+',
    'id' => '[1-9][0-9]{0,17}',
])->defaults(['directory' => 'Prx412', 'controller' => 'Page', 'action' => 'index']);
