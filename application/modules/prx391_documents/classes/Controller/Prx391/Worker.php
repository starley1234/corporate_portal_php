<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Совместимый health API старого docflow. Проверяется worker-токеном через
 * общую базу prx390–394; внешний клиентский API живёт отдельно в Api.php.
 */
class Controller_Prx391_Worker extends Controller_Prx39x_Api
{
    protected $public_actions = ['health'];

    protected function _token_prefix()
    {
        return 'PRX391';
    }

    public function action_health()
    {
        if ($this->_halt) return;
        return $this->_json(['ok' => TRUE, 'module' => 'prx391']);
    }
}
