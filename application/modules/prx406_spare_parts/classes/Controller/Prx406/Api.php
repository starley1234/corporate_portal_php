<?php defined('SYSPATH') or die('No direct script access.');

/**
 * POST /api/v1/spare-parts-requests → async job; GET /{id} → owner-only status/result.
 * Ключ, scope, rate limit и usage log принадлежат Controller_Prx150_Machine.
 */
class Controller_Prx406_Api extends Controller_Prx150_Machine
{
    protected const SCOPE = Service_Prx406_Extraction::SCOPE;

    public function action_index(): void
    {
        $this->respond(function (): void {
            $id = (int) $this->request->param('id');
            $this->require_method($id > 0 ? Request::GET : Request::POST);
            $service = new Service_Prx406_Extraction;
            if ($id > 0)
            {
                $this->_json_response($service->status($this->principal(), $id));
                return;
            }

            Service_Prx406_Limits::assert_request_size((int) $this->request->headers('Content-Length'));
            Service_Prx406_Limits::assert_request_size(strlen((string) $this->request->body()));
            if (stripos((string) $this->request->headers('Content-Type'), 'application/json') === FALSE)
                throw new Prx406_Error('json_required', 415);
            try
            {
                $body = json_decode((string) $this->request->body(), TRUE, 8, JSON_THROW_ON_ERROR);
            }
            catch (JsonException $e)
            {
                throw new Prx406_Error('invalid_json', 400);
            }
            if ( ! is_array($body) || array_is_list($body) || array_diff(array_keys($body), ['text']) !== [])
                throw new Prx406_Error('invalid_request', 400);

            $key = trim((string) $this->request->headers('Idempotency-Key'));
            $job_id = $service->submit($this->principal(), $key, $body['text'] ?? NULL);
            $this->_json_response([
                'job_id' => $job_id,
                'status' => 'queued',
                'status_url' => '/api/v1/spare-parts-requests/'.$job_id,
            ], 202);
        });
    }

    private function require_method(string $method): void
    {
        if ($this->request->method() !== $method)
        {
            $this->response->headers('Allow', $method);
            throw new Prx406_Error('method_not_allowed', 405);
        }
    }
}
