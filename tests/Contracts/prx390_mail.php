<?php
define('SYSPATH', __DIR__);
require __DIR__.'/../../application/modules/prx390_intake/classes/Service/Prx390/Mail.php';
class Storage_Exception extends RuntimeException {}
class Prx212_Infected_Exception extends RuntimeException {}
class Storage {
    public static $error;
    public static $stored = [];
    public static function save($file, $module, $user, $public, $limit) {
        if (self::$error) throw new Storage_Exception('scan failed',0,self::$error);
        if ($public || $module !== 'prx390') throw new RuntimeException('Not private');
        self::$stored[12] = file_get_contents($file['tmp_name']);
        return 12;
    }
    public static function delete_owned($id) { unset(self::$stored[$id]); }
    public static function read_owned($id) { return self::$stored[$id] ?? NULL; }
}
class Prx_Db {
    public static $record;
    public static $fail = FALSE;
    public static function execute($sql, $params) {
        if (self::$fail) throw new RuntimeException('Database unavailable');
        self::$record = $params;
    }
    public static function one($sql, $params) {
        if ($params[':org'] !== self::$record[':org']) return NULL;
        return ['legacy'=>NULL,'eml_file_id'=>self::$record[':file'],'eml_sha256'=>self::$record[':hash']];
    }
}
class Service_Prx390_Intake {
    const STATUS_ERROR = 'error';
    public static $calls = [];
    public static function receive_mail(array $files, int $org, array $mail): array {
        self::$calls[] = [$files, $org, $mail];
        return ['state'=>'accepted','message_id'=>41,'file_id'=>1,'sha256'=>'hash'];
    }
    public static function message($id) { return ['id'=>$id,'status'=>'received','files'=>[[], []]]; }
}
function mail_check($value) { if (!$value) throw new RuntimeException('Mail contract failed'); }
$mail = ['org'=>7,'box'=>'test','uid'=>1,'path'=>__FILE__,'files'=>[],'review'=>FALSE];
Prx_Db::$fail = TRUE;
try { Service_Prx390_Mail::record($mail); } catch (RuntimeException $e) { mail_check($e->getMessage()==='Database unavailable'); }
mail_check(!Storage::$stored && !Prx_Db::$record);
Prx_Db::$fail = FALSE;
Storage::$error = new RuntimeException('Scanner unavailable');
try { Service_Prx390_Mail::record($mail); } catch (Storage_Exception $e) { mail_check($e->getPrevious()===Storage::$error); }
mail_check(!Prx_Db::$record);
Storage::$error = new Prx212_Infected_Exception();
Service_Prx390_Mail::record($mail);
mail_check(Prx_Db::$record[':review']==='true' && !Storage::$stored);
Storage::$error = NULL;
Service_Prx390_Mail::record($mail);
mail_check(Service_Prx390_Mail::original(7,'test',1)===file_get_contents(__FILE__));
mail_check(Service_Prx390_Mail::original(8,'test',1)===NULL);
Storage::$stored[12] = 'changed';
mail_check(Service_Prx390_Mail::original(7,'test',1)===NULL);
// Два вложения — один конверт и одна ссылка у UID.
$files = [['path'=>__FILE__,'filename'=>'a.pdf'],['path'=>__FILE__,'filename'=>'b.pdf']];
Service_Prx390_Mail::record(['files'=>$files,'meta'=>['subject'=>'Тема']] + $mail);
mail_check(Service_Prx390_Intake::$calls===[[$files,7,['subject'=>'Тема']]]);
mail_check(count(json_decode(Prx_Db::$record[':links'],TRUE))===1);
echo "Mail storage contract OK\n";
