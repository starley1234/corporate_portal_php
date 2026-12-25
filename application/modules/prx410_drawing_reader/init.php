<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Маршруты модуля. Порядок важен: маршрут воркера первым.
 *
 * Воркер ходит по адресам из обработчика handler.py: {base}/{read_id}/file и
 * {base}/{read_id}/result, где base = /prx410_drawing_reader/worker.
 * Доступ по заголовку X-Worker-Token, не по сессии.
 */
Route::set('prx410_drawing_reader_worker', 'prx410_drawing_reader/worker/<id>/<action>', [
    'id' => '[1-9][0-9]{0,17}',
    'action' => 'file|result',
])->defaults(['directory' => 'Prx410', 'controller' => 'Worker']);

// Машинный API через prx150: Bearer-ключ, scope prx410.read, лимит и журнал — в базовом контроллере.
// Результат — отдельный маршрут, чтобы не смешивать его с JSON статуса.
Route::set('prx410_drawing_api_result', 'api/v1/drawing-reads/<id>/result', [
    'id' => '[1-9][0-9]{0,17}',
])->defaults(['directory' => 'Prx410', 'controller' => 'Api', 'action' => 'result']);
Route::set('prx410_drawing_api', 'api/v1/drawing-reads(/<id>)', [
    'id' => '[1-9][0-9]{0,17}',
])->defaults(['directory' => 'Prx410', 'controller' => 'Api', 'action' => 'read']);

// Страница модуля: /prx410_drawing_reader, /prx410_drawing_reader/view/<id>, /prx410_drawing_reader/result/<id>.
Route::set('prx410_drawing_reader', 'prx410_drawing_reader(/<action>(/<id>))', [
    'action' => '[a-z_]+',
    'id' => '[1-9][0-9]{0,17}',
])->defaults(['directory' => 'Prx410', 'controller' => 'Page', 'action' => 'index']);
