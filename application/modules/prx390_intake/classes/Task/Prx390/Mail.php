<?php defined('SYSPATH') or die('No direct script access.');

/** Один процесс на письмо. Курсор фиксируется только после всех вложений и EML. */
class Task_Prx390_Mail extends Minion_Task
{
    protected function _execute(array $params)
    {
        $mail = json_decode(stream_get_contents(STDIN), TRUE, 16, JSON_THROW_ON_ERROR);
        $links = Service_Prx390_Mail::record($mail);
        Minion_CLI::write('PRX:'.json_encode(['links'=>$links]));
    }
}
