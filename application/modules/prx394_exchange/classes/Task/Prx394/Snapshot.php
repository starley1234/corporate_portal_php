<?php defined('SYSPATH') or die('No direct script access.');

/** Локальный CLI: только проверенные поля карточки, не предложения ИИ. */
class Task_Prx394_Snapshot extends Minion_Task
{
    protected $_options = ['id' => 0, 'org' => 0];

    protected function _execute(array $params)
    {
        $id = (int) $params['id'];
        $org = (int) $params['org'];
        $doc = Service_Prx391_Documents::document_for_processing($id);
        if ($org <= 0 || ! $doc || (int) $doc['organization_id'] !== $org || $doc['status'] === 'archived'
            || empty($doc['type_code']) || empty($doc['summary']) || ! Service_Prx393_Workflow::assignment_for($id))
        {
            throw new RuntimeException('Проверьте организацию, тип, резюме и маршрут');
        }
        $message = $doc['message'];
        if (empty($message['files']) || (int) $message['organization_id'] !== $org)
            throw new RuntimeException('Нет исходного файла');

        $fields = ['reg_no','type_code','subject','sender_name','sender_email','sender_inn','outbound_no',
            'outbound_date','contract_no','amount','currency','received_at','summary','priority','department',
            'assignee_id','assignee_role','deadline_at'];
        $data = ['schema_version' => '1.0', 'external_id' => "prx-$org-$id", 'organization_id' => $org,
            'document' => array_intersect_key($doc, array_flip($fields)),
            'source' => ['type' => $message['source'], 'message_id' => $message['message_id']],
            'attachments' => []];
        foreach ($message['files'] as $file)
        {
            $bytes = Storage::bytes((int) $file['file_id']);
            if ( ! $bytes || hash('sha256', $bytes) !== $file['sha256']) throw new RuntimeException('Invalid PDF');
            $data['attachments'][] = ['filename' => $file['filename'], 'sha256' => $file['sha256'],
                'content_base64' => base64_encode($bytes)];
        }
        Minion_CLI::write('PRX:'.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
