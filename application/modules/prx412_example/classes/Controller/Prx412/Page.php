<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Страница модуля: документация и живой пример.
 *
 * Контроллер тонкий: `actor()->require()` → сервис → View. SQL, проверка
 * владения и событие живут в Service/Model, CSRF уже проверил Prx_PostGuard
 * в Controller_Prx102_Base::before().
 */
class Controller_Prx412_Page extends Controller_Base
{
    public function before()
    {
        parent::before();
        $this->set_title('Пример модуля');
        $this->response->headers('Cache-Control', 'no-store');
    }

    /** Документация + журнал примеров + форма добавления. */
    public function action_index()
    {
        $this->actor()->require('prx412.view');

        $method = $this->request->method();
        if ($method !== Request::GET && $method !== Request::POST)
        {
            throw (HTTP_Exception::factory(405))->allowed('GET, POST');
        }

        $service = new Service_Prx412_Example;
        $error = '';
        $notice = '';
        $storage_error = '';

        if ($method === Request::POST)
        {
            try
            {
                $id = $service->add($this->actor(), (string) $this->request->post('note'));

                // PRG: POST → 303 → GET. Обновление страницы не создаёт дубль.
                HTTP::redirect('/prx412_example?created='.(int) $id, 303);
            }
            catch (Prx412_Error $e)
            {
                $this->response->status($e->getCode());
                $error = $this->error_text($e);
            }
            catch (HTTP_Exception $e)
            {
                // 403 при отсутствии prx412.manage отдаём как есть, а не как 503.
                throw $e;
            }
            catch (Throwable $e)
            {
                // Таблицы ещё нет или БД недоступна: показываем шаг, а не 500.
                Log_Plain::event(Log::ERROR, 'prx412 stage=add error=:error', [':error' => get_class($e)]);
                $this->response->status(503);
                $error = 'Журнал недоступен. Примените миграции модуля: bin/console db:migrate.';
            }
        }
        elseif ($this->request->query('created'))
        {
            $notice = 'Пример #'.(int) $this->request->query('created').' добавлен в журнал.';
        }
        elseif ($this->request->query('deleted'))
        {
            $notice = 'Запись удалена.';
        }

        $rows = [];
        try
        {
            $rows = $service->list_for($this->actor());
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx412 stage=list error=:error', [':error' => get_class($e)]);
            $storage_error = 'Журнал недоступен: примените миграции модуля (bin/console db:migrate).';
        }

        $this->template->content = View::factory('prx412/index', [
            'rows'          => $rows,
            'storage_error' => $storage_error,
            'error'         => $error,
            'notice'        => $notice,
            'note'          => $method === Request::POST ? (string) $this->request->post('note') : '',
            'csrf'          => Security::token(),
            'max_note'      => Service_Prx412_Example::MAX_NOTE_CHARS,
            'can_manage'    => $this->actor()->can('prx412.manage'),
        ]);
    }

    /** Удаление записи — только POST; права проверяет Service_Prx412_Example::remove(). */
    public function action_delete()
    {
        if ($this->request->method() !== Request::POST)
        {
            throw (HTTP_Exception::factory(405))->allowed('POST');
        }

        try
        {
            (new Service_Prx412_Example)->remove($this->actor(), (int) $this->request->param('id'));
        }
        catch (HTTP_Exception $e)
        {
            // 403/404 отдаём как есть; остальное означает недоступную БД.
            throw $e;
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx412 stage=delete error=:error', [':error' => get_class($e)]);
            throw HTTP_Exception::factory(503, 'Журнал недоступен: примените миграции модуля');
        }

        HTTP::redirect('/prx412_example?deleted=1', 303);
    }

    private function error_text(Prx412_Error $e): string
    {
        return match ($e->getMessage()) {
            'invalid_utf8'  => 'Заметка содержит некорректные символы UTF-8.',
            'empty_note'    => 'Заметка не может быть пустой.',
            'note_too_long' => 'Заметка длиннее '.Service_Prx412_Example::MAX_NOTE_CHARS.' символов.',
            default         => 'Проверьте корректность заметки.',
        };
    }
}
