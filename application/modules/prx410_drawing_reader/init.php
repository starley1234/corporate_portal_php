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

// Страница модуля: /prx410_drawing_reader, /prx410_drawing_reader/view/<id>, /prx410_drawing_reader/result/<id>.
Route::set('prx410_drawing_reader', 'prx410_drawing_reader(/<action>(/<id>))', [
    'action' => '[a-z_]+',
    'id' => '[1-9][0-9]{0,17}',
])->defaults(['directory' => 'Prx410', 'controller' => 'Page', 'action' => 'index']);
