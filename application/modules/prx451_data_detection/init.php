<?php defined('SYSPATH') or die('No direct script access.');

// Внешний машинный контракт: потребитель → ключ prx150 (scope prx451.analyze) → этот маршрут.
Route::set('prx451_data_detection_api', 'api/v1/data-detection/analyze')
    ->defaults(['controller' => 'Prx451_Api', 'action' => 'analyze']);

// Админская страница проверки: тот же сервис, но сессия и CSRF.
Route::set('prx451_data_detection', 'prx451_data_detection')
    ->defaults(['controller' => 'Prx451_Page', 'action' => 'index']);
