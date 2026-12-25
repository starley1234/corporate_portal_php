<?php defined('SYSPATH') or die('No direct script access.');

class Task_Prx410_Purge extends Minion_Task
{
    protected function _execute(array $params)
    {
        $result = (new Service_Prx410_Drawing)->purge();
        Minion_CLI::write(json_encode($result, JSON_THROW_ON_ERROR));
        if ($result['errors']) throw new Minion_Exception('prx410: остались неудалённые артефакты');
    }
}
