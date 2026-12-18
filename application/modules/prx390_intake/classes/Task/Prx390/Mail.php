<?php defined('SYSPATH') or die('No direct script access.');

class Task_Prx390_Mail extends Minion_Task
{
    protected function _execute(array $params)
    {
        $mail = json_decode(stream_get_contents(STDIN), TRUE, 16, JSON_THROW_ON_ERROR);
        $result = Service_Prx390_Intake::receive_mail($mail['path'], (int) $mail['org'], $mail);
        $message = Service_Prx390_Intake::message($result['message_id']);
        if (empty($message['files'])) throw new RuntimeException('Missing file');
        Minion_CLI::write('PRX:'.json_encode(['message' => $result['message_id'], 'state' => $result['state']]));
    }
}
