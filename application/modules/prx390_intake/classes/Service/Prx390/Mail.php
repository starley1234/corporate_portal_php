<?php defined('SYSPATH') or die('No direct script access.');

final class Service_Prx390_Mail
{
    const MAX_BYTES = 20971520;

    public static function source(int $org, int $message): ?array
    {
        $mail = Prx_Db::one('SELECT box,uid,review::int AS needs_review FROM prx_390_inbox
            WHERE organization_id=:org AND links @> CAST(:link AS jsonb) ORDER BY created_at,box,uid LIMIT 1',
            [':org'=>$org, ':link'=>json_encode([['message'=>$message]])]);
        if ( ! $mail) return NULL;
        return ['email_id'=>$mail['box'].'-'.$mail['uid'], 'review'=>(bool) $mail['needs_review']];
    }

    public static function record(array $mail): array
    {
        if (PHP_SAPI !== 'cli') throw new LogicException('CLI only');
        $file = NULL;
        $hash = NULL;
        $links = [];
        try
        {
            // Сначала проверяем оригинал штатным антивирусом prx212, потом открываем вложения.
            try
            {
                $path = $mail['path'];
                if ($path !== NULL)
                {
                    $hash = hash_file('sha256', $path);
                    $file = Storage::save(['tmp_name'=>$path, 'name'=>'original.eml', 'size'=>filesize($path),
                        'type'=>'application/octet-stream'], 'prx390', NULL, FALSE, self::MAX_BYTES);
                    if ($file < 1) throw new RuntimeException('EML storage failed');
                }
                // Одно письмо — один конверт: все вложения уходят в него вместе.
                if ($mail['files'])
                {
                    $result = Service_Prx390_Intake::receive_mail($mail['files'], (int) $mail['org'], $mail['meta']);
                    $message = Service_Prx390_Intake::message($result['message_id']);
                    if (empty($message['files'])) throw new RuntimeException('Missing file');
                    if ($message['status'] === Service_Prx390_Intake::STATUS_ERROR) $mail['review'] = TRUE;
                    $links[] = ['message'=>$result['message_id'], 'state'=>$result['state']];
                }
            }
            catch (Storage_Exception $error)
            {
                // Сигнатура — изолируем UID. При недоступности сканера или БД курсор не двигается.
                if ( ! ($error->getPrevious() instanceof Prx212_Infected_Exception)) throw $error;
                if ($file) Storage::delete_owned($file, 'prx390');
                $file = $hash = NULL;
                $mail['review'] = TRUE;
            }
            Prx_Db::execute('INSERT INTO prx_390_inbox(box,uid,organization_id,eml_file_id,eml_sha256,links,review)
                VALUES (:box,:uid,:org,:file,:hash,:links,:review)',
                [':box'=>$mail['box'], ':uid'=>(int) $mail['uid'], ':org'=>(int) $mail['org'],
                    ':file'=>$file, ':hash'=>$hash, ':links'=>json_encode($links, JSON_THROW_ON_ERROR),
                    ':review'=>$mail['review'] ? 'true' : 'false']);
        }
        catch (Throwable $error)
        {
            if ($file) Storage::delete_owned($file, 'prx390');
            throw $error;
        }
        return $links;
    }

    public static function problems(int $org): array
    {
        return Prx_Db::select('SELECT box,uid,created_at,jsonb_array_length(links) AS files,
            (eml_file_id IS NOT NULL OR eml IS NOT NULL)::int AS archived FROM prx_390_inbox
            WHERE organization_id=:org AND review ORDER BY created_at DESC LIMIT 50', [':org'=>$org]);
    }

    public static function original(int $org, string $box, int $uid): ?string
    {
        $row = Prx_Db::one("SELECT eml_file_id,eml_sha256,encode(eml,'base64') AS legacy FROM prx_390_inbox
            WHERE organization_id=:org AND box=:box AND uid=:uid", [':org'=>$org, ':box'=>$box, ':uid'=>$uid]);
        if ( ! $row) return NULL;
        if ($row['legacy'] !== NULL) return base64_decode($row['legacy'], TRUE) ?: NULL;
        $bytes = Storage::read_owned((int) $row['eml_file_id'], 'prx390', self::MAX_BYTES);
        return $bytes && hash('sha256', $bytes) === $row['eml_sha256'] ? $bytes : NULL;
    }
}
