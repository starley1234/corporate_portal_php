<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Страница сотрудника: проверить классификацию на своей заявке и посмотреть
 * последние задания. Владелец заданий страницы — сотрудник (Policy), их не
 * видно по ключу API и наоборот.
 */
class Controller_Prx452_Page extends Controller_Base
{
    public function before()
    {
        parent::before();
        if ( ! $this->can('prx452.ui')) throw HTTP_Exception::factory(403, 'Нет доступа к разделу «Классификация заявок»');
        $this->response->headers('Cache-Control', 'no-store');
        $this->set_title('Классификация заявок');
    }

    public function action_index()
    {
        $id = (int) $this->request->param('id');
        $method = $this->request->method();
        if ($method !== Request::GET && ($id || $method !== Request::POST))
        {
            throw (HTTP_Exception::factory(405))->allowed($id ? 'GET' : 'GET, POST');
        }
        $actor = $this->actor();
        $service = new Service_Prx452_Classification;
        $job = NULL;
        $error = NULL;
        $error_details = [];
        $form = ['ticket_id' => '', 'content' => '', 'slices' => '', 'custom' => FALSE];
        try {
            if ($method === Request::POST)
            {
                $form = [
                    'ticket_id' => trim((string) $this->request->post('ticket_id')),
                    'content' => (string) $this->request->post('content'),
                    'slices' => (string) $this->request->post('slices'),
                    'custom' => $this->request->post('custom') === '1',
                ];
                $job_id = $service->submit($actor, bin2hex(random_bytes(16)), self::body($form));
                HTTP::redirect('/prx452_helpdesk_classify/'.$job_id, 303);
            }
            if ($id) $job = $service->status($actor, $id);
        } catch (HTTP_Exception $e) {
            throw $e;
        } catch (Prx452_Error $e) {
            $error = $e->getMessage();
            $error_details = $e->details();
            $this->response->status($e->getCode());
        } catch (Throwable $e) {
            Log_Plain::event(Log::ERROR, 'prx452 ui job_id=:id error_type=:type', [':id' => $id, ':type' => get_class($e)]);
            $this->response->status(503);
            $error = 'service_unavailable';
        }

        $defaults = Service_Prx452_Classification::default_slices();
        $this->add_script('/assets/js/prx452-status.js?v=1', TRUE);
        $this->template->content = View::factory('prx452/index', [
            'id' => $id, 'job' => $job, 'error' => $error, 'error_details' => $error_details,
            'form' => $form,
            'progress' => $job ? Service_Prx120_JobQueue::instance()->status_of($id) : [],
            'recent' => $service->recent($actor, 10),
            'defaults' => $defaults,
            'defaults_json' => json_encode(['category_slices' => $defaults], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            'limits' => Service_Prx452_Limits::all(),
            'csrf' => Security::token(), 'can_monitor' => $this->can('prx120.monitor'),
        ]);
    }

    /** Тело запроса из формы — тот же формат, что у API. */
    private static function body(array $form): array
    {
        $body = ['ticket_data' => [
            'ticket_id' => $form['ticket_id'] === '' ? 0 : $form['ticket_id'],
            'content' => $form['content'],
        ]];
        if ($form['custom'])
        {
            $slices = json_decode($form['slices'], TRUE, 32);
            if (is_array($slices) && array_key_exists('category_slices', $slices)) $slices = $slices['category_slices'];
            if ( ! is_array($slices)) throw new Prx452_Error('invalid_category_slices', 400, ['field' => 'category_slices', 'reason' => 'invalid_json']);
            $body['category_slices'] = $slices;
        }
        return $body;
    }
}
