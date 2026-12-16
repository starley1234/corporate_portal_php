<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Read-only machine API реестра: ключ prx150, scope prx391.read, организация
 * ключа обязательна. Ответы не содержат текст письма, историю или file_id.
 */
class Controller_Prx391_Api extends Controller_Prx150_Machine
{
    protected const SCOPE = Service_Prx391_Api::SCOPE;

    public function action_index(): void
    {
        $this->respond(function () {
            if ($this->request->method() !== Request::GET)
            {
                $this->response->headers('Allow', Request::GET);
                throw new Prx391_Error('method_not_allowed', 405);
            }

            $id = (int) $this->request->param('id');
            $service = 'Service_Prx391_Api';
            if ($id > 0)
            {
                $this->_json_response($service::document($this->principal(), $id));
                return;
            }

            $this->_json_response($service::list($this->principal(), (array) $this->request->query()));
        });
    }
}
