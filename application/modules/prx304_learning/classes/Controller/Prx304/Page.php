<?php defined('SYSPATH') or die('No direct script access.');
class Controller_Prx304_Page extends Controller_Base
{
    public function before()
    {
        parent::before();
        $this->set_title('Генерация тестовых вопросов');
        $this->response->headers('Cache-Control', 'no-store');
    }

    public function action_index(): void
    {
        $this->actor()->require('prx304.ui');
        $this->template->content = View::factory('prx304/index');
    }
}
