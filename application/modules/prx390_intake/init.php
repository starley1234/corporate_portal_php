<?php defined('SYSPATH') or die('No direct script access.');

// API воркера. Проверка X-Worker-Token — внутри контроллера, до любой работы
// с файлом: эти маршруты объявлены public и не требуют сессии пользователя.
Route::set('prx390_intake_api_file', 'prx390/api/file/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx390_Api', 'action' => 'file']);
Route::set('prx390_intake_api_text', 'prx390/api/text/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx390_Api', 'action' => 'text']);
Route::set('prx390_intake_api', 'prx390/api(/<action>)', ['action' => '[a-z_]+'])
    ->defaults(['controller' => 'Prx390_Api', 'action' => 'health']);

// Canonical UI routes under /prx390_intake.
Route::set('prx390_intake_scan', 'prx390_intake/scan')
    ->defaults(['controller' => 'Prx390_Inbox', 'action' => 'scan']);
Route::set('prx390_intake_upload', 'prx390_intake/upload')
    ->defaults(['controller' => 'Prx390_Inbox', 'action' => 'upload']);
Route::set('prx390_intake_retry', 'prx390_intake/retry/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx390_Inbox', 'action' => 'retry']);
Route::set('prx390_intake_home', 'prx390_intake')
    ->defaults(['controller' => 'Prx390_Inbox', 'action' => 'index']);

// Legacy aliases; API routes above remain unchanged. Safe reads redirect,
// whereas upload/scan/retry POSTs still execute and return their 303 normally.
Route::set('prx390_intake_scan_legacy', 'inbox/scan')
    ->defaults(['controller' => 'Prx390_Inbox', 'action' => 'scan'])
    ->filter(Prx_Route::legacy_ui_alias('/inbox/scan', '/prx390_intake/scan'));
Route::set('prx390_intake_upload_legacy', 'inbox/upload')
    ->defaults(['controller' => 'Prx390_Inbox', 'action' => 'upload'])
    ->filter(Prx_Route::legacy_ui_alias('/inbox/upload', '/prx390_intake/upload'));
Route::set('prx390_intake_retry_legacy', 'inbox/retry/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx390_Inbox', 'action' => 'retry'])
    ->filter(Prx_Route::legacy_ui_alias('/inbox/retry', '/prx390_intake/retry'));
Route::set('prx390_intake_legacy', 'inbox')
    ->defaults(['controller' => 'Prx390_Inbox', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/inbox', '/prx390_intake', ['exact_only' => TRUE]));

/**
 * Текст распознан — регистрируем документ в реестре. Слушатель в prx390,
 * а не в prx391: событие принадлежит владельцу конверта, а получатель может
 * быть отключён без поломки приёма.
 */
Event::listen('prx390.text.ready', function ($payload, $event_name, $initiator_id) {
    if (empty($payload['message_id']) OR ! class_exists('Service_Prx391_Documents'))
    {
        return;
    }

    try
    {
        $document_id = Service_Prx391_Documents::register_from_message((int) $payload['message_id']);
        Log_Plain::event(Log::INFO, 'prx390_diag stage=register result=ok message_id=:message document_id=:document', [
            ':message' => (int) $payload['message_id'], ':document' => (int) $document_id,
        ]);
    }
    catch (Exception $e)
    {
        Log_Plain::event(Log::ERROR, 'prx390_diag stage=register result=error message_id=:message error_type=:type', [
            ':message' => (int) $payload['message_id'], ':type' => get_class($e),
        ]);
    }
});
