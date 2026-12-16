<?php
/**
 * Канонические UI-пути против реестра маршрутов.
 *
 * E2E-смок (tests/E2e/http_smoke.py) ходит по каноническим адресам и ждёт
 * 301 от legacy-путей. Здесь тот же bootstrap, что в production: модули
 * регистрируют маршруты, и каждый адрес из смока обязан либо совпасть с
 * маршрутом и остаться на месте (страница рендерится), либо получить
 * Prx_CanonicalRedirect с точно ожидаемым каноническим URI. legacy-POST и
 * API-префиксы обязаны остаться на прежних обработчиках.
 */
// WASM-SAPI считает вывод отправленным уже при первом байте; буфер держит
// заголовки «не отправленными», пока bootstrap ставит session-настройки.
ob_start();
// Kohana::init требует рабочие runtime-каталоги; в чистой песочнице их ещё нет.
$root = dirname(__DIR__, 2);
foreach (['cache', 'logs', 'sessions'] as $runtime_dir)
{
    if ( ! is_dir($root.'/application/'.$runtime_dir))
    {
        mkdir($root.'/application/'.$runtime_dir, 0777, TRUE);
    }
}
require $root.'/tests/bootstrap.php';

$checks = 0;
function canonical_check($name, $ok, $detail = '')
{
    global $checks;
    $checks++;
    if ( ! $ok)
    {
        throw new RuntimeException($name.($detail !== '' ? ' — '.$detail : ''));
    }
}

/** @return array|null параметры первого совпавшего маршрута */
function matched_params($uri, $method = 'GET')
{
    $request = new Request($uri);
    $request->method($method);
    $hit = Request::process($request);
    return $hit === NULL ? NULL : $hit['params'];
}

function controller_of(array $params): string
{
    $directory = isset($params['directory']) && $params['directory'] !== '' ? $params['directory'].'_' : '';
    return $directory.(string) ($params['controller'] ?? '');
}

// 1. Страницы из E2E-смока: маршрут есть и не уходит в legacy-редирект
//    (иначе список страниц в смоке устарел либо алиас зациклен).
$pages = [
    '/', '/prx110_catalog', '/prx103_platform/dashboard', '/prx103_platform',
    '/prx595_useradmin/admin', '/prx599_account', '/prx597_notifications',
    '/prx597_notifications/admin', '/prx560_knowledge', '/prx115_semantic',
    '/prx120_jobs/tasks', '/prx120_jobs/monitor', '/prx395_document_extract',
    '/prx120_jobs/workers', '/prx400_specflow/quality', '/prx120_jobs/channels',
    '/prx120_jobs/usage', '/health/metrics', '/prx111_migrations', '/llm_admin',
    '/prx218_module_manager', '/prx103_platform/errors', '/prx103_platform/logs',
    '/prx103_platform/audit', '/prx101_architecture', '/prx101_architecture/guide',
    '/prx412_example', '/prx413_selfcheck',
    '/prx208_events', '/prx208_events/list_events', '/prx300_employee',
    '/prx300_employee/directory', '/prx300_employee/admin',
    '/prx300_employee/admin/employees', '/prx300_employee/admin/employee/0',
    '/prx300_employee/admin/import', '/prx300_employee/admin/import_template',
    '/prx112_portal_plan', '/prx112_portal_plan/approve', '/prx212_file_storage',
    '/prx212_file_storage/upload', '/prx212_file_storage/settings',
    '/prx218_module_manager/scanner', '/prx113_favorites',
    '/prx390_intake', '/prx391_documents', '/prx392_analysis', '/prx393_workflow',
    '/prx406_spare_parts', '/prx406_spare_parts/settings',
];
foreach ($pages as $uri)
{
    $params = matched_params($uri);
    canonical_check("страница $uri не имеет маршрута", $params !== NULL);
    canonical_check("страница $uri уходит в legacy-редирект",
        controller_of($params) !== 'Prx_CanonicalRedirect', controller_of($params));
}

// 2. Legacy UI-пути: GET должен стать 301 на точно ожидаемый канонический URI.
$redirects = [
    '/portal-plan' => '/prx112_portal_plan',
    '/portal-plan/approve' => '/prx112_portal_plan/approve',
    '/services' => '/prx110_catalog',
    '/services/menu/add' => '/prx110_catalog/menu/add',
    '/employee' => '/prx300_employee',
    '/employee/directory' => '/prx300_employee/directory',
    '/employee/colleague/2' => '/prx300_employee/colleague/2',
    '/prx300/admin' => '/prx300_employee/admin',
    '/prx300/admin/employees' => '/prx300_employee/admin/employees',
    '/prx300/admin/employee/0' => '/prx300_employee/admin/employee/0',
    '/dashboard' => '/prx103_platform/dashboard',
    '/admin' => '/prx103_platform',
    '/admin_index' => '/prx103_platform',
    '/prx100/errors' => '/prx103_platform/errors',
    '/prx100/logs' => '/prx103_platform/logs',
    '/prx100/audit' => '/prx103_platform/audit',
    '/prx100/usage' => '/prx103_platform/usage',
    '/prx100/update' => '/prx103_platform/update',
    '/prx100/cleanup' => '/prx103_platform/cleanup',
    '/prx100/selfcheck' => '/prx103_platform/selfcheck',
    '/architecture' => '/prx101_architecture',
    '/architecture/guide' => '/prx101_architecture/guide',
    '/account/security' => '/prx599_account',
    '/prx595/admin' => '/prx595_useradmin/admin',
    '/prx595/admin/roles' => '/prx595_useradmin/admin/roles',
    '/prx597' => '/prx597_notifications',
    '/prx597/admin' => '/prx597_notifications/admin',
    '/prx560' => '/prx560_knowledge',
    '/prx115' => '/prx115_semantic',
    '/tasks' => '/prx120_jobs/tasks',
    '/prx120/monitor' => '/prx120_jobs/monitor',
    '/prx120/workers' => '/prx120_jobs/workers',
    '/prx120/channels' => '/prx120_jobs/channels',
    '/prx120/usage' => '/prx120_jobs/usage',
    '/prx120/budgets' => '/prx120_jobs/budgets',
    '/prx120/task' => '/prx120_jobs/task',
    '/migrate_pg' => '/prx111_migrations',
    '/favorites' => '/prx113_favorites',
    '/favorites/save' => '/prx113_favorites/save',
    '/prx212' => '/prx212_file_storage',
    '/prx212_storage' => '/prx212_file_storage',
    '/prx218' => '/prx218_module_manager',
    '/prx218/scanner' => '/prx218_module_manager/scanner',
    '/inbox' => '/prx390_intake',
    '/inbox/scan' => '/prx390_intake/scan',
    '/inbox/upload' => '/prx390_intake/upload',
    '/inbox/retry/123' => '/prx390_intake/retry/123',
    '/analysis' => '/prx392_analysis',
    '/analysis/run/123' => '/prx392_analysis/run/123',
    '/analysis/accept/123' => '/prx392_analysis/accept/123',
    '/analysis/reject/123' => '/prx392_analysis/reject/123',
    '/sla' => '/prx393_workflow',
    '/sla/route/123' => '/prx393_workflow/route/123',
    '/sla/recalc' => '/prx393_workflow/recalc',
];
foreach ($redirects as $legacy => $canonical)
{
    $params = matched_params($legacy);
    canonical_check("legacy $legacy не имеет маршрута", $params !== NULL);
    canonical_check("legacy $legacy не редиректит",
        controller_of($params) === 'Prx_CanonicalRedirect', controller_of($params));
    canonical_check("legacy $legacy → $canonical",
        ($params['canonical_uri'] ?? NULL) === $canonical,
        (string) ($params['canonical_uri'] ?? 'NULL'));

    // Сама цель редиректа должна быть живым маршрутом и не редиректить дальше.
    $target = matched_params($canonical);
    canonical_check("цель $canonical не имеет маршрута", $target !== NULL);
    canonical_check("цель $canonical уходит в редирект",
        controller_of($target) !== 'Prx_CanonicalRedirect', controller_of($target));
}

// 3. legacy-POST остаётся на прежнем обработчике: фильтр перехватывает
//    только GET/HEAD, успешный POST отвечает 303 уже в контроллере.
$post_keeps = [
    '/portal-plan/approve' => ['directory' => 'Prx112', 'controller' => 'Plan', 'action' => 'approve'],
    '/inbox/upload' => ['controller' => 'Prx390_Inbox', 'action' => 'upload'],
];
foreach ($post_keeps as $uri => $expect)
{
    $params = matched_params($uri, 'POST');
    canonical_check("POST $uri не имеет маршрута", $params !== NULL);
    canonical_check("POST $uri уходит в редирект",
        controller_of($params) !== 'Prx_CanonicalRedirect', controller_of($params));
    foreach ($expect as $key => $value)
    {
        canonical_check("POST $uri: $key = $value",
            ($params[$key] ?? NULL) === $value, (string) ($params[$key] ?? 'NULL'));
    }
}

// 4. API и machine-пути не перехватываются UI-алиасами.
$api_keeps = [
    '/prx115/api/search', '/prx218/api/modules', '/prx597/api/unread',
    '/employee/api/me', '/prx110/api/favorites', '/prx390/api/health',
    '/api/v1/incoming-documents', '/api/v1/incoming-documents/17',
    '/api/v1/spare-parts-requests', '/api/v1/spare-parts-requests/17',
    '/prx406_spare_parts/worker/17/input', '/prx406_spare_parts/worker/17/result',
    '/prx406_spare_parts/worker/health', '/prx406_spare_parts/status/17',
];
foreach ($api_keeps as $uri)
{
    $params = matched_params($uri);
    canonical_check("API $uri не имеет маршрута", $params !== NULL);
    canonical_check("API $uri уходит в UI-редирект",
        controller_of($params) !== 'Prx_CanonicalRedirect', controller_of($params));
}

// 5. Старые короткие адреса документооборота редиректит выделенный
//    legacy-контроллер (301), а не Prx_CanonicalRedirect.
$dedicated = ['/documents' => 'Prx391_Legacy', '/document-extract' => 'Prx395_Legacy'];
foreach ($dedicated as $uri => $controller)
{
    $params = matched_params($uri);
    canonical_check("legacy $uri не имеет маршрута", $params !== NULL);
    canonical_check("legacy $uri ведёт на $controller",
        controller_of($params) === $controller, controller_of($params));
}

echo "canonical routes: $checks checks OK\n";
