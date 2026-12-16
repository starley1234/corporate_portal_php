<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Внутренний API модуля: тот же сотрудник, те же правила сервиса, JSON вместо HTML.
 * Гостю отвечает 401 JSON (не HTML-страницей). Это не внешний машинный
 * контракт — для него нужен ключ prx150 (`/api/v1/…`), а не сессия.
 */
class Controller_Prx412_Api extends Controller_Base
{
    public $auto_render = FALSE;
    protected $auth_required = FALSE;

    public function action_index()
    {
        if ( ! $this->_current_user)
        {
            $this->_json_response(['error' => 'unauthorized'], 401);
            return;
        }

        if ($this->request->method() !== Request::GET)
        {
            $this->response->headers('Allow', 'GET');
            $this->_json_response(['error' => 'method_not_allowed'], 405);
            return;
        }

        if ( ! $this->actor()->can('prx412.view'))
        {
            $this->_json_response(['error' => 'forbidden'], 403);
            return;
        }

        try
        {
            $rows = (new Service_Prx412_Example)->list_for($this->actor());
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx412 api stage=list error=:error', [':error' => get_class($e)]);
            $this->_json_response(['error' => 'journal_unavailable'], 503);
            return;
        }

        $this->_json_response([
            'count' => count($rows),
            'items' => array_map(static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'note'       => (string) $row['note'],
                'created_at' => (string) $row['created_at'],
            ], $rows),
        ]);
    }
}
