<?php defined('SYSPATH') or die('No direct script access.');
Route::set('prx394_pull', 'api/v1/exchange/<action>', ['action' => 'next|ack'])
    ->defaults(['controller' => 'Prx394_Api']);
