<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Инициализация модуля prx103_platform.
 *
 * CLI-инструменты (Minion): module:list, module:scaffold, dev:doctor.
 * UI-пути платформы канонически находятся под /prx103_platform; исторические
 * короткие маршруты оставлены как GET/HEAD-redirect aliases.
 */

// Внешний мониторинг: /health (жив ли сайт и БД, публично) и /health/metrics
// (Prometheus; токен PRX_METRICS_TOKEN или вход администратором) — глобальные.
Route::set('prx103_health', 'health(/<action>)', ['action' => 'metrics'])
    ->defaults(['controller' => 'Prx103_Health', 'action' => 'index']);

// Пинок обновления — машинный/агентский endpoint; его URL не меняется.
Route::set('prx100_update_kick', 'update/kick/<token>', ['token' => '[A-Za-z0-9._-]+'])
    ->defaults(['controller' => 'Prx103_Update', 'action' => 'kick']);

// Canonical UI routes.
Route::set('prx103_platform_dashboard', 'prx103_platform/dashboard')
    ->defaults(['controller' => 'Prx103_Dashboard', 'action' => 'index']);
Route::set('prx103_platform_update', 'prx103_platform/update(/<action>)')
    ->defaults(['controller' => 'Prx103_Update', 'action' => 'index']);
Route::set('prx103_platform_cleanup', 'prx103_platform/cleanup')
    ->defaults(['controller' => 'Prx103_Cleanup', 'action' => 'index']);
Route::set('prx103_platform_home', 'prx103_platform')
    ->defaults(['controller' => 'Prx103_Admin', 'action' => 'index']);
Route::set('prx103_platform_errors', 'prx103_platform/errors')
    ->defaults(['controller' => 'Prx103_Errors', 'action' => 'index']);
Route::set('prx103_platform_audit', 'prx103_platform/audit')
    ->defaults(['controller' => 'Prx103_Audit', 'action' => 'index']);
Route::set('prx103_platform_usage', 'prx103_platform/usage')
    ->defaults(['controller' => 'Prx103_Usage', 'action' => 'index']);
Route::set('prx103_platform_logs', 'prx103_platform/logs')
    ->defaults(['controller' => 'Prx103_Logs', 'action' => 'index']);
Route::set('prx103_platform_selfcheck', 'prx103_platform/selfcheck(/<action>)', ['action' => '[a-z_]+'])
    ->defaults(['controller' => 'Prx103_Selfcheck', 'action' => 'index']);

// Legacy UI aliases. POST requests retain the same actions; successful writes
// are redirected by the controller using 303. GET/HEAD never receive a 301
// that could replay a state-changing request.
Route::set('prx100_dashboard_legacy', 'dashboard')
    ->defaults(['controller' => 'Prx103_Dashboard', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/dashboard', '/prx103_platform/dashboard', ['exact_only' => TRUE]));
Route::set('prx100_update_legacy', 'prx100/update(/<action>)')
    ->defaults(['controller' => 'Prx103_Update', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx100/update', '/prx103_platform/update'));
Route::set('prx100_cleanup_legacy', 'prx100/cleanup')
    ->defaults(['controller' => 'Prx103_Cleanup', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx100/cleanup', '/prx103_platform/cleanup'));
Route::set('prx100_admin_legacy', 'admin')
    ->defaults(['controller' => 'Prx103_Admin', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/admin', '/prx103_platform', ['exact_only' => TRUE]));
Route::set('prx100_admin_index_legacy', 'admin_index')
    ->defaults(['controller' => 'Prx103_Admin', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/admin_index', '/prx103_platform', ['exact_only' => TRUE]));
Route::set('prx100_errors_legacy', 'prx100/errors')
    ->defaults(['controller' => 'Prx103_Errors', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx100/errors', '/prx103_platform/errors'));
Route::set('prx100_audit_legacy', 'prx100/audit')
    ->defaults(['controller' => 'Prx103_Audit', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx100/audit', '/prx103_platform/audit'));
Route::set('prx100_usage_legacy', 'prx100/usage')
    ->defaults(['controller' => 'Prx103_Usage', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx100/usage', '/prx103_platform/usage'));
Route::set('prx100_logs_legacy', 'prx100/logs')
    ->defaults(['controller' => 'Prx103_Logs', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx100/logs', '/prx103_platform/logs'));
Route::set('prx100_selfcheck_legacy', 'prx100/selfcheck(/<action>)', ['action' => '[a-z_]+'])
    ->defaults(['controller' => 'Prx103_Selfcheck', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx100/selfcheck', '/prx103_platform/selfcheck'));

// Хранилище фасада Audit::log() — точка ядра audit.write (ядро модуль не знает).
Prx_Hooks::on('audit.write', static fn (string $category, string $action, $object_id, array $data): int
    => Service_Prx103_Audit::write($category, $action, $object_id, $data));
