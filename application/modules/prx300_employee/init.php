<?php defined('SYSPATH') or die('No direct script access.');

// API contracts stay at /employee/api/* and are registered before UI paths.
Route::set('prx300_employee_api_colleague', 'employee/api/colleague/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx300_Api', 'action' => 'colleague']);
Route::set('prx300_employee_api', 'employee/api(/<action>)', ['action' => '[a-z_]+'])
    ->defaults(['controller' => 'Prx300_Api', 'action' => 'me']);

// Canonical UI routes under /prx300_employee.
Route::set('prx300_employee_directory', 'prx300_employee/directory')
    ->defaults(['controller' => 'Prx300_Profile', 'action' => 'directory']);
Route::set('prx300_employee_colleague', 'prx300_employee/colleague/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx300_Profile', 'action' => 'colleague']);
Route::set('prx300_employee', 'prx300_employee')
    ->defaults(['controller' => 'Prx300_Profile', 'action' => 'index']);
Route::set('prx300_employee_admin', 'prx300_employee/admin(/<action>(/<id>))', [
        'action' => '[a-z_]+',
        'id' => '\\d+',
    ])
    ->defaults(['controller' => 'Prx300_Admin', 'action' => 'index']);

// Legacy UI aliases. API routes above are deliberately not redirected or moved.
Route::set('prx300_employee_directory_legacy', 'employee/directory')
    ->defaults(['controller' => 'Prx300_Profile', 'action' => 'directory'])
    ->filter(Prx_Route::legacy_ui_alias('/employee/directory', '/prx300_employee/directory'));
Route::set('prx300_employee_colleague_legacy', 'employee/colleague/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx300_Profile', 'action' => 'colleague'])
    ->filter(Prx_Route::legacy_ui_alias('/employee/colleague', '/prx300_employee/colleague'));
Route::set('prx300_employee_legacy', 'employee')
    ->defaults(['controller' => 'Prx300_Profile', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/employee', '/prx300_employee', ['exact_only' => TRUE]));
Route::set('prx300_employee_admin_legacy', 'prx300/admin(/<action>(/<id>))', [
        'action' => '[a-z_]+',
        'id' => '\\d+',
    ])
    ->defaults(['controller' => 'Prx300_Admin', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx300/admin', '/prx300_employee/admin'));

// Оргконтекст для Prx_Actor: база страницы о prx300 не знает, спрашивает точку
// расширения (docs/SKELETON-ADR.md Д2). Без модуля оргконтекст пуст.
Prx_Hooks::on('actor.org', function ($user_id) {
    return (array) Service_Prx300_Directory::context_for_user($user_id);
});
