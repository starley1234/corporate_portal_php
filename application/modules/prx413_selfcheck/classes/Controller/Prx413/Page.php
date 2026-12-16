<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Страница самопроверки: набор галочек, кнопка запуска и история прогонов.
 *
 * Контроллер тонкий: RBAC → Service → View. Логика проверок — в
 * Service_Prx413_Runner и Service_Prx413_Probe, сохранение — в Model.
 * POST защищён Prx_PostGuard (CSRF) глобально, отдельного кода не нужно.
 */
class Controller_Prx413_Page extends Controller_Base
{
    public function before()
    {
        parent::before();
        $this->actor()->require('prx413.view');
        $this->set_title('Самопроверка модулей');
        $this->response->headers('Cache-Control', 'no-store');
    }

    /** Настройка галочек + последний прогон + история. */
    public function action_index()
    {
        $snapshot = Service_Prx413_Catalog::snapshot();

        $recent = [];
        $storage_error = '';
        try
        {
            $recent = Model_Prx413_Selfcheck::recent_runs(10);
        }
        catch (Throwable $e)
        {
            $storage_error = 'Таблиц самопроверки ещё нет — выполните bin/console db:migrate (миграция prx413).';
        }

        $error = '';
        if ($this->request->query('error') === 'no_modules')
        {
            $error = 'Отметьте хотя бы один модуль — иначе проверять нечего.';
        }

        $notice = $this->request->query('saved') ? 'Набор модулей сохранён. Галочки применимы со следующего прогона.' : '';

        $this->template->content = View::factory('prx413/index', [
            'modules'        => $snapshot['modules'],
            'enabled_count'  => count(array_filter($snapshot['modules'], static fn (array $m): bool => $m['enabled'])),
            'last_run'       => $recent[0] ?? NULL,
            'recent'         => $recent,
            'storage_error'  => $storage_error,
            'error'          => $error,
            'notice'         => $notice,
            'csrf'           => Security::token(),
            'can_run'        => $this->actor()->can('prx413.run'),
        ]);
    }

    /** Сохранить, какие модули проверять. Всё, что пришло вне списка, игнорируется. */
    public function action_settings()
    {
        if ($this->request->method() !== Request::POST)
        {
            throw (HTTP_Exception::factory(405))->allowed('POST');
        }

        $actor = $this->actor();
        $actor->require('prx413.run');

        $known = array_map(
            static fn (array $module): string => $module['name'],
            Service_Prx413_Catalog::snapshot()['modules']
        );
        $posted = $this->request->post('modules');
        $posted = is_array($posted) ? array_values(array_map('strval', $posted)) : [];
        $selected = array_values(array_intersect($known, $posted));

        try
        {
            Prx_Db::transaction(function () use ($known, $selected, $actor): bool
            {
                foreach ($known as $name)
                {
                    Model_Prx413_Selfcheck::save_selection($name, in_array($name, $selected, TRUE), $actor->id());
                }

                return TRUE;
            });
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx413 stage=save_selection error=:error', [':error' => get_class($e)]);
            throw HTTP_Exception::factory(503, 'Не удалось сохранить набор модулей: проверьте миграции prx413');
        }

        Event::publish('prx413.selfcheck.settings_saved', ['modules' => count($selected)], $actor->id());

        HTTP::redirect('/prx413_selfcheck?saved=1', 303);
    }

    /** Одна кнопка: прогнать проверки выбранных модулей. */
    public function action_run()
    {
        if ($this->request->method() !== Request::POST)
        {
            throw (HTTP_Exception::factory(405))->allowed('POST');
        }

        try
        {
            $run_id = (new Service_Prx413_Runner)->run($this->actor());
        }
        catch (HTTP_Exception $e)
        {
            if ($e->getCode() === 400)
            {
                HTTP::redirect('/prx413_selfcheck?error=no_modules', 303);
            }

            throw $e;
        }

        HTTP::redirect('/prx413_selfcheck/run/'.(int) $run_id, 303);
    }

    /** Результаты сохранённого прогона. */
    public function action_view()
    {
        if ($this->request->method() !== Request::GET)
        {
            throw (HTTP_Exception::factory(405))->allowed('GET');
        }

        try
        {
            $result = (new Service_Prx413_Runner)->results((int) $this->request->param('id'), $this->actor());
        }
        catch (HTTP_Exception $e)
        {
            throw $e;
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx413 stage=results error=:error', [':error' => get_class($e)]);
            throw HTTP_Exception::factory(503, 'История прогонов недоступна: проверьте миграции prx413');
        }

        $this->template->content = View::factory('prx413/run', [
            'run'    => $result['run'],
            'groups' => $result['groups'],
        ]);
    }
}
