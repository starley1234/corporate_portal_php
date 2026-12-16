<?php
if (!defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');

class Route {}
class Request
{
    private $path;
    private $verb;

    public function __construct($path, $verb = 'GET')
    {
        $this->path = $path;
        $this->verb = $verb;
    }

    public function uri() { return $this->path; }
    public function method() { return $this->verb; }
}

require dirname(__DIR__, 2).'/application/classes/Prx/Route.php';

$checks = 0;
function route_alias_check($name, $actual, $expected)
{
    global $checks;
    $checks++;
    if ($actual !== $expected)
    {
        throw new RuntimeException($name.': expected '.var_export($expected, TRUE).' got '.var_export($actual, TRUE));
    }
}

$original = ['controller' => 'Prx120_Tasks', 'action' => 'index', 'directory' => 'Prx120'];
$alias = Prx_Route::legacy_ui_alias('/legacy-tasks', '/prx120_jobs/tasks');
$get = $alias(new Route, $original, new Request('/legacy-tasks/job123'));
route_alias_check('GET becomes canonical redirect', $get['controller'], 'Prx_CanonicalRedirect');
route_alias_check('redirect retains route suffix', $get['canonical_uri'], '/prx120_jobs/tasks/job123');
route_alias_check('redirect does not retain legacy directory', isset($get['directory']), FALSE);
route_alias_check('POST keeps the original route params', $alias(new Route, $original, new Request('/legacy-tasks/job123', 'POST')), $original);

$api_params = ['controller' => 'Prx115_Page', 'action' => 'index'];
$api_alias = Prx_Route::legacy_ui_alias('/legacy-prx', '/prx115_semantic', [
    'except' => ['/legacy-prx/api'],
]);
route_alias_check('API exception remains on the original route',
    $api_alias(new Route, $api_params, new Request('/legacy-prx/api/search')),
    $api_params);

$exact_params = ['controller' => 'Prx103_Platform', 'action' => 'index'];
$exact_alias = Prx_Route::legacy_ui_alias('/old-home', '/prx103_platform', ['exact_only' => TRUE]);
route_alias_check('exact-only alias does not redirect a child route',
    $exact_alias(new Route, $exact_params, new Request('/old-home/child')),
    $exact_params);
route_alias_check('exact-only alias redirects the exact path',
    $exact_alias(new Route, $exact_params, new Request('/old-home'))['canonical_uri'],
    '/prx103_platform');

Prx_Route::register_ui_alias('/services', '/prx110_catalog');
Prx_Route::register_ui_alias('/services/menu/add', '/prx110_catalog/menu/add');
route_alias_check('longest registered prefix wins and keeps query/fragment',
    Prx_Route::canonical_ui_href('/services/menu/add?from=menu#form'),
    '/prx110_catalog/menu/add?from=menu#form');
Prx_Route::register_ui_alias('/prx115', '/prx115_semantic', ['except' => ['/prx115/api']]);
route_alias_check('API href is not normalized as UI',
    Prx_Route::canonical_ui_href('/prx115/api/search?q=policy'),
    '/prx115/api/search?q=policy');
route_alias_check('external link is unchanged',
    Prx_Route::canonical_ui_href('https://example.test/services'),
    'https://example.test/services');
$malformed = "/bad\r\nLocation: evil";
route_alias_check('malformed header input is preserved for caller rejection',
    Prx_Route::canonical_ui_href($malformed),
    $malformed);

echo "PRX route aliases: $checks checks OK\n";
