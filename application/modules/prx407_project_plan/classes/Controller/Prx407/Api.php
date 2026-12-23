<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Машинный API планов: создать, статус, plan/v1, XLSX.
 * Ключ, scope, лимит и журнал использования — Controller_Prx150_Machine.
 */
class Controller_Prx407_Api extends Controller_Prx150_Machine
{
    protected const SCOPE = Policy_Prx407_Plan::SCOPE;

    public function action_index(): void
    {
        $this->respond(function (): void {
            $id = (int) $this->request->param('id');
            $this->require_method($id > 0 ? Request::GET : Request::POST);
            if ($id > 0)
            {
                $this->_json_response((new Service_Prx407_Plan)->status($this->principal(), $id));
                return;
            }
            if (stripos((string) $this->request->headers('Content-Type'), 'multipart/form-data') !== 0) throw new Prx407_Error('multipart_required', 415);
            $title = $this->request->post('title');
            $result = (new Service_Prx407_Pipeline)->submit($this->principal(), trim((string) $this->request->headers('Idempotency-Key')),
                is_string($title) ? $title : '', Service_Prx407_Upload::accept($_FILES['files'] ?? NULL, $this->principal()->fileLimits()));
            $url = '/api/v1/project-plans/'.$result['id'];
            $this->_json_response(['plan_id' => $result['id'], 'status' => (new Service_Prx407_Plan)->own($this->principal(), $result['id'])['status'], 'status_url' => $url, 'plan_url' => $url.'/plan', 'xlsx_url' => $url.'/xlsx'], 202);
        });
    }

    public function action_plan(): void
    {
        $this->respond(fn () => $this->_json_response($this->document()));
    }

    public function action_xlsx(): void
    {
        $this->respond(function (): void {
            $document = $this->document();
            $this->response->headers('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                ->headers('Content-Disposition', 'attachment; filename="project-plan-'.$document['plan']['id'].'-v'.$document['plan']['version'].'.xlsx"')
                ->body(Prx407_Workbook::build($document));
        });
    }

    public function action_schema(): void
    {
        $this->respond(function (): void {
            $this->require_method(Request::GET);
            $this->response->headers('Content-Type', 'application/schema+json; charset=utf-8')
                ->body((string) file_get_contents(APPPATH.'modules/prx407_project_plan/schema/plan-v1.schema.json'));
        });
    }

    private function document(): array
    {
        $this->require_method(Request::GET);
        $version = $this->request->query('version');
        if ($version !== NULL && ( ! is_string($version) || ! preg_match('/\A[1-9][0-9]{0,8}\z/', $version))) throw new Prx407_Error('invalid_version', 400);
        return (new Service_Prx407_Plan)->document($this->principal(), (int) $this->request->param('id'), $version === NULL ? NULL : (int) $version);
    }

    private function require_method(string $method): void
    {
        if ($this->request->method() !== $method)
        {
            $this->response->headers('Allow', $method);
            throw new Prx407_Error('method_not_allowed', 405);
        }
    }
}
