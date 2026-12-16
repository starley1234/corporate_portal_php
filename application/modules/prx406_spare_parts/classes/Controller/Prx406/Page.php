<?php defined('SYSPATH') or die('No direct script access.');

/** Страница проверки разбора и администрирования версий промпта/схемы. */
class Controller_Prx406_Page extends Controller_Base
{
    public function before()
    {
        parent::before();
        if ( ! $this->can('prx406.ui')) throw HTTP_Exception::factory(403, 'Нет доступа к разбору запросов на запчасти');
        $this->response->headers('Cache-Control', 'no-store');
        $this->set_title('Разбор запросов на запчасти');
    }

    public function action_index(): void
    {
        $id = (int) $this->request->param('id');
        $method = $this->request->method();
        if ($method !== Request::GET && ($id > 0 || $method !== Request::POST))
            throw (HTTP_Exception::factory(405))->allowed($id > 0 ? 'GET' : 'GET, POST');

        $actor = $this->actor();
        $service = new Service_Prx406_Extraction;
        $job = NULL;
        $error = NULL;
        $error_details = [];
        $text = '';
        try
        {
            if ($method === Request::POST)
            {
                $text = (string) $this->request->post('text');
                $job_id = $service->submit($actor, bin2hex(random_bytes(16)), $text);
                HTTP::redirect('/prx406_spare_parts/'.$job_id, 303);
            }
            if ($id > 0) $job = $service->status($actor, $id);
        }
        catch (HTTP_Exception $e) { throw $e; }
        catch (Prx406_Error $e)
        {
            $error = $e->getMessage();
            $error_details = $e->details();
            $this->response->status($e->getCode());
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx406 ui job_id=:id error_type=:type', [':id' => $id, ':type' => get_class($e)]);
            $this->response->status(503);
            $error = 'service_unavailable';
        }

        $progress = $job ? Service_Prx120_JobQueue::instance()->status_of($id) : [];
        $this->add_script('/assets/js/prx406-status.js?v=1', TRUE);
        $this->template->content = View::factory('prx406/index', [
            'id' => $id, 'job' => $job, 'error' => $error, 'error_details' => $error_details,
            'text' => $text, 'progress' => $progress,
            'limits' => Service_Prx406_Limits::all(),
            'csrf' => Security::token(), 'can_monitor' => $this->can('prx120.monitor'),
            'can_admin' => $this->can('prx406.admin'),
        ]);
    }

    /** Сессионный GET для безопасного polling своей страницы. */
    public function action_status(): void
    {
        if ($this->request->method() !== Request::GET)
        {
            $this->response->headers('Allow', Request::GET);
            $this->_json_response(['error' => ['code' => 'method_not_allowed']], 405);
            return;
        }
        try
        {
            $id = (int) $this->request->param('id');
            $this->_json_response((new Service_Prx406_Extraction)->status($this->actor(), $id));
        }
        catch (Prx406_Error $e) { $this->_json_response($e->payload(), $e->getCode()); }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx406 ui status error_type=:type', [':type' => get_class($e)]);
            $this->_json_response(['error' => ['code' => 'service_unavailable']], 503);
        }
    }

    /** Настройки доступны только admin; каждое сохранение создаёт новую audit-версию. */
    public function action_settings(): void
    {
        if ( ! $this->can('prx406.admin')) throw HTTP_Exception::factory(403, 'Только администратор может менять промпт и схему');
        $method = $this->request->method();
        if ($method !== Request::GET && $method !== Request::POST)
            throw (HTTP_Exception::factory(405))->allowed('GET, POST');

        $actor = $this->actor();
        $profile = NULL;
        $history = [];
        $error = NULL;
        $error_details = [];
        $saved = NULL;
        $prompt = '';
        $schema_json = '';
        try
        {
            if ($method === Request::POST)
            {
                if ( ! Security::check((string) $this->request->post('csrf')))
                    throw HTTP_Exception::factory(403, 'Сессия устарела. Обновите страницу.');
                $prompt = (string) $this->request->post('prompt');
                $schema_json = (string) $this->request->post('schema_json');
                $saved = Service_Prx406_Profile::save($actor, $prompt, $schema_json);
                if ($saved['changed']) HTTP::redirect('/prx406_spare_parts/settings?saved=1', 303);
            }
            if ($method === Request::GET && $this->request->query('version') !== NULL)
            {
                $selected = $this->request->query('version');
                if ( ! is_string($selected) || ! preg_match('/\A[1-9][0-9]{0,8}\z/', $selected))
                    throw new Prx406_Error('invalid_filter', 400, ['field' => 'version']);
                $profile = Service_Prx406_Profile::version_for_admin($actor, (int) $selected);
            }
            else
            {
                $profile = Service_Prx406_Profile::current();
            }
            $history = Service_Prx406_Profile::history($actor, 30);
            if ($method === Request::GET || $saved !== NULL)
            {
                $prompt = $profile['prompt'];
                $schema_json = json_encode($profile['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            }
        }
        catch (HTTP_Exception $e) { throw $e; }
        catch (Prx406_Error $e)
        {
            $error = $e->getMessage();
            $error_details = $e->details();
            $this->response->status($e->getCode());
            try
            {
                $profile = Service_Prx406_Profile::current();
                $history = Service_Prx406_Profile::history($actor, 30);
                if ($method === Request::GET)
                {
                    $prompt = $profile['prompt'];
                    $schema_json = json_encode($profile['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                }
            }
            catch (Throwable $ignored) { }
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx406 admin settings error_type=:type', [':type' => get_class($e)]);
            $this->response->status(503);
            $error = 'service_unavailable';
        }

        $this->template->content = View::factory('prx406/settings', [
            'profile' => $profile, 'history' => $history, 'error' => $error,
            'error_details' => $error_details, 'prompt' => $prompt, 'schema_json' => $schema_json,
            'limits' => Service_Prx406_Limits::all(), 'csrf' => Security::token(),
            'saved' => $this->request->query('saved') === '1',
        ]);
    }
}
