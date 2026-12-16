<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Исполнение одной проверки модуля.
 *
 * Проверка — это массив из реестра (`config/prx413_registry.php`):
 *
 *   ['key' => 'tables', 'title' => 'Таблицы очереди', 'type' => 'table',
 *    'tables' => ['prx_120_jobs']]
 *
 * Результат — всегда ['status' => ok|warn|fail, 'message' => строка].
 * Любое исключение внутри проверки (нет класса, нет БД, шлюз не отвечает)
 * становится `fail` с короткой причиной: страница самопроверки не должна
 * падать из-за того, что проверяемый модуль сломан — иначе смысл теряется.
 *
 * Проверки только читают: SELECT, class_exists, чтение конфигов и безопасные
 * методы вроде `stats()`/`summary()`. Ни одна из них не пишет данные модулей.
 */
class Service_Prx413_Probe
{
    /** Типы проверок; неизвестный тип — это ошибка реестра, а не «пропустить». */
    public const TYPES = ['manifest', 'route', 'acl', 'table', 'class', 'call', 'worker', 'env'];

    /** Общие проверки для каждого подключённого модуля. */
    public static function generic_checks(string $module, array $manifest): array
    {
        $checks = [['key' => 'manifest', 'title' => 'Манифест модуля читается', 'type' => 'manifest']];

        if (trim((string) ($manifest['href'] ?? '')) !== '')
        {
            $checks[] = ['key' => 'route', 'title' => 'Страница отвечает маршрутом', 'type' => 'route'];
        }

        if (trim((string) ($manifest['acl'] ?? '')) !== '')
        {
            $checks[] = ['key' => 'acl', 'title' => 'Права объявлены в ACL', 'type' => 'acl'];
        }

        return $checks;
    }

    /** Выполнить проверку; исключения превращаются в результат, а не в 500. */
    public static function run(array $check, string $module, array $manifest): array
    {
        try
        {
            return match ((string) ($check['type'] ?? ''))
            {
                'manifest' => self::_manifest($module, $manifest),
                'route'    => self::_route($manifest),
                'acl'      => self::_acl($manifest),
                'table'    => self::_tables($check),
                'class'    => self::_classes($check),
                'call'     => self::_call($check),
                'worker'   => self::_worker($check, $module, $manifest),
                'env'      => self::_env($check),
                default    => self::_result('fail', 'неизвестный тип проверки: '.(string) ($check['type'] ?? '')),
            };
        }
        catch (Throwable $e)
        {
            return self::_result('fail', get_class($e).': '.mb_substr($e->getMessage(), 0, 200));
        }
    }

    /** @return array{status: string, message: string} */
    protected static function _result(string $status, string $message): array
    {
        return ['status' => $status, 'message' => $message];
    }

    /** Манифест: файл читается, id и slug совпадают с папкой, статус известен. */
    protected static function _manifest(string $module, array $manifest): array
    {
        $path = APPPATH.'modules/'.$module.'/config/prx_module.php';
        if ( ! is_file($path))
        {
            return self::_result('fail', 'нет файла config/prx_module.php');
        }

        $data = require $path;
        if ( ! is_array($data) OR $data === [])
        {
            return self::_result('fail', 'манифест не возвращает массив');
        }

        if (($data['slug'] ?? NULL) !== $module)
        {
            return self::_result('fail', 'slug манифеста не совпадает с папкой: '.$module);
        }

        $statuses = ['draft', 'beta', 'stable', 'deprecated'];
        $status = (string) ($data['status'] ?? ($manifest['status'] ?? ''));
        if ($status !== '' AND ! in_array($status, $statuses, TRUE))
        {
            return self::_result('fail', 'неизвестный status: '.$status);
        }

        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0)
        {
            return self::_result('fail', 'в манифесте нет числового id');
        }

        $title = (string) ($data['title'] ?? $module);

        return self::_result('ok', 'id '.$id.', status '.($status !== '' ? $status : 'platform').' — '.$title);
    }

    /** Маршрут страницы: есть хотя бы один зарегистрированный Route, чей шаблон её покрывает. */
    protected static function _route(array $manifest): array
    {
        $href = (string) ($manifest['href'] ?? '');
        if ($href === '')
        {
            return self::_result('fail', 'в манифесте нет href');
        }

        $request = Request::factory($href);

        foreach (Route::all() as $route)
        {
            try
            {
                if ($route->matches($request))
                {
                    return self::_result('ok', 'маршрут для '.$href.' зарегистрирован');
                }
            }
            catch (Throwable $e)
            {
                // Один кривой маршрут не мешает проверить остальные.
            }
        }

        return self::_result('fail', 'нет маршрута для '.$href.' — страница отдаст 404');
    }

    /** ACL: ключ права объявлен, и в нём есть хотя бы одна роль. */
    protected static function _acl(array $manifest): array
    {
        $key = (string) ($manifest['acl'] ?? '');
        $config = Kohana::$config->load('acl');
        $roles = $config ? $config->get($key) : NULL;

        if ( ! is_array($roles) OR $roles === [])
        {
            return self::_result('fail', 'право '.$key.' не объявлено в application/config/acl.php');
        }

        return self::_result('ok', 'право '.$key.' → '.implode(', ', array_map('strval', $roles)));
    }

    /** Таблицы модуля существуют в текущей БД. */
    protected static function _tables(array $check): array
    {
        $tables = array_values(array_filter(array_map('strval', (array) ($check['tables'] ?? []))));
        if ($tables === [])
        {
            return self::_result('fail', 'в реестре не указаны таблицы');
        }

        $missing = [];
        foreach ($tables as $table)
        {
            if ( ! preg_match('/^[a-z][a-z0-9_]*$/D', $table))
            {
                $missing[] = $table.' (неверное имя)';
                continue;
            }

            $row = Prx_Db::one('SELECT to_regclass(:name) AS found', [':name' => 'public.'.$table]);
            if ( ! $row OR ($row['found'] ?? NULL) === NULL)
            {
                $missing[] = $table;
            }
        }

        if ($missing)
        {
            return self::_result('fail', 'нет таблиц: '.implode(', ', $missing).' — нужна миграция');
        }

        return self::_result('ok', count($tables).' таблиц(ы) на месте');
    }

    /** Классы модуля загружаются автозагрузкой (файл на месте и подключён). */
    protected static function _classes(array $check): array
    {
        $classes = array_values(array_filter(array_map('strval', (array) ($check['classes'] ?? []))));
        if ($classes === [])
        {
            return self::_result('fail', 'в реестре не указаны классы');
        }

        $missing = [];
        foreach ($classes as $class)
        {
            if ( ! class_exists($class) AND ! interface_exists($class))
            {
                $missing[] = $class;
            }
        }

        if ($missing)
        {
            return self::_result('fail', 'не загружаются: '.implode(', ', $missing));
        }

        return self::_result('ok', 'загружаются: '.implode(', ', $classes));
    }

    /** Безопасный вызов метода сервиса: проверяет, что модуль реально работает. */
    protected static function _call(array $check): array
    {
        $class = (string) ($check['class'] ?? '');
        $method = (string) ($check['method'] ?? '');

        if ( ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $class) OR ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $method))
        {
            return self::_result('fail', 'в реестре неверные class/method');
        }
        if ( ! class_exists($class))
        {
            return self::_result('fail', 'класс '.$class.' не загружается');
        }
        if ( ! method_exists($class, $method))
        {
            return self::_result('fail', 'у '.$class.' нет метода '.$method);
        }

        $result = ! empty($check['singleton'])
            ? $class::instance()->$method()
            : $class::$method();

        $level = ($check['level'] ?? '') === 'warn' ? 'warn' : 'fail';
        foreach ((array) ($check['must'] ?? []) as $field => $expected)
        {
            $actual = is_array($result) ? ($result[$field] ?? NULL) : NULL;
            $ok = $expected === TRUE ? (bool) $actual : ($actual === $expected);
            if ( ! $ok)
            {
                return self::_result($level, $class.'::'.$method.'() не подтвердил «'.$field.'»');
            }
        }

        $message = $class.'::'.$method.'() отработал';
        if (is_array($result))
        {
            $message .= ', полей в ответе: '.count($result);
        }

        return self::_result('ok', $message);
    }

    /** Канал воркера: объявлен в манифесте, обработчик лежит на диске, токен задан. */
    protected static function _worker(array $check, string $module, array $manifest): array
    {
        $channel = (string) ($check['channel'] ?? '');
        $package = (string) ($check['package'] ?? $module);

        if ($channel === '' OR ! preg_match('/^[a-z][a-z0-9_.]*$/D', $channel))
        {
            return self::_result('fail', 'в реестре неверный канал воркера');
        }
        if ( ! isset($manifest['worker']['channels'][$channel]))
        {
            return self::_result('fail', 'канал '.$channel.' не объявлен в манифесте модуля');
        }

        $dir = rtrim(dirname(APPPATH), '/').'/workers/prx_workers/handlers/'.$package;
        if ( ! is_dir($dir))
        {
            return self::_result('fail', 'нет каталога обработчика workers/prx_workers/handlers/'.$package);
        }

        $files = glob($dir.'/*.py') ?: [];
        if ($files === [])
        {
            return self::_result('fail', 'в каталоге обработчика нет python-файлов');
        }

        $note = trim((string) getenv('WORKER_API_TOKEN')) === ''
            ? ' Внимание: WORKER_API_TOKEN на PHP пуст — задачи не дойдут до воркера.'
            : '';

        return self::_result($note === '' ? 'ok' : 'warn', 'канал '.$channel.' объявлен, обработчик: '.count($files).' файл(ов).'.$note);
    }

    /** Переменные окружения заданы (для интеграций вроде воркера или OCR-шлюза). */
    protected static function _env(array $check): array
    {
        $vars = array_values(array_filter(array_map('strval', (array) ($check['vars'] ?? []))));
        if ($vars === [])
        {
            return self::_result('fail', 'в реестре не указаны переменные');
        }

        $empty = [];
        foreach ($vars as $var)
        {
            if ( ! preg_match('/^[A-Z][A-Z0-9_]*$/D', $var))
            {
                $empty[] = $var.' (неверное имя)';
                continue;
            }
            if (trim((string) getenv($var)) === '')
            {
                $empty[] = $var;
            }
        }

        $level = ($check['level'] ?? '') === 'warn' ? 'warn' : 'fail';

        return $empty
            ? self::_result($level, 'не заданы: '.implode(', ', $empty))
            : self::_result('ok', 'заданы: '.implode(', ', $vars));
    }
}
