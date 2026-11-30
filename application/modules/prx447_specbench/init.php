<?php defined('SYSPATH') or die('No direct script access.');

/**
 * prx447_specbench — маршруты.
 *
 *   /prx447_specbench/worker/health|<job_id>/<file|source|result>|<job_id>/page/<n>
 *                                       — протокол воркера (X-Worker-Token);
 *   /prx447_specbench/<action>(/<id>)   — UI (prx447.view / prx447.run);
 *   /prx447_specbench                   — прогоны + загрузка PDF.
 */
Route::set('prx447_specbench_worker_health', 'prx447_specbench/worker/health')
    ->defaults(['controller' => 'Prx447_Worker', 'action' => 'health']);
Route::set('prx447_specbench_worker_page', 'prx447_specbench/worker/<id>/page/<page>', [
    'id' => '[1-9][0-9]{0,17}', 'page' => '[1-9][0-9]{0,2}',
])->defaults(['controller' => 'Prx447_Worker', 'action' => 'page']);
Route::set('prx447_specbench_worker', 'prx447_specbench/worker/<id>/<action>', [
    'id' => '[1-9][0-9]{0,17}', 'action' => 'file|source|result',
])->defaults(['controller' => 'Prx447_Worker']);

Route::set('prx447_specbench_ui', 'prx447_specbench/<action>(/<id>)', [
    'action' => 'run|stages|stage|stage_data|page|file|delete',
    'id' => '[1-9][0-9]{0,17}',
])->defaults(['controller' => 'Prx447_Ui']);

Route::set('prx447_specbench', 'prx447_specbench')
    ->defaults(['controller' => 'Prx447_Ui', 'action' => 'index']);
