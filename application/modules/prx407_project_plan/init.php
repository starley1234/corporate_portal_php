<?php defined('SYSPATH') or die('No direct script access.');

Route::set('prx407_project_plans_schema', 'api/v1/project-plans/schema/plan-v1.json')
    ->defaults(['controller' => 'Prx407_Api', 'action' => 'schema']);
Route::set('prx407_project_plans_api', 'api/v1/project-plans(/<id>(/<action>))', ['id' => '[1-9][0-9]{0,17}', 'action' => 'plan|xlsx'])
    ->defaults(['controller' => 'Prx407_Api', 'action' => 'index']);

Route::set('prx407_project_plan_worker_health', 'prx407_project_plan/worker/health')
    ->defaults(['controller' => 'Prx407_Worker', 'action' => 'health']);
Route::set('prx407_project_plan_worker', 'prx407_project_plan/worker/<id>/<action>', ['id' => '[1-9][0-9]{0,17}', 'action' => 'input|file|result'])
    ->defaults(['controller' => 'Prx407_Worker']);

Route::set('prx407_project_plan', 'prx407_project_plan(/<id>(/<action>))', ['id' => '[1-9][0-9]{0,17}', 'action' => 'status|plan|xlsx|edit|dossier|approve|retry|delete'])
    ->defaults(['controller' => 'Prx407_Page', 'action' => 'index']);
