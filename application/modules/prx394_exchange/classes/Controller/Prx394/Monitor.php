<?php defined('SYSPATH') or die('No direct script access.');

class Controller_Prx394_Monitor extends Controller_Prx39x_Base
{
    private function organization(): int
    {
        $this->_require('prx394.manage');
        $org = (int) getenv('PRX_1C_ORG');
        if ($org <= 0) throw HTTP_Exception::factory(503, 'Для обмена укажите PRX_1C_ORG');
        return $org;
    }

    public function action_index()
    {
        $org = $this->organization();
        $this->_nav('/prx394_exchange');
        $this->set_title('Обмен с 1С');
        $labels = ['pending'=>'В очереди','leased'=>'Получает 1С','retry'=>'Повтор',
            'failed'=>'Ошибки','delivered'=>'Зарегистрированы'];
        $state = (string) $this->request->query('state');
        if ( ! isset($labels[$state])) $state = '';
        $page = max(1, min(100000, (int) $this->request->query('page')));
        $this->template->content = View::factory('prx394/monitor', [
            'org'=>$org, 'state'=>$state, 'page'=>$page, 'labels'=>$labels,
            'csrf'=>$this->_csrf(), 'flash'=>$this->_flash(),
            'counts'=>Model_Prx394_Monitor::counts($org),
            'rows'=>Model_Prx394_Monitor::rows($org, $state, $page),
            'problems'=>Service_Prx390_Mail::problems($org),
        ]);
    }

    public function action_retry()
    {
        $org = $this->organization();
        $this->_post(function () use ($org) {
            $id = (string) $this->request->post('id');
            $rev = (int) $this->request->post('revision');
            if ( ! Model_Prx394_Monitor::retry($org, $id, $rev, (int) $this->actor()->id()))
                throw new InvalidArgumentException('Запись уже обработана или не найдена');
            return 'Та же версия возвращена в очередь';
        }, '/prx394_exchange');
    }

    public function action_original()
    {
        $org = $this->organization();
        $this->_require('prx390.manage');
        $uid = (int) $this->request->query('uid');
        $bytes = Service_Prx390_Mail::original($org, (string) $this->request->query('box'), $uid);
        if ( ! $bytes) throw HTTP_Exception::factory(404, 'Оригинал недоступен');
        $this->auto_render = FALSE;
        $this->response->headers('Content-Type','application/octet-stream')
            ->headers('Content-Disposition','attachment; filename="mail-'.$uid.'.eml"')
            ->headers('Cache-Control','private, no-store')->headers('X-Content-Type-Options','nosniff')->body($bytes);
    }
}
