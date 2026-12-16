<?php defined('SYSPATH') or die('No direct script access.');

// The module API is a separate contract and is intentionally unchanged.
Route::set('prx393_workflow_api', 'prx393/api(/<action>)', ['action' => '[a-z_]+'])
    ->defaults(['controller' => 'Prx393_Api', 'action' => 'health']);

// Canonical UI routes under /prx393_workflow.
Route::set('prx393_workflow_route', 'prx393_workflow/route/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx393_Sla', 'action' => 'route']);
Route::set('prx393_workflow_recalc', 'prx393_workflow/recalc')
    ->defaults(['controller' => 'Prx393_Sla', 'action' => 'recalc']);
Route::set('prx393_workflow_home', 'prx393_workflow')
    ->defaults(['controller' => 'Prx393_Sla', 'action' => 'index']);

// Legacy UI aliases.
Route::set('prx393_workflow_route_legacy', 'sla/route/<id>', ['id' => '\\d+'])
    ->defaults(['controller' => 'Prx393_Sla', 'action' => 'route'])
    ->filter(Prx_Route::legacy_ui_alias('/sla/route', '/prx393_workflow/route'));
Route::set('prx393_workflow_recalc_legacy', 'sla/recalc')
    ->defaults(['controller' => 'Prx393_Sla', 'action' => 'recalc'])
    ->filter(Prx_Route::legacy_ui_alias('/sla/recalc', '/prx393_workflow/recalc'));
Route::set('prx393_workflow_legacy', 'sla')
    ->defaults(['controller' => 'Prx393_Sla', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/sla', '/prx393_workflow', ['exact_only' => TRUE]));

// Документ зарегистрирован — назначаем маршрут и срок. Слушатель здесь, а не
// в prx391: реестр не должен зависеть от того, включён ли контроль сроков.
Event::listen('prx391.document.registered', function ($payload, $event_name, $initiator_id) {
    if (empty($payload['document_id']) OR ! class_exists('Service_Prx393_Workflow'))
    {
        return;
    }

    try
    {
        Service_Prx393_Workflow::route_automatically((int) $payload['document_id'], $initiator_id);
    }
    catch (Throwable $e)
    {
        Log_Plain::event(Log::ERROR, 'prx393_diag stage=register_route result=error document_id=:id error_type=:type', [
            ':id' => (int) $payload['document_id'], ':type' => get_class($e),
        ]);
    }
});

// Карточку изменили или закрыли — обновляем срок. Даже при recalc=false
// закрытие должно снять открытый срок с контроля. Снимок не создаёт событие.
Event::listen('prx391.document.updated', function ($payload, $event_name, $initiator_id) {
    if (empty($payload['document_id'])
        OR (empty($payload['recalc']) AND ($payload['reason'] ?? '') !== 'closed')
        OR ! class_exists('Service_Prx393_Workflow'))
    {
        return;
    }

    try
    {
        Service_Prx393_Workflow::route_automatically((int) $payload['document_id'], $initiator_id);
    }
    catch (Throwable $e)
    {
        Log_Plain::event(Log::WARNING, 'prx393_diag stage=update_route result=error document_id=:id error_type=:type', [
            ':id' => (int) $payload['document_id'], ':type' => get_class($e),
        ]);
    }
});
