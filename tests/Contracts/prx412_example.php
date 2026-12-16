<?php
/**
 * prx412_example: политика записи и контракт модуля без БД и Kohana.
 *
 * Проверяется то, что чаще всего ломается при копировании образца:
 * гость не проходит, чужая запись закрыта, автор и админ видят свою,
 * права объявлены в acl.php, манифест и view на месте.
 */
if ( ! defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');
$root = dirname(__DIR__, 2);
$module = $root.'/application/modules/prx412_example';

class Prx412ContractConfig {
    public function load($name) { return $this; }
    public function get($key) {
        global $root;
        $acl = require $root.'/application/config/acl.php';
        return $acl[$key] ?? NULL;
    }
}
class Kohana { public static $config; }
Kohana::$config = new Prx412ContractConfig;
class HTTP_Exception extends RuntimeException {
    public static function factory($code, $message) { return new self($message, $code); }
}
foreach (['Prx/Principal', 'Prx/Actor', 'Prx/Acl', 'Prx/Policy'] as $class)
{
    require $root.'/application/classes/'.$class.'.php';
}
require $module.'/classes/Policy/Prx412/Example.php';
require $module.'/classes/Prx412/Error.php';

$checks = 0;
function verify412($ok, string $what = ''): void
{
    global $checks;
    $checks++;
    if ( ! $ok) throw new RuntimeException('prx412 contract mismatch #'.$checks.($what !== '' ? ' ('.$what.')' : ''));
}

$policy = new Policy_Prx412_Example;
$row = ['id' => 5, 'created_by' => 7];

// Гость и чужой сотрудник не проходят; автор и админ проходят.
verify412( ! $policy->view(Prx_Actor::guest(), $row), 'guest denied');
verify412( ! $policy->edit(Prx_Actor::guest(), $row), 'guest cannot edit');
verify412( ! $policy->delete(Prx_Actor::guest(), $row), 'guest cannot delete');
$other = new Prx_Actor(8, ['login']);
$author = new Prx_Actor(7, ['login']);
$admin = new Prx_Actor(9, ['admin']);
verify412( ! $policy->view($other, $row), 'other user denied');
verify412($policy->view($author, $row), 'author allowed');
verify412($policy->delete($author, $row), 'author may delete own');
verify412($policy->view($admin, $row) && $policy->delete($admin, $row), 'admin allowed');
verify412( ! $policy->view($author, ['id' => 6, 'created_by' => 8]), 'author cannot see other row');

// require*(): нет права на модуль — 403, чужая запись — 404.
foreach ([[Prx_Actor::guest(), 403], [$other, 404]] as [$actor, $code])
{
    try { $policy->requireView($actor, $row); verify412(FALSE, 'expected deny'); }
    catch (HTTP_Exception $e) { verify412($e->getCode() === $code, 'requireView '.$code); }
}
$policy->requireView($author, $row);
verify412(TRUE, 'author requireView');

// Ошибка модуля несёт HTTP-код и текст, а не 500.
$error = new Prx412_Error('Заметка не может быть пустой', 400);
verify412($error->getCode() === 400 && $error->getMessage() !== '', 'module error');

// Манифест: id/slug совпадают с папкой, права объявлены.
$manifest = require $module.'/config/prx_module.php';
verify412($manifest['id'] === 412 && $manifest['slug'] === 'prx412_example', 'manifest id/slug');
verify412(($manifest['href'] ?? '') === '/prx412_example', 'manifest href');
$acl = require $root.'/application/config/acl.php';
foreach (['prx412.view', 'prx412.manage'] as $key)
{
    verify412(isset($acl[$key]) && is_array($acl[$key]), 'acl '.$key);
}
verify412($manifest['acl'] === 'prx412.view', 'manifest acl');

// Страница и памятка на месте: без них модуль не объясняет сам себя.
verify412(is_file($module.'/views/prx412/index.php'), 'view');
verify412(is_file($module.'/AGENTS.md'), 'AGENTS.md');

echo "prx412 example: $checks checks OK\n";
