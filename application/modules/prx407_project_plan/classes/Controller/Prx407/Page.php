<?php defined('SYSPATH') or die('No direct script access.');

/** Мастер: загрузка → ход обработки → план с источниками → правка и подтверждение. */
class Controller_Prx407_Page extends Controller_Base
{
    private const HOME = '/prx407_project_plan';

    public function before()
    {
        parent::before();
        if ( ! $this->can('prx407.ui')) throw HTTP_Exception::factory(403, 'Нет доступа к плану проекта');
        $this->response->headers('Cache-Control', 'no-store');
        $this->set_title('План проекта');
    }

    public function action_index(): void
    {
        $id = (int) $this->request->param('id');
        $method = $this->request->method();
        if ($method !== Request::GET && ($id > 0 || $method !== Request::POST)) throw HTTP_Exception::factory(405)->allowed($id > 0 ? 'GET' : 'GET, POST');
        if ($method === Request::POST)
        {
            $created = NULL;
            $error = $this->guard(function () use (&$created): void {
                $title = $this->request->post('title');
                $created = (new Service_Prx407_Pipeline)->submit($this->actor(), bin2hex(random_bytes(16)), is_string($title) ? $title : '', Service_Prx407_Upload::accept($_FILES['files'] ?? NULL));
            });
            if ($created !== NULL) HTTP::redirect(self::HOME.'/'.$created['id'], 303);
            $this->show(0, $error);
            return;
        }
        $this->show($id, $this->flash());
    }

    private function show(int $id, ?array $error): void
    {
        $data = ['id' => $id, 'error' => $error, 'csrf' => Security::token(), 'status' => NULL, 'document' => NULL, 'history' => NULL, 'plans' => [],
            'version' => NULL, 'limits' => ['files' => Service_Prx407_Limits::get('max_files'), 'bytes' => Service_Prx407_Limits::file_bytes(), 'total' => Service_Prx407_Limits::request_bytes(), 'ttl' => Service_Prx407_Limits::get('ttl_hours')],
            'template' => Service_Prx407_Template::class];
        $service = new Service_Prx407_Plan;
        $failure = $this->guard(function () use (&$data, $service, $id): void {
            if ($id < 1)
            {
                $data['plans'] = $service->recent($this->actor());
                return;
            }
            $data['status'] = $service->status($this->actor(), $id);
            if ( ! in_array($data['status']['status'], ['review', 'approved'], TRUE)) return;
            $data['version'] = $this->version();
            $data['document'] = $service->document($this->actor(), $id, $data['version']);
            $data['history'] = $service->history($this->actor(), $id);
        });
        $data['error'] = $failure ?? $data['error'];
        $this->add_script('/assets/js/prx407-plan.js?v=2', TRUE);
        $this->template->content = View::factory('prx407/index', $data);
    }

    /** Опрос хода обработки. Заодно сдвигает план, чью задачу очередь остановила. */
    public function action_status(): void
    {
        $this->require_method(Request::GET);
        $data = NULL;
        $id = (int) $this->request->param('id');
        $error = $this->guard(function () use (&$data, $id): void {
            $service = new Service_Prx407_Plan;
            $service->own($this->actor(), $id);
            (new Service_Prx407_Pipeline)->reconcile($id);
            $data = $service->status($this->actor(), $id);
        });
        $this->_json_response($data ?? ['error' => $error], $error['http'] ?? 200);
    }

    public function action_plan(): void
    {
        $this->require_method(Request::GET);
        $data = NULL;
        $error = $this->guard(function () use (&$data): void { $data = (new Service_Prx407_Plan)->document($this->actor(), (int) $this->request->param('id'), $this->version()); });
        $this->_json_response($data ?? ['error' => $error], $error['http'] ?? 200);
    }

    public function action_xlsx(): void
    {
        $this->require_method(Request::GET);
        $bytes = NULL;
        $id = (int) $this->request->param('id');
        $error = $this->guard(function () use (&$bytes, $id): void { $bytes = Prx407_Workbook::build((new Service_Prx407_Plan)->document($this->actor(), $id, $this->version())); });
        if ($bytes === NULL)
        {
            $this->show($id, $error);
            return;
        }
        $this->auto_render = FALSE;
        $this->response->headers('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->headers('Content-Disposition', 'attachment; filename="project-plan-'.$id.'.xlsx"')->body($bytes);
    }

    public function action_edit(): void
    {
        $this->change(function (int $id): string {
            $row = (string) $this->request->post('row');
            $do = $this->request->post('do');
            $change = ['row' => $row] + match ($do) {
                'value' => ['column' => $this->request->post('column'), 'value' => $this->request->post('value')],
                'accept' => ['column' => $this->request->post('column'), 'accept' => TRUE],
                'clear' => ['column' => $this->request->post('column'), 'value' => NULL],
                'applicable' => ['applicable' => TRUE],
                'not_applicable' => ['applicable' => FALSE],
                'row' => ['executor' => $this->request->post('executor')] + ($this->request->post('title') !== NULL ? ['title' => $this->request->post('title')] : []),
                default => throw new Prx407_Error('invalid_change', 400),
            };
            // В форме доля показана процентами.
            if (($change['value'] ?? NULL) !== NULL && $this->request->post('unit') === 'ratio' && ($percent = Prx407_Decimal::parse($change['value'])) !== NULL)
                $change['value'] = Prx407_Decimal::text(Prx407_Decimal::ratio($percent, 1, 100));
            (new Service_Prx407_Plan)->edit($this->actor(), $id, [$change]);
            return '#row-'.str_replace('.', '-', $row);
        });
    }

    public function action_dossier(): void
    {
        $this->change(function (int $id): string {
            $post = $this->request->post();
            $input = array_intersect_key($post, array_flip(['name', 'customer', 'aircraft_type', 'hours_per_day', 'norm_hours_per_person_hour']));
            $input['platforms'] = array_values((array) ($post['platforms'] ?? []));
            $input['stages'] = array_values((array) ($post['stages'] ?? []));
            $input['products'] = is_string($post['products'] ?? NULL) ? array_values(array_filter(array_map('trim', preg_split('/\R/u', $post['products']) ?: []))) : [];
            (new Service_Prx407_Plan)->edit_dossier($this->actor(), $id, $input);
            return '';
        });
    }

    public function action_approve(): void
    {
        $this->change(function (int $id): string { (new Service_Prx407_Plan)->approve($this->actor(), $id); return ''; });
    }

    public function action_retry(): void
    {
        $this->change(function (int $id): string { (new Service_Prx407_Pipeline)->retry($this->actor(), $id); return ''; });
    }

    public function action_delete(): void
    {
        $this->change(function (int $id): ?string { (new Service_Prx407_Plan)->delete($this->actor(), $id); return NULL; });
    }

    /** POST → 303: обновление страницы не повторяет действие. */
    private function change(callable $action): void
    {
        $this->require_method(Request::POST);
        $id = (int) $this->request->param('id');
        $to = '';
        $error = $this->guard(function () use ($action, $id, &$to): void { $to = $action($id); });
        if ($error !== NULL) Session::instance()->set('prx407_error', $error);
        HTTP::redirect($error === NULL && $to === NULL ? self::HOME : self::HOME.'/'.$id.$to, 303);
    }

    private function flash(): ?array
    {
        $error = Session::instance()->get_once('prx407_error');
        return is_array($error) ? $error : NULL;
    }

    /** @return array{code:string, details:array, http:int}|null */
    private function guard(callable $action): ?array
    {
        try
        {
            $action();
            return NULL;
        }
        catch (Prx407_Error $e)
        {
            $error = ['code' => $e->getMessage(), 'details' => $e->details(), 'http' => $e->getCode()];
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx407 ui error_type=:type at=:at', [':type' => get_class($e), ':at' => basename($e->getFile()).':'.$e->getLine()]);
            $error = ['code' => 'service_unavailable', 'details' => [], 'http' => 503];
        }
        $this->response->status($error['http']);
        return $error;
    }

    private function version(): ?int
    {
        $version = $this->request->query('version');
        if ($version === NULL) return NULL;
        if ( ! is_string($version) || ! preg_match('/\A[1-9][0-9]{0,8}\z/', $version)) throw new Prx407_Error('invalid_version', 400);
        return (int) $version;
    }

    private function require_method(string $method): void
    {
        if ($this->request->method() !== $method) throw HTTP_Exception::factory(405)->allowed($method);
    }
}
