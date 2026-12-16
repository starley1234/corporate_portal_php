<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Прогон самопроверки: выбранные модули → проверки → сохранённый результат.
 *
 * Что важно:
 *   * падение одной проверки не роняет прогон и не мешает остальным;
 *   * результат всегда сохраняется (история — часть контракта, а не лог);
 *   * данные модулей не меняются: проверки только читают;
 *   * старые прогоны удаляются пачкой, чтобы таблица не росла бесконечно.
 */
class Service_Prx413_Runner
{
    /** Сколько последних прогонов хранить; остальные удаляются каскадом. */
    public const RETENTION_RUNS = 50;

    /**
     * Запустить проверку выбранных модулей.
     *
     * @return int id прогона
     * @throws HTTP_Exception 400 — не выбрано ни одного модуля, 403 — нет права
     */
    public function run(Prx_Actor $actor): int
    {
        $actor->require('prx413.run');

        $snapshot = Service_Prx413_Catalog::snapshot();
        $modules = array_values(array_filter(
            $snapshot['modules'],
            static fn (array $module): bool => $module['enabled']
        ));

        if ($modules === [])
        {
            throw HTTP_Exception::factory(400, 'Не выбран ни один модуль для проверки');
        }

        $manifests = Manifest::all();
        $registry = Service_Prx413_Catalog::registry();
        $started = microtime(TRUE);

        try
        {
            $run_id = Model_Prx413_Selfcheck::insert_run($actor->id(), count($modules));
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx413 stage=insert_run error=:error', [':error' => get_class($e)]);
            throw HTTP_Exception::factory(503, 'История прогонов недоступна: проверьте миграции prx413');
        }

        if ($run_id < 1)
        {
            throw HTTP_Exception::factory(503, 'Не удалось создать прогон самопроверки');
        }

        $counters = ['ok' => 0, 'warn' => 0, 'fail' => 0, 'total' => 0];

        // Проверки идут до транзакции: они только читают, а держать транзакцию
        // надолго нельзя — иначе чужая запись упрётся в блокировку.
        $items = [];
        foreach ($modules as $module)
        {
            $manifest = (array) ($manifests[$module['name']] ?? []);
            $checks = array_merge(
                Service_Prx413_Probe::generic_checks($module['name'], $manifest),
                (array) ($registry[$module['name']]['checks'] ?? [])
            );

            foreach ($checks as $check)
            {
                $check_started = microtime(TRUE);
                $result = Service_Prx413_Probe::run((array) $check, $module['name'], $manifest);
                $status = in_array($result['status'] ?? '', ['ok', 'warn', 'fail'], TRUE)
                    ? (string) $result['status']
                    : 'fail';

                $counters[$status]++;
                $counters['total']++;

                $items[] = [
                    'module' => (string) $module['name'],
                    'key'    => (string) ($check['key'] ?? 'check'),
                    'title'  => mb_substr((string) ($check['title'] ?? 'Проверка'), 0, 200),
                    'status' => $status,
                    'message' => (string) ($result['message'] ?? ''),
                    'ms'     => (int) round((microtime(TRUE) - $check_started) * 1000),
                ];
            }
        }

        try
        {
            Prx_Db::transaction(function () use ($run_id, $items): bool
            {
                foreach ($items as $item)
                {
                    Model_Prx413_Selfcheck::insert_item(
                        $run_id,
                        $item['module'],
                        $item['key'],
                        $item['title'],
                        $item['status'],
                        $item['message'],
                        $item['ms']
                    );
                }

                return TRUE;
            });

            $status = $counters['fail'] > 0 ? 'failed' : ($counters['warn'] > 0 ? 'warning' : 'passed');
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx413 run_id=:id stage=execute error=:error', [
                ':id'    => $run_id,
                ':error' => get_class($e),
            ]);
            $status = 'error';
        }

        $counters['status'] = $status;
        $duration = (int) round((microtime(TRUE) - $started) * 1000);

        try
        {
            Model_Prx413_Selfcheck::finish_run($run_id, $counters, $duration);
        }
        catch (Throwable $e)
        {
            // Результаты уже записаны; итоговая строка — вторична, страницу не роняем.
            Log_Plain::event(Log::ERROR, 'prx413 run_id=:id stage=finish error=:error', [
                ':id'    => $run_id,
                ':error' => get_class($e),
            ]);
        }

        try
        {
            Model_Prx413_Selfcheck::delete_runs_beyond(self::RETENTION_RUNS);
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::WARNING, 'prx413 run_id=:id stage=retention error=:error', [
                ':id'    => $run_id,
                ':error' => get_class($e),
            ]);
        }

        Event::publish('prx413.selfcheck.finished', [
            'run_id' => $run_id,
            'ok'     => (int) $counters['ok'],
            'warn'   => (int) $counters['warn'],
            'fail'   => (int) $counters['fail'],
        ], $actor->id());

        Log_Plain::event(Log::INFO, 'prx413 run_id=:id status=:status checks=:n duration_ms=:ms', [
            ':id'     => $run_id,
            ':status' => $status,
            ':n'      => (int) $counters['total'],
            ':ms'     => $duration,
        ]);

        return $run_id;
    }

    /**
     * Результаты прогона для страницы: прогон + проверки, сгруппированные по модулям.
     *
     * @throws HTTP_Exception 404 — прогона нет, 403 — чужой прогон
     */
    public function results(int $run_id, Prx_Actor $actor): array
    {
        $actor->require('prx413.view');

        $run = Model_Prx413_Selfcheck::run($run_id);
        if ( ! $run)
        {
            throw HTTP_Exception::factory(404, 'Прогон не найден');
        }

        (new Policy_Prx413_Run)->requireView($actor, $run);

        $titles = [];
        foreach (Manifest::all() as $name => $manifest)
        {
            $titles[$name] = (string) ($manifest['title'] ?? $name);
        }

        $groups = [];
        foreach (Model_Prx413_Selfcheck::items($run_id) as $item)
        {
            $name = (string) $item['module_name'];

            if ( ! isset($groups[$name]))
            {
                $groups[$name] = [
                    'name'    => $name,
                    'title'   => $titles[$name] ?? $name,
                    'checks'  => [],
                    'ok'      => 0,
                    'warn'    => 0,
                    'fail'    => 0,
                ];
            }

            $status = in_array((string) $item['status'], ['ok', 'warn', 'fail', 'skip'], TRUE)
                ? (string) $item['status']
                : 'fail';

            $groups[$name]['checks'][] = [
                'key'         => (string) $item['check_key'],
                'title'       => (string) $item['title'],
                'status'      => $status,
                'message'     => (string) $item['message'],
                'duration_ms' => (int) $item['duration_ms'],
            ];

            if ($status === 'ok')
            {
                $groups[$name]['ok']++;
            }
            elseif ($status === 'warn')
            {
                $groups[$name]['warn']++;
            }
            else
            {
                $groups[$name]['fail']++;
            }
        }

        return ['run' => $run, 'groups' => array_values($groups)];
    }
}
