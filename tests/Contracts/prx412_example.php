<?php
/**
 * prx412_example: контракт сервиса, ошибок, манифеста и ACL без БД и Kohana.
 *
 * Проверяет логику Service_Prx412_Example (SQL-выборки через in-memory заглушку
 * модели, проверка владения, валидация, события), наследование Prx412_Error от
 * Prx_DomainError, манифест, ACL и наличие view / AGENTS.md.
 * HTML-рендеринг и контроллеры Page/Api проверяет HTTP-смоук tests/E2e/http_smoke.py.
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
    public static function factory($code, $message = '') { return new self($message, $code); }
}
class Prx_Db {
    public static function transaction(callable $fn) { return $fn(); }
}
class Event {
    public static array $published = [];
    public static function publish(string $name, array $payload = [], ?int $initiator_id = NULL): void {
        self::$published[] = [$name, $payload, $initiator_id];
    }
}
class Model_Prx412_Example {
    public static array $rows = [];
    public static array $calls = [];
    public static int $next_id = 10;
    public static bool $force_zero_insert = FALSE;

    public static function list_recent(int $limit = 50): array {
        self::$calls[] = ['list_recent', $limit];
        return array_slice(self::$rows, 0, $limit);
    }
    public static function list_by_author(int $created_by, int $limit = 50): array {
        self::$calls[] = ['list_by_author', $created_by, $limit];
        return array_slice(array_values(array_filter(
            self::$rows,
            static fn (array $r): bool => (int) $r['created_by'] === $created_by
        )), 0, $limit);
    }
    public static function insert_one(int $created_by, string $note): int {
        self::$calls[] = ['insert_one', $created_by, $note];
        if (self::$force_zero_insert) return 0;
        $id = self::$next_id++;
        self::$rows[] = ['id' => $id, 'note' => $note, 'created_by' => $created_by, 'created_at' => '2026-12-16 10:00:00+00'];
        return $id;
    }
    public static function find(int $id): ?array {
        foreach (self::$rows as $r) {
            if ((int) $r['id'] === $id) return $r;
        }
        return NULL;
    }
    public static function delete_one(int $id): int {
        $before = count(self::$rows);
        self::$rows = array_values(array_filter(
            self::$rows,
            static fn (array $r): bool => (int) $r['id'] !== $id
        ));
        return $before - count(self::$rows);
    }
}

foreach (['Prx/Principal', 'Prx/Actor', 'Prx/Acl', 'Prx/DomainError'] as $class)
{
    require $root.'/application/classes/'.$class.'.php';
}
require $module.'/classes/Prx412/Error.php';
require $module.'/classes/Service/Prx412/Example.php';

$checks = 0;
function verify412($ok, string $what = ''): void
{
    global $checks;
    $checks++;
    if ( ! $ok) throw new RuntimeException('prx412 contract mismatch #'.$checks.($what !== '' ? ' ('.$what.')' : ''));
}

Model_Prx412_Example::$rows = [
    ['id' => 5, 'note' => 'note-7', 'created_by' => 7, 'created_at' => '2026-12-16 09:00:00+00'],
    ['id' => 6, 'note' => 'note-8', 'created_by' => 8, 'created_at' => '2026-12-16 09:05:00+00'],
];

$service = new Service_Prx412_Example;
$author = new Prx_Actor(7, ['login']);
$other = new Prx_Actor(8, ['login']);
$admin = new Prx_Actor(9, ['admin']);

// list_for: гость получает пусто без SQL; автор фильтруется в SQL; админ видит всё.
Model_Prx412_Example::$calls = [];
verify412($service->list_for(Prx_Actor::guest()) === [] && Model_Prx412_Example::$calls === [], 'guest list empty');

$author_rows = $service->list_for($author);
verify412(count($author_rows) === 1 && (int) $author_rows[0]['id'] === 5, 'author list own');
verify412(Model_Prx412_Example::$calls[0] === ['list_by_author', 7, 50], 'author SQL filter');

Model_Prx412_Example::$calls = [];
$admin_rows = $service->list_for($admin);
verify412(count($admin_rows) === 2, 'admin list all');
verify412(Model_Prx412_Example::$calls[0] === ['list_recent', 50], 'admin SQL recent');

// Ошибка модуля — наследник Prx_DomainError (Д4).
$error = new Prx412_Error('empty_note', 400);
verify412($error instanceof Prx_DomainError && $error->getCode() === 400 && $error->getMessage() === 'empty_note', 'domain error');

// add(): права, UTF-8, пустота, длина, успешная вставка + событие, защита от id = 0.
try { $service->add(Prx_Actor::guest(), 'hi'); verify412(FALSE, 'guest add denied'); }
catch (HTTP_Exception $e) { verify412($e->getCode() === 403, 'guest add 403'); }

try { $service->add($author, "\x80\x81"); verify412(FALSE, 'invalid utf8 denied'); }
catch (Prx412_Error $e) { verify412($e->getCode() === 400 && $e->getMessage() === 'invalid_utf8', 'invalid utf8 error'); }

try { $service->add($author, "  \n "); verify412(FALSE, 'empty note denied'); }
catch (Prx412_Error $e) { verify412($e->getCode() === 400 && $e->getMessage() === 'empty_note', 'empty note error'); }

try { $service->add($author, str_repeat('a', Service_Prx412_Example::MAX_NOTE_CHARS + 1)); verify412(FALSE, 'too long denied'); }
catch (Prx412_Error $e) { verify412($e->getCode() === 413 && $e->getMessage() === 'note_too_long', 'too long error'); }

Event::$published = [];
$new_id = $service->add($author, "  привет\n  мир ");
verify412($new_id === 10, 'created id');
verify412(Event::$published === [['prx412.example.created', ['example_id' => 10], 7]], 'created event');

Model_Prx412_Example::$force_zero_insert = TRUE;
Event::$published = [];
try { $service->add($author, 'ok'); verify412(FALSE, 'zero insert throws'); }
catch (RuntimeException $e) { verify412(Event::$published === [], 'no event on zero insert'); }
Model_Prx412_Example::$force_zero_insert = FALSE;

// remove(): гость — 403; нет записи / чужая запись — 404; автор и админ могут.
try { $service->remove(Prx_Actor::guest(), 5); verify412(FALSE, 'guest remove denied'); }
catch (HTTP_Exception $e) { verify412($e->getCode() === 403, 'guest remove 403'); }

foreach ([999, 5] as $missing_or_foreign)
{
    try { $service->remove($other, $missing_or_foreign); verify412(FALSE, 'expected 404'); }
    catch (HTTP_Exception $e) { verify412($e->getCode() === 404, 'remove 404 for '.$missing_or_foreign); }
}

Event::$published = [];
$service->remove($author, 5);
verify412(Model_Prx412_Example::find(5) === NULL, 'author deleted own');
verify412(Event::$published === [['prx412.example.deleted', ['example_id' => 5], 7]], 'deleted event');

$service->remove($admin, 6);
verify412(Model_Prx412_Example::find(6) === NULL, 'admin deleted any');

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
