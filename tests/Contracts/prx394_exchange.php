<?php
// Standalone: PHP service and protocol, fake persistence only. SQL tested against PostgreSQL in workers/tests.
define('SYSPATH', __DIR__);
require __DIR__.'/../../application/classes/Prx/DomainError.php';
require __DIR__.'/../../application/modules/prx394_exchange/classes/Service/Prx394/Exchange.php';
class Service_Prx391_Documents {
    public static array $doc;
    public static function document_for_processing($id) { return $id === 4 ? self::$doc : NULL; }
}
class Service_Prx393_Workflow {
    public static function assignment_for($id) { return ['id'=>1]; }
}
class Storage {
    public static string $bytes = '%PDF-test';
    public static function bytes($id) { return $id === 8 ? self::$bytes : NULL; }
}
class Prx_Db {
    public static array $row;
    public static int $writes = 0;
    public static function transaction($f) { return $f(); }
    public static function one($sql, $params) { return self::$row; }
    public static function execute($sql, $params) { ++self::$writes; return 1; }
}
function check394($condition) {
    if (!$condition) throw new RuntimeException('Contract failed');
}
function rejected394($f, $code) {
    try { $f(); } catch (InvalidArgumentException | Prx_DomainError $e) {
        check394($e->getMessage() === $code);
        return;
    }
    throw new RuntimeException('Unexpected success: '.$code);
}
Service_Prx391_Documents::$doc = ['organization_id'=>7, 'type_code'=>'claim', 'status'=>'new', 'summary'=>'test',
    'message'=>['organization_id'=>7, 'source'=>'folder','message_id'=>NULL, 'files'=>[
        ['filename'=>'test.pdf','sha256'=>hash('sha256',Storage::$bytes),'file_id'=>8]]]];
$data = Service_Prx394_Exchange::snapshot(4,7);
check394(!isset($data['attachments'][0]['content_base64']));
$data['revision'] = 1;
Prx_Db::$row = ['id'=>'prx-7-4','rev'=>1,'payload'=>json_encode($data)];
$claim = Service_Prx394_Exchange::claim(7);
check394(base64_decode($claim['item']['attachments'][0]['content_base64']) === Storage::$bytes);
check394(!isset($claim['item']['attachments'][0]['file_id']));
rejected394(fn()=>Service_Prx394_Exchange::materialize($data,8),'wrong_organization');
Storage::$bytes = 'modified';
rejected394(fn()=>Service_Prx394_Exchange::claim(7),'snapshot_unavailable');
Service_Prx391_Documents::$doc['status']='archived';
rejected394(fn()=>Service_Prx394_Exchange::materialize($data,7),'document_unavailable');
$ack = ['external_id'=>'prx-7-4','revision'=>1,'lease'=>$claim['lease'],'guid'=>'12345678-aaaa-bbbb-cccc-123456789abc','registration'=>'ВХ-1'];
Prx_Db::$row = ['id'=>'prx-7-4','rev'=>1,'state'=>'leased'];
Service_Prx394_Exchange::ack(7,$ack);
$writes = Prx_Db::$writes;
Prx_Db::$row = ['state'=>'delivered'] + $ack;
Service_Prx394_Exchange::ack(7,$ack);
check394(Prx_Db::$writes === $writes);
rejected394(fn()=>Service_Prx394_Exchange::ack(8,$ack),'invalid_ack');
rejected394(fn()=>Service_Prx394_Exchange::ack(7,['registration'=>'ВХ-2']+$ack),'lease_conflict');
echo "Exchange PHP contract OK\n";
