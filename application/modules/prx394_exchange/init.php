<?php defined('SYSPATH') or die('No direct script access.');
Route::set('prx394_pull', 'api/v1/exchange/<action>', ['action' => 'next|ack|check'])
    ->defaults(['controller' => 'Prx394_Api']);
Route::set('prx394_monitor', 'prx394_exchange(/<action>)', ['action'=>'retry|original'])
    ->defaults(['controller'=>'Prx394_Monitor', 'action'=>'index']);
