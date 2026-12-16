<?php defined('SYSPATH') or die('No direct script access.');
class Controller_Prx304_Worker extends Controller
{
    public $auto_render = FALSE;
    private function respond(callable $callback): void
    {
        $this->response->headers('Cache-Control', 'no-store');
        try {
            if ( ! Prx_Gate::worker_request($this->request)) throw new Prx304_Error('unauthorized', 401);
            $callback();
        } catch (Prx304_Error $e) { $this->json($e->payload(), $e->getCode()); }
        catch (Throwable $e) { Log_Plain::event(Log::ERROR, 'prx304 worker error_type=:type', [':type' => get_class($e)]); $this->json(['error' => ['code' => 'service_unavailable']], 503); }
    }
    private function lease(string $method): array
    {
        if ($this->request->method() !== $method) throw new Prx304_Error('method_not_allowed', 405);
        $attempt = (string) $this->request->headers('X-PRX-Worker-Attempt');
        if ( ! preg_match('/\A[1-9][0-9]{0,8}\z/', $attempt)) throw new Prx304_Error('invalid_attempt', 400);
        return [(int) $this->request->param('id'), (int) $attempt];
    }
    private function json(array $data, int $status = 200): void
    {
        $this->response->status($status)->headers('Content-Type', 'application/json; charset=utf-8')->body(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }
    public function action_health(): void { $this->respond(function () { if ($this->request->method() !== Request::GET) throw new Prx304_Error('method_not_allowed', 405); $this->json(['ok' => TRUE, 'module' => 'prx304']); }); }
    public function action_input(): void
    {
        $this->respond(function () { [$id, $attempt] = $this->lease(Request::GET); $this->json((new Service_Prx304_QuestionSet)->read_input($id, $attempt)); });
    }
    public function action_result(): void
    {
        $this->respond(function () {
            [$id, $attempt] = $this->lease(Request::POST); $raw = (string) $this->request->body();
            if (strlen($raw) > Service_Prx304_QuestionSet::MAX_RESULT_BYTES) throw new Prx304_Error('result_too_large', 413);
            $body = json_decode($raw, TRUE, 32); if ( ! is_array($body)) throw new Prx304_Error('invalid_result', 400);
            $this->json((new Service_Prx304_QuestionSet)->store_result($id, $attempt, $body));
        });
    }
}
