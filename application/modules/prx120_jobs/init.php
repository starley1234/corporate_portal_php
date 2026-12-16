<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Инициализация модуля prx120_jobs (очередь фоновых задач).
 */

// --- Роуты: HTTP-API очереди для python-воркеров ------------------------------
Route::set('prx120_api', 'prx120/api(/<action>(/<id>))')
    ->defaults([
        'controller' => 'Prx120_Api',
        'action'     => 'stats',
    ]);

// Канонические UI-маршруты живут под полным slug модуля.
Route::set('prx120_tasks', 'prx120_jobs/tasks(/<code>)')
    ->defaults(['controller' => 'Prx120_Tasks', 'action' => 'index']);
Route::set('prx120_usage', 'prx120_jobs/usage')
    ->defaults(['controller' => 'Prx120_Usage', 'action' => 'index']);
Route::set('prx120_budgets', 'prx120_jobs/budgets')
    ->defaults(['controller' => 'Prx120_Budgets', 'action' => 'index']);
Route::set('prx120_workers', 'prx120_jobs/workers')
    ->defaults(['controller' => 'Prx120_Workers', 'action' => 'index']);
Route::set('prx120_task', 'prx120_jobs/task(/<id>)', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx120_Task', 'action' => 'index']);
Route::set('prx120_channels', 'prx120_jobs/channels')
    ->defaults(['controller' => 'Prx120_Channels', 'action' => 'index']);
Route::set('prx120_monitor', 'prx120_jobs/monitor')
    ->defaults(['controller' => 'Prx120_Monitor', 'action' => 'index']);
Route::set('prx120_jobs_home', 'prx120_jobs')
    ->defaults(['controller' => 'Prx120_Monitor', 'action' => 'index']);

// Legacy aliases: GET/HEAD redirect permanently; mutation methods still run
// their existing actions, which return a 303 to the canonical UI URL.
Route::set('prx120_tasks_legacy', 'tasks(/<code>)')
    ->defaults(['controller' => 'Prx120_Tasks', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/tasks', '/prx120_jobs/tasks'));
Route::set('prx120_usage_legacy', 'prx120/usage')
    ->defaults(['controller' => 'Prx120_Usage', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx120/usage', '/prx120_jobs/usage'));
Route::set('prx120_budgets_legacy', 'prx120/budgets')
    ->defaults(['controller' => 'Prx120_Budgets', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx120/budgets', '/prx120_jobs/budgets'));
Route::set('prx120_workers_legacy', 'prx120/workers')
    ->defaults(['controller' => 'Prx120_Workers', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx120/workers', '/prx120_jobs/workers'));
Route::set('prx120_task_legacy', 'prx120/task(/<id>)', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx120_Task', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx120/task', '/prx120_jobs/task'));
Route::set('prx120_channels_legacy', 'prx120/channels')
    ->defaults(['controller' => 'Prx120_Channels', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx120/channels', '/prx120_jobs/channels'));
Route::set('prx120_monitor_legacy', 'prx120/monitor')
    ->defaults(['controller' => 'Prx120_Monitor', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx120/monitor', '/prx120_jobs/monitor'));

// Точка расширения для «Рабочего стола»: ядро спрашивает имя ACL монитора,
// не зная о модуле (docs/SKELETON-ADR.md Д2/Д7). Без модуля хука нет —
// блок «Монитор воркеров» на главной не показывается.
Prx_Hooks::on('nav.monitor_acl', function () {
    return 'prx120.monitor';
});
