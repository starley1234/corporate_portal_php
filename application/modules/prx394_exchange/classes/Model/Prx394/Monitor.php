<?php defined('SYSPATH') or die('No direct script access.');

final class Model_Prx394_Monitor
{
    public static function counts(int $org): array
    {
        return array_column(Prx_Db::select('SELECT state,count(*) AS total FROM prx_394_outbox
            WHERE organization_id=:org GROUP BY state', [':org'=>$org]), 'total', 'state');
    }

    public static function rows(int $org, string $state, int $page): array
    {
        return Prx_Db::select("SELECT o.id,o.rev,o.state,o.attempts,o.registration,o.guid,o.approval,
            o.created_at,o.updated_at, (SELECT a.result FROM prx_394_attempts a
                WHERE a.id=o.id AND a.rev=o.rev ORDER BY a.ts DESC LIMIT 1) AS result
            FROM prx_394_outbox o WHERE o.organization_id=:org AND (:filter='' OR o.state=:filter)
            ORDER BY o.updated_at DESC,o.id,o.rev DESC LIMIT 51 OFFSET :skip",
            [':org'=>$org, ':filter'=>$state, ':skip'=>($page-1)*50]);
    }

    public static function retry(int $org, string $id, int $rev, int $actor): bool
    {
        return (bool) Prx_Db::one(<<<'SQL'
WITH reset AS (
    UPDATE prx_394_outbox SET attempts=0, due=0, state='pending', lease=NULL, updated_at=now()
    WHERE organization_id=:org AND id=:id AND rev=:rev AND state='failed'
    RETURNING id,rev
)
INSERT INTO prx_394_attempts(id,rev,ts,result)
SELECT id,rev,extract(epoch FROM now()),:event FROM reset RETURNING id
SQL, [':org'=>$org, ':id'=>$id, ':rev'=>$rev, ':event'=>'retry:'.$actor]);
    }
}
