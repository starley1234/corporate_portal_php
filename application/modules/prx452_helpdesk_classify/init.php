<?php defined('SYSPATH') or die('No direct script access.');

// Справочник срезов по умолчанию — раньше маршрута с {id}.
Route::set('prx452_helpdesk_slices', 'api/v1/helpdesk-classifications/default-slices')
    ->defaults(['controller' => 'Prx452_Api', 'action' => 'slices']);
Route::set('prx452_helpdesk_api', 'api/v1/helpdesk-classifications(/<id>)', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['controller' => 'Prx452_Api', 'action' => 'index']);

Route::set('prx452_worker_health', 'prx452_helpdesk_classify/worker/health')
    ->defaults(['controller' => 'Prx452_Worker', 'action' => 'health']);
Route::set('prx452_worker', 'prx452_helpdesk_classify/worker/<id>/<action>', [
    'id' => '[1-9][0-9]{0,17}', 'action' => 'input|result',
])->defaults(['controller' => 'Prx452_Worker']);

Route::set('prx452_helpdesk_classify', 'prx452_helpdesk_classify(/<id>)', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['controller' => 'Prx452_Page', 'action' => 'index']);
