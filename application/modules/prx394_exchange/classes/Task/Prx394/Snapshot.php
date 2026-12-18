<?php defined('SYSPATH') or die('No direct script access.');

/** Локальный CLI: только проверенные поля карточки, не предложения ИИ. */
class Task_Prx394_Snapshot extends Minion_Task
{
    protected $_options = ['id' => 0, 'org' => 0, 'inline' => 0];

    protected function _execute(array $params)
    {
        $id = (int) $params['id'];
        $org = (int) $params['org'];
        $data = Service_Prx394_Exchange::snapshot($id, $org);
        if ((int) $params['inline']) $data = Service_Prx394_Exchange::materialize($data, $org);
        Minion_CLI::write('PRX:'.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
