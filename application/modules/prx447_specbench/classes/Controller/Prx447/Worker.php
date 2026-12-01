<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Протокол воркера prx447 (X-Worker-Token, Prx_Gate::worker_request):
 *   GET  /prx447_specbench/worker/health
 *   GET  /prx447_specbench/worker/<job_id>/file      — исходный PDF прогона
 *   GET  /prx447_specbench/worker/<job_id>/source    — JSON этапа-источника
 *   POST /prx447_specbench/worker/<job_id>/page/<n>  — PNG страницы
 *   POST /prx447_specbench/worker/<job_id>/result    — артефакт этапа или {error_code}
 * Номер попытки X-PRX-Worker-Attempt обязателен и сверяется с очередью.
 */
class Controller_Prx447_Worker extends Controller
{
    public $auto_render = FALSE;

    private function respond(callable $action): void
    {
        $this->response->headers('Cache-Control', 'no-store');
        try {
            if ( ! Prx_Gate::worker_request($this->request)) throw new Prx447_Error('unauthorized', 401);
            $action();
        } catch (Prx447_Error $e) {
            $this->_json_response($e->payload(), $e->getCode());
        } catch (Throwable $e) {
            Log_Plain::event(Log::ERROR, 'prx447 worker id=:id error_type=:type', [
                ':id' => (int) $this->request->param('id'), ':type' => get_class($e),
            ]);
            $this->_json_response(['error' => ['code' => 'service_unavailable']], 503);
        }
    }

    private function require_method(string $method): void
    {
        if ($this->request->method() !== $method) {
            $this->response->headers('Allow', $method);
            throw new Prx447_Error('method_not_allowed', 405);
        }
    }

    /** @return array{0: int, 1: int} [job_id, attempt] */
    private function lease(string $method): array
    {
        $this->require_method($method);
        $attempt = (string) $this->request->headers('X-PRX-Worker-Attempt');
        if ( ! preg_match('/\A[1-9][0-9]{0,8}\z/', $attempt)) throw new Prx447_Error('invalid_attempt', 400);
        return [(int) $this->request->param('id'), (int) $attempt];
    }

    /** Тело не больше $max (Content-Length проверяется до чтения). */
    private function body(int $max): string
    {
        if ((int) $this->request->headers('Content-Length') > $max) throw new Prx447_Error('result_too_large', 413);
        $raw = (string) $this->request->body();
        if (strlen($raw) > $max) throw new Prx447_Error('result_too_large', 413);
        return $raw;
    }

    public function action_health(): void
    {
        $this->respond(function () {
            $this->require_method(Request::GET);
            $this->_json_response(['ok' => TRUE, 'module' => Service_Prx447_Bench::MODULE]);
        });
    }

    public function action_file(): void
    {
        $this->respond(function () {
            [$job_id, $attempt] = $this->lease(Request::GET);
            $pdf = (new Service_Prx447_Worker)->pdf($job_id, $attempt);
            $this->response->headers('Content-Type', 'application/pdf');
            $this->response->headers('Content-Length', (string) strlen($pdf));
            $this->response->body($pdf);
        });
    }

    public function action_source(): void
    {
        $this->respond(function () {
            [$job_id, $attempt] = $this->lease(Request::GET);
            $json = (new Service_Prx447_Worker)->source($job_id, $attempt);
            $this->response->headers('Content-Type', 'application/json; charset=utf-8');
            $this->response->body($json);
        });
    }

    public function action_page(): void
    {
        $this->respond(function () {
            [$job_id, $attempt] = $this->lease(Request::POST);
            $png = $this->body(Service_Prx447_Limits::get('max_page_bytes'));
            $this->_json_response((new Service_Prx447_Worker)->page($job_id, $attempt, (int) $this->request->param('page'), $png));
        });
    }

    public function action_result(): void
    {
        $this->respond(function () {
            [$job_id, $attempt] = $this->lease(Request::POST);
            $body = json_decode($this->body(Service_Prx447_Limits::get('max_result_bytes')), TRUE);
            if ( ! is_array($body)) throw new Prx447_Error('invalid_result', 400);

            $this->_json_response((new Service_Prx447_Worker)->result($job_id, $attempt, $body));
        });
    }

    private function _json_response(array $data, int $status = 200): void
    {
        $this->response->status($status)->headers('Content-Type', 'application/json; charset=utf-8')
            ->body(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
