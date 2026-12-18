<?php defined('SYSPATH') or die('No direct script access.');

// Legacy-адрес /documents: 301 на новый /prx391_documents, чтобы старые
// закладки и письма не ломались. Сам модуль живёт под префиксом + слаг.
Prx_Route::register_ui_alias('/documents', '/prx391_documents');
Route::set('prx391_documents_legacy', 'documents(/<path>)', ['path' => '[a-z0-9_/]*'])
    ->defaults(['controller' => 'Prx391_Legacy', 'action' => 'index']);

// Старый health endpoint — worker-only. Внешний клиентский API на /api/v1.
Route::set('prx391_documents_worker_health', 'prx391_documents/api(/<action>)', ['action' => '[a-z_]+'])
    ->defaults(['controller' => 'Prx391_Worker', 'action' => 'health']);

Route::set('prx391_documents_machine_api', 'api/v1/incoming-documents(/<id>)', ['id' => '[1-9][0-9]{0,17}'])
    ->defaults(['controller' => 'Prx391_Api', 'action' => 'index']);

Route::set('prx391_documents_file', 'prx391_documents/file/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx391_Documents', 'action' => 'download']);
Route::set('prx391_documents_export', 'prx391_documents/export/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx391_Documents', 'action' => 'export']);
Route::set('prx391_documents_save', 'prx391_documents/save/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx391_Documents', 'action' => 'save']);
Route::set('prx391_documents_close', 'prx391_documents/close/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx391_Documents', 'action' => 'close']);
Route::set('prx391_documents_reopen', 'prx391_documents/reopen/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx391_Documents', 'action' => 'reopen']);
Route::set('prx391_documents_progress', 'prx391_documents/progress/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx391_Documents', 'action' => 'progress']);
Route::set('prx391_documents_show', 'prx391_documents/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx391_Documents', 'action' => 'show']);
Route::set('prx391_documents', 'prx391_documents')
    ->defaults(['controller' => 'Prx391_Documents', 'action' => 'index']);
