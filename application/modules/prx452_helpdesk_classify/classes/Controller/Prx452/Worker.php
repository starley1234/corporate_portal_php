<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Точка воркера `helpdesk.classify`: токен X-Worker-Token (Prx_Gate) и аренда
 * задачи (X-PRX-Worker-Attempt). Не принимает сессию и ключи prx150.
 */
class Controller_Prx452_Worker extends Controller
{
    public $auto_render = FALSE;

    private function respond(callable $action): void
    {
        $this->response->headers('Cache-Control', 'no-store');
        try {
            if ( ! Prx_Gate::worker_request($this->request)) throw new Prx452_Error('unauthorized', 401);
            $action();
        } catch (Prx452_Error $e) {
            $this->json($e->payload(), $e->getCode());
        } catch (Throwable $e) {
            Log_Plain::event(Log::ERROR, 'prx452 worker error_type=:type', [':type' => get_class($e)]);
            $this->json(['error' => ['code' => 'service_unavailable']], 503);
        }
    }

    private function require_method(string $method): void
    {
        if ($this->request->method() !== $method)
        {
            $this->response->headers('Allow', $method);
            throw new Prx452_Error('method_not_allowed', 405);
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
        if ( ! preg_match('/\A[1-9][0-9]{0,8}\z/', $attempt)) throw new Prx452_Error('invalid_attempt', 400);
        return [(int) $this->request->param('id'), (int) $attempt];
    }

    public function action_health(): void
    {
        $this->respond(function () {
            $this->require_method(Request::GET);
            $this->json(['ok' => TRUE, 'module' => 'prx452']);
        });
    }

    public function action_input(): void
    {
        $this->respond(function () {
            [$id, $attempt] = $this->lease(Request::GET);
            $this->json((new Service_Prx452_Classification)->read_input($id, $attempt));
        });
    }

    public function action_result(): void
    {
        $this->respond(function () {
            [$id, $attempt] = $this->lease(Request::POST);
            $raw = (string) $this->request->body();
            if (strlen($raw) > Service_Prx452_Classification::MAX_RESULT_BYTES) throw new Prx452_Error('result_too_large', 413);
            $body = json_decode($raw, TRUE, 16);
            if ( ! is_array($body)) throw new Prx452_Error('invalid_result', 400);
            $this->json((new Service_Prx452_Classification)->store_result($id, $attempt, $body));
        });
    }
}
