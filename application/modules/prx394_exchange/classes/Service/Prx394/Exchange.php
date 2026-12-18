<?php defined('SYSPATH') or die('No direct script access.');

final class Service_Prx394_Exchange
{
    public static function snapshot(int $id, int $org): array
    {
        $doc = Service_Prx391_Documents::document_for_processing($id);
        if ($org <= 0 || ! $doc || (int) $doc['organization_id'] !== $org || $doc['status'] === 'archived'
            || empty($doc['type_code']) || empty($doc['summary']) || ! Service_Prx393_Workflow::assignment_for($id))
        {
            throw new RuntimeException('Проверьте организацию, тип, резюме и маршрут');
        }
        $message = $doc['message'];
        if (empty($message['files']) || (int) $message['organization_id'] !== $org)
            throw new RuntimeException('Нет исходного файла');

        $fields = ['status','risk_level','sensitivity','reg_no','type_code','subject','sender_name','sender_email','sender_inn','outbound_no',
            'outbound_date','contract_no','amount','currency','received_at','summary','priority','department',
            'assignee_id','assignee_role','deadline_at'];
        $data = ['schema_version' => '1.0', 'external_id' => "prx-$org-$id", 'organization_id' => $org,
            'document' => array_intersect_key($doc, array_flip($fields)),
            'source' => ['type' => $message['source'], 'message_id' => $message['message_id'], 'context' => $message['mail_context'] ?? NULL],
            'attachments' => []];
        if ($message['source'] === 'imap')
        {
            $mail = Service_Prx390_Mail::source($org, (int) $message['id']);
            if ( ! $mail) throw new InvalidArgumentException('Дождитесь завершения импорта письма');
            $data['source'] += $mail;
        }
        foreach ($message['files'] as $file)
        {
            $data['attachments'][] = ['filename'=>$file['filename'], 'sha256'=>$file['sha256']];
        }
        return $data;
    }

    /** В очереди только хэш. Перед выдачей проверяем владельца и неизменность PDF. */
    public static function materialize(array $data, int $org): array
    {
        if ((int) $data['organization_id'] !== $org
            || ! preg_match('/^prx-'.$org.'-([1-9][0-9]*)$/D', $data['external_id'], $match))
            throw new InvalidArgumentException('wrong_organization');
        $doc = Service_Prx391_Documents::document_for_processing((int) $match[1]);
        if ( ! $doc || (int) $doc['organization_id'] !== $org || $doc['status'] === 'archived'
            || (int) ($doc['message']['organization_id'] ?? 0) !== $org)
            throw new InvalidArgumentException('document_unavailable');
        if (empty($data['attachments'])) throw new InvalidArgumentException('missing_pdf');
        $files = array_column($doc['message']['files'], 'file_id', 'sha256');
        foreach ($data['attachments'] as $index => $file)
        {
            $id = $files[$file['sha256']] ?? NULL;
            if ( ! $id) throw new InvalidArgumentException('missing_pdf');
            $bytes = Storage::bytes((int) $id);
            if ( ! $bytes || hash('sha256', $bytes) !== $file['sha256'])
                throw new InvalidArgumentException('invalid_pdf');
            $data['attachments'][$index]['content_base64'] = base64_encode($bytes);
        }
        return $data;
    }

    public static function panel(array $doc): ?array
    {
        $org = (int) $doc['organization_id'];
        if ($org < 1 || $org !== (int) getenv('PRX_1C_ORG') || getenv('PRX_1C_URL')) return NULL;
        $row = Prx_Db::one('SELECT rev,state,registration,guid FROM prx_394_outbox
            WHERE organization_id=:org AND id=:id ORDER BY rev DESC LIMIT 1',
            [':org'=>$org, ':id'=>"prx-$org-".$doc['id']]);
        return $row ?: ['state'=>'review', 'version'=>hash('sha256', $doc['id'].'|'.$doc['updated_at'])];
    }

    public static function approve(int $id, Prx_Actor $actor, string $version): void
    {
        $actor->require('prx391.edit');
        $doc = Service_Prx391_Documents::document($id, $actor);
        $panel = $doc ? self::panel($doc) : NULL;
        if ( ! $panel || $panel['state'] !== 'review' || ! hash_equals($panel['version'], $version))
            throw new InvalidArgumentException('Карточка изменилась или уже передана. Обновите страницу.');
        $org = (int) $doc['organization_id'];
        $data = self::snapshot($id, $org);
        $fresh = Service_Prx391_Documents::document($id, $actor);
        if ( ! $fresh || $fresh['updated_at'] !== $doc['updated_at'])
            throw new InvalidArgumentException('Карточка изменилась. Повторите проверку.');
        $data['revision'] = 1;
        $count = Prx_Db::execute("INSERT INTO prx_394_outbox(id,rev,organization_id,target,payload,approval)
            VALUES(:id,1,:org,'pull',:payload,:approval) ON CONFLICT DO NOTHING",
            [':id'=>$data['external_id'], ':org'=>$org, ':payload'=>json_encode($data, JSON_THROW_ON_ERROR),
                ':approval'=>'actor:'.$actor->id()]);
        if ( ! $count) throw new InvalidArgumentException('Документ уже в очереди');
    }

    public static function claim(int $org): array
    {
        $lease = bin2hex(random_bytes(24));
        $row = Prx_Db::transaction(function () use ($org, $lease) {
            $row = Prx_Db::one(<<<'SQL'
WITH expired AS (
    UPDATE prx_394_outbox SET state='failed', lease=NULL, updated_at=now()
    WHERE organization_id=:org AND target='pull' AND state='leased'
      AND attempts >= 6 AND due <= extract(epoch FROM now())
    RETURNING id,rev
), recorded AS (
    INSERT INTO prx_394_attempts(id,rev,ts,result)
    SELECT id,rev,extract(epoch FROM now()),'lease_exhausted' FROM expired
), candidate AS (
    SELECT id,rev FROM prx_394_outbox
    WHERE organization_id=:org AND target='pull' AND state IN ('pending','leased')
      AND attempts < 6 AND due <= extract(epoch FROM now())
    ORDER BY CASE WHEN state='leased' THEN due ELSE extract(epoch FROM created_at) END, id LIMIT 1 FOR UPDATE SKIP LOCKED
)
UPDATE prx_394_outbox o SET state='leased', lease=:lease, attempts=attempts+1,
    due=extract(epoch FROM now())::bigint+600, updated_at=now()
FROM candidate c WHERE o.id=c.id AND o.rev=c.rev RETURNING o.id,o.rev,o.payload
SQL, [':org' => $org, ':lease' => $lease]);
            if ($row) self::log($row, 'leased');
            return $row;
        });
        if ( ! $row) return ['item'=>NULL];
        // Не держим блокировку БД во время обращения к файловому хранилищу.
        try
        {
            $data = json_decode($row['payload'], TRUE, 32, JSON_THROW_ON_ERROR);
            if ($data['external_id'] !== $row['id'] || $data['revision'] !== (int) $row['rev'])
                throw new InvalidArgumentException('invalid_snapshot');
            return ['lease'=>$lease, 'item'=>self::materialize($data, $org)];
        }
        catch (InvalidArgumentException | JsonException $e)
        {
            Prx_Db::transaction(function () use ($row, $lease) {
                $changed = Prx_Db::execute("UPDATE prx_394_outbox SET state='failed',lease=NULL,updated_at=now()
                    WHERE id=:id AND rev=:rev AND lease=:lease AND state='leased'",
                    [':id'=>$row['id'], ':rev'=>$row['rev'], ':lease'=>$lease]);
                if ($changed) self::log($row, 'snapshot_unavailable');
            });
            throw new Prx_DomainError('snapshot_unavailable', 409);
        }
    }

    public static function ack(int $org, array $ack): void
    {
        foreach (['external_id','lease','guid'] as $key)
            if ( ! is_string($ack[$key] ?? NULL)) throw new Prx_DomainError('invalid_ack', 400);
        $number = $ack['registration'] ?? '';
        if ( ! is_int($ack['revision'] ?? NULL) || $ack['revision'] < 1
            || ! preg_match('/^prx-'.$org.'-[1-9][0-9]*$/D', $ack['external_id'])
            || ! preg_match('/^[a-f0-9]{48}$/D', $ack['lease'])
            || ! preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $ack['guid'])
            || trim($ack['guid'], '0-') === '' || ! is_string($number) || mb_strlen($number)>120
            || preg_match('/[\x00-\x1f\x7f]/', $number))
            throw new Prx_DomainError('invalid_ack', 400);

        Prx_Db::transaction(function () use ($org, $ack, $number) {
            $row = Prx_Db::one(<<<'SQL'
SELECT id,rev,state,guid,registration FROM prx_394_outbox WHERE organization_id=:org AND target='pull'
    AND id=:id AND rev=:rev AND lease=:lease AND (state='delivered' OR (state='leased' AND due > extract(epoch FROM now()))) FOR UPDATE
SQL, [':org'=>$org, ':id'=>$ack['external_id'], ':rev'=>$ack['revision'], ':lease'=>$ack['lease']]);
            if ( ! $row || ($row['state']==='delivered' && ($row['guid'] !== strtolower($ack['guid']) || $row['registration'] !== $number)))
                throw new Prx_DomainError('lease_conflict', 409);
            if ($row['state'] === 'delivered') return;
            Prx_Db::execute("UPDATE prx_394_outbox SET state='delivered',guid=:guid,registration=:num,updated_at=now()
                WHERE id=:id AND rev=:rev", [':id'=>$row['id'], ':rev'=>$row['rev'], ':guid'=>$ack['guid'], ':num'=>$number]);
            self::log($row, 'delivered');
        });
    }

    private static function log(array $row, string $result): void
    {
        Prx_Db::execute('INSERT INTO prx_394_attempts(id,rev,ts,result) VALUES(:id,:rev,extract(epoch FROM now()),:result)',
            [':id'=>$row['id'], ':rev'=>$row['rev'], ':result'=>$result]);
    }
}
