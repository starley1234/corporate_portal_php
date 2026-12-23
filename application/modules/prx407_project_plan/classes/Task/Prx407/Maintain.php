<?php defined('SYSPATH') or die('No direct script access.');

/** bin/console prx407:maintain — продвинуть застрявшие планы и удалить истёкшие. */
class Task_Prx407_Maintain extends Minion_Task
{
    protected function _execute(array $params)
    {
        $result = (new Service_Prx407_Pipeline)->maintain();
        Minion_CLI::write(json_encode($result, JSON_THROW_ON_ERROR));
        if ($result['errors']) throw new Minion_Exception('prx407: обслуживание завершилось с ошибками');
    }
}
