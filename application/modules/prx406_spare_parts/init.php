<?php defined('SYSPATH') or die('No direct script access.');

Route::set('prx406_spare_parts_api', 'api/v1/spare-parts-requests(/<id>)', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['controller' => 'Prx406_Api', 'action' => 'index']);

Route::set('prx406_spare_parts_worker_health', 'prx406_spare_parts/worker/health')
    ->defaults(['controller' => 'Prx406_Worker', 'action' => 'health']);
Route::set('prx406_spare_parts_worker', 'prx406_spare_parts/worker/<id>/<action>', [
    'id' => '[1-9][0-9]{0,17}', 'action' => 'input|result',
])->defaults(['controller' => 'Prx406_Worker']);

Route::set('prx406_spare_parts_status', 'prx406_spare_parts/status/<id>', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['controller' => 'Prx406_Page', 'action' => 'status']);
Route::set('prx406_spare_parts_settings', 'prx406_spare_parts/settings')
    ->defaults(['controller' => 'Prx406_Page', 'action' => 'settings']);
Route::set('prx406_spare_parts', 'prx406_spare_parts(/<id>)', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['controller' => 'Prx406_Page', 'action' => 'index']);
