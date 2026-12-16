<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Внутренний API модуля: тот же сотрудник, та же политика, JSON вместо HTML.
 * Это не внешний машинный контракт — для него был бы нужен ключ prx150
 * (/api/v1/…), а не сессия.
 */
class Controller_Prx412_Api extends Controller_Base
{
    public $auto_render = FALSE;

    public function action_index()
    {
        $this->actor()->require('prx412.view');

        if ($this->request->method() !== Request::GET)
        {
            throw (HTTP_Exception::factory(405))->allowed('GET');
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
