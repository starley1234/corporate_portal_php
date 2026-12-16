<?php defined('SYSPATH') or die('No direct script access.');
Route::set('prx304_question_sets', 'api/v1/learning-question-sets(/<id>)', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['controller' => 'Prx304_Api', 'action' => 'index']);
Route::set('prx304_worker_health', 'prx304_learning/worker/health')
    ->defaults(['controller' => 'Prx304_Worker', 'action' => 'health']);
Route::set('prx304_worker', 'prx304_learning/worker/<id>/<action>', [
    'id' => '[1-9][0-9]{0,17}', 'action' => 'input|result',
])->defaults(['controller' => 'Prx304_Worker']);
Route::set('prx304_learning_home', 'prx304_learning(/<id>)', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['controller' => 'Prx304_Page', 'action' => 'index']);
