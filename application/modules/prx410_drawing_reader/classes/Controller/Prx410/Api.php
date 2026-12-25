<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Машинный API: POST /api/v1/drawing-reads (202), GET .../<id>, GET .../<id>/result.
 *
 * Ключ, scope и лимит проверяет Controller_Prx150_Machine::respond(). Владелец
 * задания — ID ключа, поэтому чужое задание не видно даже по угаданному ID.
 * Ответы — плоский JSON; результат — drawing-result.v1 как есть.
 */
class Controller_Prx410_Api extends Controller_Prx150_Machine
{
    protected const SCOPE = Service_Prx410_Drawing::SCOPE;

    /** POST — постановка (multipart: file, kind, profile?; заголовок Idempotency-Key); GET — статус. */
    public function action_read(): void
    {
        $this->respond(function () {
            $principal = $this->principal();
            $id = (int) $this->request->param('id');
            $service = new Service_Prx410_Drawing;

            if ($id)
            {
                $this->require_method(Request::GET);
                $this->_json_response(self::status_view($service->status($principal, $id)));
                return;
            }

            $this->require_method(Request::POST);
            Service_Prx410_Limits::assert_request_size((int) $this->request->headers('Content-Length'));
            $read_id = $service->submit(
                $principal,
                (string) $this->request->headers('Idempotency-Key'),
                $_FILES['file'] ?? NULL,
                (string) $this->request->post('kind'),
                (string) $this->request->post('profile')
            );
            // PHP SAPI превращает Location с 202 в redirect. URL статуса — в теле.
            $this->_json_response(['id' => $read_id, 'status' => 'queued', 'status_url' => self::base_url($read_id)], 202);
        });
    }

    /** GET .../<id>/result — drawing-result.v1 как есть; до готовности — 409 not_ready. */
    public function action_result(): void
    {
        $this->respond(function () {
            $principal = $this->principal();
            $this->require_method(Request::GET);
            $json = (new Service_Prx410_Drawing)->result_json($principal, (int) $this->request->param('id'));
            $this->response->headers('Content-Type', 'application/json; charset=utf-8');
            $this->response->body($json);
        });
    }

    private static function status_view(array $status): array
    {
        $row = $status['read'];
        $view = [
            'id' => (int) $row['id'],
            'status' => $status['state'],
            'kind' => (string) $row['kind'],
            'source' => (string) $row['source'],
            'attempt' => (int) $status['attempt'],
            'expires_at' => gmdate('c', strtotime((string) $row['expires_at'])),
        ];
        if ($status['state'] === 'failed') $view['error'] = ['code' => (string) $status['error_code']];
        if ($status['state'] === 'succeeded') $view['result_url'] = self::base_url((int) $row['id']).'/result';
        return $view;
    }

    private static function base_url(int $id): string
    {
        return '/api/v1/drawing-reads/'.$id;
    }

    private function require_method(string $method): void
    {
        if ($this->request->method() !== $method)
        {
            $this->response->headers('Allow', $method);
            throw new Prx410_Error('method_not_allowed', 405);
        }
    }
}
