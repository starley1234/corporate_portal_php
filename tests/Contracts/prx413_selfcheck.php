<?php
/**
 * prx413_selfcheck: контракт реестра проверок и политики прогона без БД.
 *
 * Реестр — данные, поэтому его ошибки не ловятся типизацией: неизвестный тип
 * проверки, чужое имя модуля, дубль ключа или пустой заголовок превратили бы
 * страницу самопроверки в бесполезный «зелёный» список. Проверяем здесь.
 */
if ( ! defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');
$root = dirname(__DIR__, 2);
$module = $root.'/application/modules/prx413_selfcheck';

class Prx413ContractConfig {
    public function load($name) { return $this; }
    public function get($key) {
        global $root;
        $acl = require $root.'/application/config/acl.php';
        return $acl[$key] ?? NULL;
    }
}
class Kohana { public static $config; }
Kohana::$config = new Prx413ContractConfig;
class HTTP_Exception extends RuntimeException {
    public static function factory($code, $message) { return new self($message, $code); }
}
foreach (['Prx/Principal', 'Prx/Actor', 'Prx/Acl', 'Prx/Policy'] as $class)
{
    require $root.'/application/classes/'.$class.'.php';
}
require $module.'/classes/Service/Prx413/Probe.php';
require $module.'/classes/Policy/Prx413/Run.php';

$checks = 0;
function verify413($ok, string $what = ''): void
{
    global $checks;
    $checks++;
    if ( ! $ok) throw new RuntimeException('prx413 contract mismatch #'.$checks.($what !== '' ? ' ('.$what.')' : ''));
}

$registry = require $module.'/config/prx413_registry.php';
verify413(isset($registry['modules']) && is_array($registry['modules']), 'registry.modules');

$modules_dir = $root.'/application/modules';
$seen_modules = 0;
foreach ($registry['modules'] as $name => $entry)
{
    verify413((bool) preg_match('/^prx\d{3}_[a-z0-9_]+$/D', $name), 'module name '.$name);
    verify413(is_dir($modules_dir.'/'.$name), 'module folder '.$name);
    verify413(is_file($modules_dir.'/'.$name.'/config/prx_module.php'), 'module manifest '.$name);
    verify413(is_string($entry['title'] ?? NULL) && trim($entry['title']) !== '', 'module title '.$name);
    verify413( ! isset($entry['default']) ||  is_bool($entry['default']), 'default flag '.$name);

    $keys = [];
    foreach ((array) ($entry['checks'] ?? []) as $check)
    {
        $key = (string) ($check['key'] ?? '');
        $type = (string) ($check['type'] ?? '');
        verify413($key !== '' && ! isset($keys[$key]), 'unique check key '.$name.':'.$key);
        $keys[$key] = TRUE;
        verify413(is_string($check['title'] ?? NULL) && trim($check['title']) !== '', 'check title '.$name.':'.$key);
        verify413(in_array($type, Service_Prx413_Probe::TYPES, TRUE), 'known type '.$name.':'.$key.' = '.$type);

        if ($type === 'table')
        {
            verify413( ! empty($check['tables']) && is_array($check['tables']), 'tables list '.$name.':'.$key);
            foreach ($check['tables'] as $table)
            {
                verify413((bool) preg_match('/^prx_\d{3}_[a-z0-9_]+$/D', (string) $table), 'table name '.$table);
            }
        }
        if ($type === 'class')
        {
            verify413( ! empty($check['classes']) && is_array($check['classes']), 'classes list '.$name.':'.$key);
        }
        if ($type === 'call')
        {
            verify413(trim((string) ($check['class'] ?? '')) !== '', 'call class '.$name.':'.$key);
            verify413(trim((string) ($check['method'] ?? '')) !== '', 'call method '.$name.':'.$key);
            verify413( ! isset($check['level']) || in_array($check['level'], ['fail', 'warn'], TRUE), 'call level '.$name.':'.$key);
        }
        if ($type === 'worker')
        {
            $manifest = require $modules_dir.'/'.$name.'/config/prx_module.php';
            $channel = (string) ($check['channel'] ?? '');
            verify413(isset($manifest['worker']['channels'][$channel]), 'worker channel in manifest '.$name.':'.$channel);
            $package = (string) ($check['package'] ?? $name);
            verify413(is_dir($root.'/workers/prx_workers/handlers/'.$package), 'worker handler dir '.$package);
        }
        if ($type === 'env')
        {
            verify413( ! empty($check['vars']) && is_array($check['vars']), 'env vars '.$name.':'.$key);
        }
    }

    $seen_modules++;
}
verify413($seen_modules >= 10, 'registry covers the important modules');

// Манифест, права и страница на месте; дефолтный набор не пуст.
$manifest = require $module.'/config/prx_module.php';
verify413($manifest['id'] === 413 && $manifest['slug'] === 'prx413_selfcheck', 'manifest id/slug');
verify413($manifest['acl'] === 'prx413.view' && ($manifest['audience'] ?? '') === 'admin', 'manifest acl/audience');
$acl = require $root.'/application/config/acl.php';
foreach (['prx413.view', 'prx413.run'] as $key)
{
    verify413(isset($acl[$key]) && is_array($acl[$key]), 'acl '.$key);
}
verify413(is_file($module.'/views/prx413/index.php') && is_file($module.'/views/prx413/run.php'), 'views');
verify413(is_file($module.'/AGENTS.md'), 'AGENTS.md');
verify413(strpos((string) file_get_contents($module.'/init.php'), 'prx413_selfcheck/run') !== FALSE, 'init routes');

$defaults = array_filter(array_column($registry['modules'], 'default'));
verify413(count($defaults) > 0, 'default selection is not empty');

// Политика прогона: гость и чужой без прав не проходят, админ проходит.
$policy = new Policy_Prx413_Run;
$row = ['id' => 1, 'started_by' => 7];
verify413( ! $policy->view(Prx_Actor::guest(), $row), 'guest denied');
verify413( ! $policy->view(new Prx_Actor(8, ['login']), $row), 'other login denied');
verify413($policy->view(new Prx_Actor(9, ['admin']), $row), 'admin allowed');
verify413($policy->view(new Prx_Actor(7, ['admin']), $row), 'author admin allowed');

echo "prx413 selfcheck: $checks checks OK\n";
