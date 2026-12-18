<?php defined('SYSPATH') or die('No direct script access.');

class Task_Prx394_Candidates extends Minion_Task
{
    protected $_options = ['org' => 0, 'after' => 0];

    protected function _execute(array $params)
    {
        $rows = Service_Prx391_Documents::exchange_candidates((int) $params['org'], (int) $params['after']);
        Minion_CLI::write('PRX:'.json_encode($rows, JSON_THROW_ON_ERROR));
    }
}
