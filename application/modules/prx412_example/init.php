<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Маршруты модуля. URL = префикс + слаг: /prx412_example.
 * Внешний машинный контракт (если бы он был) жил бы на /api/v1/… и работал
 * бы через ключи prx150, а не через сессию сотрудника.
 */

// Внутренний JSON для страницы: тот же пользователь и та же политика.
Route::set('prx412_example_api', 'prx412_example/api')
    ->defaults(['directory' => 'Prx412', 'controller' => 'Api', 'action' => 'index']);

// Удаление записи — POST-форма, а не ссылка: изменение состояния только через POST.
Route::set('prx412_example_delete', 'prx412_example/delete/<id>', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['directory' => 'Prx412', 'controller' => 'Page', 'action' => 'delete']);

Route::set('prx412_example', 'prx412_example')
    ->defaults(['directory' => 'Prx412', 'controller' => 'Page', 'action' => 'index']);
