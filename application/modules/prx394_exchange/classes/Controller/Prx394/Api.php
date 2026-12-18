<?php defined('SYSPATH') or die('No direct script access.');

class Controller_Prx394_Api extends Controller_Prx150_Machine
{
    protected const SCOPE = 'prx394.exchange';

    private function organization(): int
    {
        if ($this->request->method() !== 'POST') throw new Prx_DomainError('method_not_allowed', 405);
        $org = (int) $this->principal()->organizationId();
        if ($org <= 0) throw new Prx_DomainError('organization_required', 403);
        return $org;
    }

    /** Проверка настройки 1С без выдачи персональных данных и без резервирования. */
    public function action_check(): void
    {
        $this->respond(function () {
            $org = $this->organization();
            $counts = Model_Prx394_Monitor::counts($org);
            $this->_json_response(['schema_version'=>'1.0', 'organization_id'=>$org,
                'pending'=>(int) ($counts['pending'] ?? 0), 'failed'=>(int) ($counts['failed'] ?? 0)]);
        });
    }

    public function action_next(): void
    {
        $this->respond(function () {
            $this->_json_response(Service_Prx394_Exchange::claim($this->organization()));
        });
    }

    public function action_ack(): void
    {
        $this->respond(function () {
            $org = $this->organization();
            $body = $this->request->body();
            $ack = strlen($body) <= 4096 ? json_decode($body, TRUE, 8) : NULL;
            if ( ! is_array($ack)) throw new Prx_DomainError('invalid_ack', 400);
            Service_Prx394_Exchange::ack($org, $ack);
            $this->_json_response(['success' => TRUE]);
        });
    }
}
