<?php defined('SYSPATH') or die('No direct script access.');

/** Страница проверки разбора и администрирования версий промпта/схемы. */
class Controller_Prx406_Page extends Controller_Base
{
    public function before()
    {
        parent::before();
        if ( ! $this->can('prx406.ui')) throw HTTP_Exception::factory(403, 'Нет доступа к разбору входящих в организацию писем на составные сущности');
        $this->response->headers('Cache-Control', 'no-store');
        $this->set_title('Разбор входящих в организацию писем на составные сущности');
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
        $stage = $method === Request::POST ? 'submit' : 'status';
        $redirect_job_id = NULL;
        try
        {
            if ($method === Request::POST)
            {
                $raw_text = $this->request->post('text');
                $text = is_string($raw_text) ? $raw_text : '';
                $redirect_job_id = $service->submit($actor, bin2hex(random_bytes(16)), $text);
            }
            elseif ($id > 0) $job = $service->status($actor, $id);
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
            self::log_unexpected('ui', $stage, $e, $id);
            $this->response->status(503);
            $error = (self::is_missing_table($e, 'prx_406_profiles') || self::is_missing_table($e, 'prx_406_extractions'))
                ? 'migrations_required'
                : 'service_unavailable';
        }

        if ($redirect_job_id !== NULL) HTTP::redirect('/prx406_spare_parts/'.$redirect_job_id, 303);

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
        $is_post = $method === Request::POST;
        $stage = $is_post ? 'save' : 'load';
        $redirect_saved = FALSE;
        try
        {
            if ($is_post)
            {
                $raw_prompt = $this->request->post('prompt');
                $raw_schema = $this->request->post('schema_json');
                $prompt = is_string($raw_prompt) ? $raw_prompt : '';
                $schema_json = is_string($raw_schema) ? $raw_schema : '';
                $saved = Service_Prx406_Profile::save($actor, $prompt, $schema_json);
                if ($saved['changed']) $redirect_saved = TRUE;
                $stage = 'load';
            }
            if ( ! $redirect_saved)
            {
                if ( ! $is_post && $this->request->query('version') !== NULL)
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
                if ( ! $is_post || $saved !== NULL)
                {
                    $prompt = $profile['prompt'];
                    $schema_json = json_encode($profile['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                }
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
                if ( ! $is_post)
                {
                    $prompt = $profile['prompt'];
                    $schema_json = json_encode($profile['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                }
            }
            catch (Throwable $ignored) { }
        }
        catch (Throwable $e)
        {
            self::log_unexpected('admin settings', $stage, $e);
            $this->response->status(503);
            $error = self::is_missing_table($e, 'prx_406_profiles')
                ? 'migrations_required'
                : 'service_unavailable';
        }

        if ($redirect_saved) HTTP::redirect('/prx406_spare_parts/settings?saved=1', 303);

        $this->template->content = View::factory('prx406/settings', [
            'profile' => $profile, 'history' => $history, 'error' => $error,
            'error_details' => $error_details, 'prompt' => $prompt, 'schema_json' => $schema_json,
            'limits' => Service_Prx406_Limits::all(), 'csrf' => Security::token(),
            'saved' => $this->request->query('saved') === '1',
            'unchanged' => $saved !== NULL && empty($saved['changed']),
            'is_post' => $is_post,
        ]);
    }

    /** Проверяет ошибку отсутствующей таблицы только по первой строке ответа БД (до [ :query ]). */
    private static function is_missing_table(Throwable $e, string $table): bool
    {
        if ( ! ($e instanceof Database_Exception)) return FALSE;
        $first = strtok((string) preg_replace('/\s*\[.*$/s', '', $e->getMessage()), "\r\n") ?: '';
        return preg_match('/\b42P01\b|\b'.preg_quote($table, '/').'\b[^.\r\n]*(?:does not exist|не существует)/iu', $first) === 1;
    }

    /** Классифицирует исключение без вывода SQL, prompt, schema или текста письма в логи. */
    private static function classify_error(Throwable $e): string
    {
        if ($e instanceof Database_Exception)
        {
            $first = strtok((string) preg_replace('/\s*\[.*$/s', '', $e->getMessage()), "\r\n") ?: '';
            if (preg_match('/\b42P01\b|does not exist|не существует/iu', $first)) return 'missing_table';
            if (preg_match('/\b42501\b|permission denied|нет доступа/iu', $first)) return 'permission_denied';
            if (preg_match('/\b23505\b|unique constraint|duplicate key|повторяющееся значение/iu', $first)) return 'unique_violation';
            if (preg_match('/\b23514\b|check constraint|ограничение-проверк/iu', $first)) return 'check_violation';
            if (preg_match('/\b22P02\b|\b22P05\b|json|unicode escape/iu', $first)) return 'invalid_jsonb';
            if (preg_match('/\b08\d{3}\b|could not connect|connection|не удалось подключиться/iu', $first)) return 'connection';
            return 'database';
        }
        if ($e instanceof JsonException) return 'json';
        if (stripos($e->getMessage(), 'Untrusted host') !== FALSE) return 'untrusted_host';
        return 'unknown';
    }

    private static function log_unexpected(string $area, string $stage, Throwable $e, ?int $job_id = NULL): void
    {
        try
        {
            $prefix = $job_id !== NULL ? 'prx406 '.$area.' job_id=:id' : 'prx406 '.$area;
            $params = [
                ':stage' => $stage,
                ':type' => get_class($e),
                ':reason' => self::classify_error($e),
                ':code' => (string) $e->getCode(),
                ':at' => basename($e->getFile()).':'.$e->getLine(),
            ];
            if ($job_id !== NULL) $params[':id'] = $job_id;
            Log_Plain::event(Log::ERROR, $prefix.' stage=:stage error_type=:type reason=:reason code=:code at=:at', $params);
        }
        catch (Throwable $ignored) { }
    }
}
