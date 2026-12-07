<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Машинный API классификации заявок (ключ prx150, scope `prx452.classify`).
 *
 *   POST /api/v1/helpdesk-classifications            JSON-вход + Idempotency-Key → 202 {job_id, status_url}
 *   GET  /api/v1/helpdesk-classifications/{job_id}   статус и result {ticket_id, assigned_categories}
 *   GET  /api/v1/helpdesk-classifications/default-slices  срезы по умолчанию
 */
class Controller_Prx452_Api extends Controller_Prx150_Machine
{
    protected const SCOPE = Service_Prx452_Classification::SCOPE;

    public function action_index(): void
    {
        $this->respond(function () {
            $id = (int) $this->request->param('id');
            $this->require_method($id ? Request::GET : Request::POST);
            $service = new Service_Prx452_Classification;
            if ($id)
            {
                $this->_json_response($service->status($this->principal(), $id));
                return;
            }
            Service_Prx452_Limits::assert_request_size((int) $this->request->headers('Content-Length'));
            $raw = (string) $this->request->body();
            Service_Prx452_Limits::assert_request_size(strlen($raw));
            if (stripos((string) $this->request->headers('Content-Type'), 'application/json') === FALSE)
                throw new Prx452_Error('json_required', 415);
            $body = json_decode($raw, TRUE, 32);
            if ( ! is_array($body)) throw new Prx452_Error('invalid_json', 400);
            $job_id = $service->submit($this->principal(), (string) $this->request->headers('Idempotency-Key'), $body);
            $this->_json_response(['job_id' => $job_id, 'status' => 'queued', 'status_url' => '/api/v1/helpdesk-classifications/'.$job_id], 202);
        });
    }

    public function action_slices(): void
    {
        $this->respond(function () {
            $this->require_method(Request::GET);
            $this->_json_response(['category_slices' => Service_Prx452_Classification::default_slices()]);
        });
    }

    private function require_method(string $method): void
    {
        if ($this->request->method() !== $method)
        {
            $this->response->headers('Allow', $method);
            throw new Prx452_Error('method_not_allowed', 405);
        }
    }
}
