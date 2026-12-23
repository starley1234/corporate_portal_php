<?php defined('SYSPATH') or die('No direct script access.');

/** Внутренний PHP↔worker endpoint: X-Worker-Token + номер попытки задачи. */
class Controller_Prx407_Worker extends Controller
{
    public $auto_render = FALSE;

    public function action_health(): void
    {
        $this->respond(Request::GET, fn () => $this->json(['ok' => TRUE, 'module' => 'prx407']));
    }

    public function action_input(): void
    {
        $this->respond(Request::GET, fn () => $this->json((new Service_Prx407_Pipeline)->read_input(...$this->lease())));
    }

    public function action_file(): void
    {
        $this->respond(Request::GET, function (): void {
            $file = (new Service_Prx407_Pipeline)->read_file(...$this->lease());
            $this->response->headers('Content-Type', 'application/octet-stream')->headers('X-Content-SHA256', $file['sha256'])->body($file['bytes']);
        });
    }

    public function action_result(): void
    {
        $this->respond(Request::POST, function (): void {
            [$id, $attempt] = $this->lease();
            $raw = (string) $this->request->body();
            if (strlen($raw) > 33554432) throw new Prx407_Error('result_too_large', 413);
            $body = json_decode($raw, TRUE, 32);
            if ( ! is_array($body) || array_is_list($body)) throw new Prx407_Error('invalid_result', 400);
            $this->json((new Service_Prx407_Pipeline)->store_result($id, $attempt, $body));
        });
    }

    private function respond(string $method, callable $action): void
    {
        $this->response->headers('Cache-Control', 'no-store');
        try
        {
            if ( ! Prx_Gate::worker_request($this->request)) throw new Prx407_Error('unauthorized', 401);
            if ($this->request->method() !== $method)
            {
                $this->response->headers('Allow', $method);
                throw new Prx407_Error('method_not_allowed', 405);
            }
            $action();
        }
        catch (Prx407_Error $e)
        {
            $this->json($e->payload(), $e->getCode());
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx407 worker error_type=:type at=:at', [':type' => get_class($e), ':at' => basename($e->getFile()).':'.$e->getLine()]);
            $this->json(['error' => ['code' => 'service_unavailable']], 503);
        }
    }

    /** @return array{0:int, 1:int} */
    private function lease(): array
    {
        $attempt = (string) $this->request->headers('X-PRX-Worker-Attempt');
        if ( ! preg_match('/\A[1-9][0-9]{0,8}\z/', $attempt)) throw new Prx407_Error('invalid_attempt', 400);
        return [(int) $this->request->param('id'), (int) $attempt];
    }

    private function json(array $data, int $status = 200): void
    {
        $this->response->status($status)->headers('Content-Type', 'application/json; charset=utf-8')
            ->body(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }
}
