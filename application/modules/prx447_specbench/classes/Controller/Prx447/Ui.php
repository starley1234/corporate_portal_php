<?php defined('SYSPATH') or die('No direct script access.');

/**
 * UI стенда prx447. Просмотр — prx447.view, загрузка/этапы/удаление —
 * prx447.run (Policy_Prx447_Bench; ключи — application/config/acl.php).
 * CSRF всех POST проверяет Prx_PostGuard глобально; GET ничего не пишет,
 * кроме сверки зависших этапов с очередью (идемпотентно).
 */
class Controller_Prx447_Ui extends Controller_Base
{
    private const FLASH = 'prx447_flash';
    private const RAW = ['stages', 'stage_data', 'page', 'file'];

    public function before()
    {
        parent::before();
        if ( ! $this->can(Policy_Prx447_Bench::VIEW_ACL))
        {
            throw HTTP_Exception::factory(403, 'Стенд разбора спецификаций доступен администратору');
        }
        $this->response->headers('Cache-Control', 'no-store');
        foreach ([(array) $this->request->query(), (array) $this->request->post()] as $params)
        {
            foreach ($params as $value)
            {
                if ($value !== NULL AND ! is_scalar($value)) throw HTTP_Exception::factory(400, 'Неверные параметры запроса');
            }
        }
        $this->set_title('Стенд разбора спецификаций');
        if ( ! in_array($this->request->action(), self::RAW, TRUE))
        {
            $this->set_module_nav([
                ['title' => 'Прогоны', 'href' => '/prx447_specbench', 'icon' => 'fas fa-microscope'],
                ['title' => 'Оцифровка спецификаций', 'href' => '/prx400_specflow', 'icon' => 'fas fa-table-list'],
                ['title' => 'Шаблоны prx400', 'href' => '/prx400_specflow/templates', 'icon' => 'fas fa-layer-group'],
            ]);
        }
    }

    public function after()
    {
        if (in_array($this->request->action(), self::RAW, TRUE)) return; // JSON/PNG/PDF — без layout
        parent::after();
    }

    /** Прогоны + загрузка PDF (POST). */
    public function action_index()
    {
        $this->allow(Request::GET, Request::POST);
        $service = new Service_Prx447_Bench;

        if ($this->request->method() === Request::POST)
        {
            $run_id = $this->act('/prx447_specbench', function () use ($service): int {
                Service_Prx447_Limits::assert_request_size((int) $this->request->headers('Content-Length'));
                return $service->create($this->actor(), $_FILES['pdf'] ?? NULL, (string) $this->request->post('title'));
            });
            $this->done('/prx447_specbench/run/'.$run_id, 'PDF загружен — картинки страниц готовятся. Запустите OCR-этапы.');
            return;
        }

        $this->template->content = View::factory('prx447/index', [
            'runs' => $this->page(fn () => $service->recent($this->actor())),
            'can_run' => $this->can(Policy_Prx447_Bench::RUN_ACL),
            'max_pdf' => Service_Prx447_Limits::pdf_label(),
            'max_pdf_bytes' => Service_Prx447_Limits::get('max_pdf_bytes'),
            'flash' => $this->flash(),
            'csrf' => Security::token(),
        ]);
    }

    /** Прогон: этапы, формы запуска, сравнение бок о бок. */
    public function action_run()
    {
        $this->allow(Request::GET);
        $id = (int) $this->request->param('id');
        $data = $this->page(fn () => (new Service_Prx447_Bench)->card($this->actor(), $id));
        $this->add_script('/assets/js/prx447-bench.js?v=1', TRUE);

        $this->template->content = View::factory('prx447/run', $data + [
            'engines' => Service_Prx447_Bench::ENGINES,
            'psm' => Service_Prx447_Bench::PSM,
            'text_modes' => Service_Prx447_Bench::TEXT_MODES,
            'llm_modes' => Service_Prx447_Bench::LLM_MODES,
            'flash' => $this->flash(),
            'csrf' => Security::token(),
        ]);
    }

    /** Статусы этапов (опрос страницы). */
    public function action_stages()
    {
        $this->allow(Request::GET);
        $id = (int) $this->request->param('id');
        $this->json(fn () => ['stages' => (new Service_Prx447_Bench)->stages($this->actor(), $id)]);
    }

    /** Запустить этап. */
    public function action_stage()
    {
        $id = $this->post_id();
        $back = '/prx447_specbench/run/'.$id;
        $stage_id = $this->act($back, fn (): int => (new Service_Prx447_Bench)->launch($this->actor(), $id, (array) $this->request->post()));
        $this->done($back.'#stage-'.$stage_id, 'Этап #'.$stage_id.' поставлен в очередь.');
    }

    /** Результат этапа (JSON-артефакт). */
    public function action_stage_data()
    {
        $this->allow(Request::GET);
        $id = (int) $this->request->param('id');
        try {
            $json = (new Service_Prx447_Bench)->stage_json($this->actor(), $id);
        } catch (Prx447_Error $e) {
            $this->_json_response(['error' => ['code' => $e->getMessage(), 'message' => Prx447_Messages::text($e->getMessage())]], $e->getCode());
            return;
        }
        $this->response->headers('Content-Type', 'application/json; charset=utf-8');
        $this->response->headers('X-Content-Type-Options', 'nosniff');
        $this->response->body($json);
    }

    /** PNG страницы: /page/<run_id>?n=<page>. */
    public function action_page()
    {
        $this->allow(Request::GET);
        $id = (int) $this->request->param('id');
        $n = (string) $this->request->query('n');
        if ( ! preg_match('/\A[1-9][0-9]{0,2}\z/', $n)) throw HTTP_Exception::factory(404, Prx447_Messages::text('not_found'));
        $png = $this->page(fn () => (new Service_Prx447_Bench)->page_png($this->actor(), $id, (int) $n));
        $this->response->headers('Content-Type', 'image/png');
        $this->response->headers('Content-Length', (string) strlen($png));
        $this->response->headers('X-Content-Type-Options', 'nosniff');
        $this->response->body($png);
    }

    /** Исходный PDF. */
    public function action_file()
    {
        $this->allow(Request::GET);
        $id = (int) $this->request->param('id');
        [, $pdf] = $this->page(fn () => (new Service_Prx447_Bench)->pdf($this->actor(), $id));
        $this->response->headers('Content-Type', 'application/pdf');
        $this->response->headers('Content-Length', (string) strlen($pdf));
        $this->response->headers('Content-Disposition', 'inline; filename="specbench-'.$id.'.pdf"');
        $this->response->headers('X-Content-Type-Options', 'nosniff');
        $this->response->body($pdf);
    }

    public function action_delete()
    {
        $id = $this->post_id();
        $this->act('/prx447_specbench/run/'.$id, fn () => (new Service_Prx447_Bench)->delete($this->actor(), $id));
        $this->done('/prx447_specbench', 'Прогон удалён вместе с картинками и результатами этапов.');
    }

    // ------------------------------------------------------------------

    private function allow(string ...$methods): void
    {
        if ( ! in_array($this->request->method(), $methods, TRUE))
        {
            throw (HTTP_Exception::factory(405))->allowed($methods);
        }
    }

    private function post_id(): int
    {
        $this->allow(Request::POST);

        return (int) $this->request->param('id');
    }

    /** GET-страница: доменная ошибка → HTTP-статус с понятным текстом. */
    private function page(callable $read)
    {
        try {
            return $read();
        } catch (Prx447_Error $e) {
            throw Prx447_Messages::http($e);
        }
    }

    /** JSON-ответ: доменная ошибка → {error: {code, message}} со статусом. */
    private function json(callable $read): void
    {
        try {
            $this->_json_response($read());
        } catch (Prx447_Error $e) {
            $this->_json_response(['error' => ['code' => $e->getMessage(), 'message' => Prx447_Messages::text($e->getMessage())]], $e->getCode());
        }
    }

    /** POST-действие: доменная ошибка → flash и PRG-редирект на $back. */
    private function act(string $back, callable $operation)
    {
        try {
            return $operation();
        } catch (Prx447_Error $e) {
            Session::instance()->set(self::FLASH, ['type' => 'err', 'text' => Prx447_Messages::text($e->getMessage())]);
            HTTP::redirect($back, 303);
        }
    }

    private function done(string $to, ?string $text): void
    {
        if ($text !== NULL) Session::instance()->set(self::FLASH, ['type' => 'ok', 'text' => $text]);
        HTTP::redirect($to, 303);
    }

    private function flash(): array
    {
        return (array) Session::instance()->get_once(self::FLASH, ['text' => '']);
    }
}
