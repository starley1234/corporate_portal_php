<?php defined('SYSPATH') or die('No direct script access.');

// The module API is a separate contract and is intentionally unchanged.
Route::set('prx392_analysis_api_input', 'prx392/api/input/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx392_Api', 'action' => 'input']);
Route::set('prx392_analysis_api_result', 'prx392/api/result/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx392_Api', 'action' => 'result']);
Route::set('prx392_analysis_api', 'prx392/api(/<action>)', ['action' => '[a-z_]+'])
    ->defaults(['controller' => 'Prx392_Api', 'action' => 'health']);

// Canonical UI routes under /prx392_analysis.
Route::set('prx392_analysis_run', 'prx392_analysis/run/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx392_Analysis', 'action' => 'run']);
Route::set('prx392_analysis_accept', 'prx392_analysis/accept/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx392_Analysis', 'action' => 'accept']);
Route::set('prx392_analysis_reject', 'prx392_analysis/reject/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx392_Analysis', 'action' => 'reject']);
Route::set('prx392_analysis_home', 'prx392_analysis')
    ->defaults(['controller' => 'Prx392_Analysis', 'action' => 'index']);

// Legacy UI aliases.
Route::set('prx392_analysis_run_legacy', 'analysis/run/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx392_Analysis', 'action' => 'run'])
    ->filter(Prx_Route::legacy_ui_alias('/analysis/run', '/prx392_analysis/run'));
Route::set('prx392_analysis_accept_legacy', 'analysis/accept/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx392_Analysis', 'action' => 'accept'])
    ->filter(Prx_Route::legacy_ui_alias('/analysis/accept', '/prx392_analysis/accept'));
Route::set('prx392_analysis_reject_legacy', 'analysis/reject/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx392_Analysis', 'action' => 'reject'])
    ->filter(Prx_Route::legacy_ui_alias('/analysis/reject', '/prx392_analysis/reject'));
Route::set('prx392_analysis_legacy', 'analysis')
    ->defaults(['controller' => 'Prx392_Analysis', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/analysis', '/prx392_analysis', ['exact_only' => TRUE]));
