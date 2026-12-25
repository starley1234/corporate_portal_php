<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Машинный эндпоинт воркера: GET {id}/file, POST {id}/result.
 * Сессии нет; ключ X-Worker-Token проверяется до любого действия.
 * Номер попытки — X-PRX-Worker-Attempt (аренда задачи в очереди).
 */
class Controller_Prx410_Worker extends Controller
{
    public $auto_render = FALSE;

    private function respond(callable $action): void
    {
        $this->response->headers('Cache-Control', 'no-store');
        try
        {
            if ( ! Prx_Gate::worker_request($this->request)) throw new Prx410_Error('worker_auth', 401);
            $action();
        }
        catch (Prx410_Error $e)
        {
            $this->json($e->getMessage(), $e->getCode());
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx410 worker error_type=:type', [':type' => get_class($e)]);
            $this->json('service_unavailable', 503);
        }
    }

    private function json(string $code, int $status = 200, array $extra = []): void
    {
        $body = $status === 200 ? ['ok' => TRUE] + $extra : ['error' => $code];
        $this->response->status($status)
            ->headers('Content-Type', 'application/json; charset=utf-8')
            ->body(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function lease(string $method): array
    {
        if ($this->request->method() !== $method)
        {
            $this->response->headers('Allow', $method);
            throw new Prx410_Error('method_not_allowed', 405);
        }
        $attempt = (string) $this->request->headers('X-PRX-Worker-Attempt');
        if ( ! preg_match('/\A[1-9][0-9]{0,8}\z/', $attempt)) throw new Prx410_Error('invalid_attempt', 400);
        return [(int) $this->request->param('id'), (int) $attempt];
    }

    public function action_file(): void
    {
        $this->respond(function () {
            [$id, $attempt] = $this->lease(Request::GET);
            $source = (new Service_Prx410_Drawing)->read_source($id, $attempt);
            $this->response->headers('Content-Type', 'application/octet-stream');
            $this->response->headers('Content-Length', (string) strlen($source['bytes']));
            $this->response->body($source['bytes']);
        });
    }

    public function action_result(): void
    {
        $this->respond(function () {
            [$id, $attempt] = $this->lease(Request::POST);
            $raw = (string) $this->request->body();
            if (strlen($raw) > Service_Prx410_Limits::get('max_result_bytes') + 4096)
                throw new Prx410_Error('result_too_large', 413);
            $body = json_decode($raw, TRUE, 64);
            if ( ! is_array($body)) throw new Prx410_Error('result_invalid', 400);
            (new Service_Prx410_Drawing)->store_result($id, $attempt, $body);
            $this->json('ok', 200);
        });
    }
}
