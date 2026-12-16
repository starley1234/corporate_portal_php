<?php defined('SYSPATH') or die('No direct script access.');
class Controller_Prx304_Api extends Controller_Prx150_Machine
{
    protected const SCOPE = Policy_Prx304_QuestionSet::SCOPE;
    public function action_index(): void
    {
        $this->respond(function () {
            $id = (int) $this->request->param('id');
            if ($id > 0) {
                if ($this->request->method() !== Request::GET) throw new Prx304_Error('method_not_allowed', 405);
                $this->_json_response((new Service_Prx304_QuestionSet)->status($this->principal(), $id)); return;
            }
            if ($this->request->method() !== Request::POST) throw new Prx304_Error('method_not_allowed', 405);
            $contentType = strtolower((string) $this->request->headers('Content-Type'));
            $service = new Service_Prx304_QuestionSet;
            if (str_contains($contentType, 'multipart/form-data')) {
                $body = $this->request->post();
                if (isset($body['question_count']) && is_string($body['question_count']) && ctype_digit($body['question_count'])) $body['question_count'] = (int) $body['question_count'];
                $upload = $_FILES['file'] ?? NULL;
            } elseif (str_contains($contentType, 'application/json')) {
                $raw = (string) $this->request->body();
                if (strlen($raw) > 2500000) throw new Prx304_Error('request_too_large', 413);
                $body = json_decode($raw, TRUE, 16);
                if ( ! is_array($body)) throw new Prx304_Error('invalid_json', 400);
                $upload = NULL;
            } else throw new Prx304_Error('unsupported_content_type', 415);
            $job = $service->submit($this->principal(), (string) $this->request->headers('Idempotency-Key'), $body, $upload);
            $this->_json_response(['job_id' => $job, 'status' => 'queued', 'status_url' => '/api/v1/learning-question-sets/'.$job], 202);
        });
    }
}
