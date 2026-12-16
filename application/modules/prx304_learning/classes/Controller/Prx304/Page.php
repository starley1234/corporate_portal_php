<?php defined('SYSPATH') or die('No direct script access.');
class Controller_Prx304_Page extends Controller_Base
{
    public function before()
    {
        parent::before();
        $this->actor()->require('prx304.ui');
        $this->set_title('Генерация тестовых вопросов');
        $this->response->headers('Cache-Control', 'no-store');
    }

    public function action_index(): void
    {
        $id = (int) $this->request->param('id');
        $method = $this->request->method();
        if ($method !== Request::GET && ($id > 0 || $method !== Request::POST))
            throw (HTTP_Exception::factory(405))->allowed($id > 0 ? 'GET' : 'GET, POST');

        $service = new Service_Prx304_QuestionSet;
        $actor = $this->actor();
        $error = NULL;
        $job = NULL;
        $form = [
            'source_mode' => 'text', 'source_text' => '', 'question_count' => '10', 'difficulty' => 'mixed',
        ];
        if ($method === Request::POST)
        {
            $form = [
                'source_mode' => (string) $this->request->post('source_mode'),
                'source_text' => (string) $this->request->post('source_text'),
                'question_count' => (string) $this->request->post('question_count'),
                'difficulty' => (string) $this->request->post('difficulty'),
            ];
            $body = [
                'question_count' => ctype_digit($form['question_count']) ? (int) $form['question_count'] : $form['question_count'],
                'difficulty' => $form['difficulty'],
            ];
            if ($form['source_mode'] === 'text') $body['source_text'] = $form['source_text'];
            try
            {
                $upload = $form['source_mode'] === 'file' ? ($_FILES['file'] ?? NULL) : NULL;
                $job_id = $service->submit($actor, bin2hex(random_bytes(16)), $body, $upload);
                HTTP::redirect('/prx304_learning/'.$job_id, 303);
            }
            catch (HTTP_Exception $e) { throw $e; }
            catch (Prx304_Error $e) { $error = $e->getMessage(); $this->response->status($e->getCode()); }
            catch (Throwable $e)
            {
                Log_Plain::event(Log::ERROR, 'prx304 ui stage=submit error_type=:type', [':type' => get_class($e)]);
                $error = 'service_unavailable';
                $this->response->status(503);
            }
        }
        elseif ($id > 0)
        {
            try { $job = $service->status($actor, $id); }
            catch (Prx304_Error $e) { $error = $e->getMessage(); $this->response->status($e->getCode()); }
            catch (Throwable $e)
            {
                Log_Plain::event(Log::ERROR, 'prx304 ui stage=status error_type=:type', [':type' => get_class($e)]);
                $error = 'service_unavailable';
                $this->response->status(503);
            }
        }

        try { $recent = $service->recent($actor, 8); }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::WARNING, 'prx304 ui stage=recent error_type=:type', [':type' => get_class($e)]);
            $recent = [];
        }
        $this->add_script('/assets/js/prx304-learning.js?v=1', TRUE);
        $this->template->content = View::factory('prx304/index', [
            'id' => $id, 'job' => $job, 'error' => $error, 'form' => $form,
            'recent' => $recent, 'csrf' => Security::token(),
            'limits' => (array) Kohana::$config->load('prx304_learning')->as_array(),
        ]);
    }
}
