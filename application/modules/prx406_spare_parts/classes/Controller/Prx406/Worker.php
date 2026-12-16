<?php defined('SYSPATH') or die('No direct script access.');

/** Внутренний PHP↔worker endpoint: X-Worker-Token + lease attempt. */
class Controller_Prx406_Worker extends Controller
{
    public $auto_render = FALSE;

    private function respond(callable $action): void
    {
        $this->response->headers('Cache-Control', 'no-store');
        try
        {
            if ( ! Prx_Gate::worker_request($this->request)) throw new Prx406_Error('unauthorized', 401);
            $action();
        }
        catch (Prx406_Error $e)
        {
            $this->json($e->payload(), $e->getCode());
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx406 worker error_type=:type', [':type' => get_class($e)]);
            $this->json(['error' => ['code' => 'service_unavailable']], 503);
        }
    }

    private function require_method(string $method): void
    {
        if ($this->request->method() !== $method)
        {
            $this->response->headers('Allow', $method);
            throw new Prx406_Error('method_not_allowed', 405);
        }
    }

    private function json(array $data, int $status = 200): void
    {
        $this->response->status($status)->headers('Content-Type', 'application/json; charset=utf-8')
            ->body(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    private function lease(string $method): array
    {
        $this->require_method($method);
        $attempt = (string) $this->request->headers('X-PRX-Worker-Attempt');
        if ( ! preg_match('/\A[1-9][0-9]{0,8}\z/', $attempt)) throw new Prx406_Error('invalid_attempt', 400);
        return [(int) $this->request->param('id'), (int) $attempt];
    }

    public function action_health(): void
    {
        $this->respond(function (): void {
            $this->require_method(Request::GET);
            $this->json(['ok' => TRUE, 'module' => 'prx406']);
        });
    }

    public function action_input(): void
    {
        $this->respond(function (): void {
            [$id, $attempt] = $this->lease(Request::GET);
            $this->json((new Service_Prx406_Extraction)->read_input($id, $attempt));
        });
    }

    public function action_result(): void
    {
        $this->respond(function (): void {
            [$id, $attempt] = $this->lease(Request::POST);
            $raw = (string) $this->request->body();
            if (strlen($raw) > Service_Prx406_Limits::get('max_result_bytes'))
                throw new Prx406_Error('result_too_large', 413);
            try { $body = json_decode($raw, FALSE, 32, JSON_THROW_ON_ERROR); }
            catch (JsonException $e) { throw new Prx406_Error('invalid_result', 400); }
            if ( ! ($body instanceof stdClass)) throw new Prx406_Error('invalid_result', 400);
            $this->json((new Service_Prx406_Extraction)->store_result($id, $attempt, $body));
        });
    }
}
