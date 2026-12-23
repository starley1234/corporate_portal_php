<?php
use PHPUnit\Framework\TestCase;

/**
 * prx407_project_plan на настоящей PostgreSQL и prx212: конвейер целиком с записанными
 * ответами модели (tests/Golden/prx407), правки, версии, владельцы и API.
 *
 * Без внешней транзакции: сервис сам открывает Prx_Db::transaction. Тест убирает за собой.
 */
class Prx407ProjectPlanTest extends TestCase
{
    private const OWNER = 990407;
    private array $plans = [];
    private array $keys = [];
    private $token;

    protected function setUp(): void
    {
        $this->token = getenv('WORKER_API_TOKEN');
        if (trim((string) $this->token) === '') putenv('WORKER_API_TOKEN=smoke-token');
    }

    protected function tearDown(): void
    {
        foreach ($this->plans as $id) if (Model_Prx407_Plan::find($id)) (new Service_Prx407_Pipeline)->purge($id);
        foreach ($this->keys as $id) Prx_Db::execute('DELETE FROM prx_150_api_clients WHERE id = :id', [':id' => $id]);
        putenv($this->token === FALSE ? 'WORKER_API_TOKEN' : 'WORKER_API_TOKEN='.$this->token);
    }

    private function actor(int $offset = 0): Prx_Actor
    {
        return new Prx_Actor(self::OWNER + $offset, ['login']);
    }

    private function golden(string $name): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Golden/prx407/'.$name.'.json'), TRUE, 32, JSON_THROW_ON_ERROR);
    }

    private function submit(Prx_Principal $principal, array $documents, string $key = ''): array
    {
        $files = [];
        foreach ($documents as $i => $d)
        {
            $path = tempnam(sys_get_temp_dir(), 'prx407');
            file_put_contents($path, $d['name'].$i);
            $files[] = ['name' => $d['name'], 'format' => strtolower(pathinfo($d['name'], PATHINFO_EXTENSION)), 'sha256' => hash_file('sha256', $path), 'path' => $path];
        }
        try { $result = (new Service_Prx407_Pipeline)->submit($principal, $key ?: bin2hex(random_bytes(16)), '', $files); }
        finally { foreach ($files as $f) unlink($f['path']); }
        $this->plans[] = $result['id'];
        return $result;
    }

    /** Задачи этапа «у воркера»: processing, попытка 1. */
    private function claimed(int $plan, string $kind): array
    {
        $jobs = [];
        foreach (Model_Prx407_Plan::steps($plan, $kind, 'queued') as $step)
        {
            $jobs[] = (int) $step['job_id'];
            Prx_Db::execute('UPDATE prx_120_jobs SET status = \'processing\', attempts = 1, claimed_by = \'smoke\', claimed_at = now(), heartbeat_at = now() WHERE id = :id', [':id' => end($jobs)]);
        }
        return $jobs;
    }

    /** Воркер с записанными ответами вместо модели. @return string[] строки, которые спросили у модели */
    private function work(int $plan, array $case): array
    {
        $pipeline = new Service_Prx407_Pipeline;
        foreach ($this->claimed($plan, 'ingest') as $i => $job)
        {
            $input = $pipeline->read_input($job, 1);
            $this->assertSame('ingest', $input['kind']);
            $this->assertSame($input['sha256'], $pipeline->read_file($job, 1)['sha256']);
            $rows = array_map(static fn (string $t): array => ['text' => $t, 'page' => 1, 'locator' => NULL], $case['documents'][$i]['paragraphs']);
            $this->assertSame(['status' => 'succeeded'], $pipeline->store_result($job, 1, ['paragraphs' => $rows, 'pages' => 1]));
        }
        foreach ($this->claimed($plan, 'facts') as $job)
        {
            $facts = [];
            foreach ($pipeline->read_input($job, 1)['chunks'] as $chunk) $facts[$chunk['id']] = $case['facts']['d'.explode(':', $chunk['id'])[0]] ?? [];
            $pipeline->store_result($job, 1, ['facts' => $facts, 'embeddings' => NULL]);
        }
        return $this->fill($plan, $case);
    }

    private function fill(int $plan, array $case): array
    {
        $pipeline = new Service_Prx407_Pipeline;
        $asked = [];
        foreach ($this->claimed($plan, 'fill') as $job)
        {
            $input = $pipeline->read_input($job, 1);
            $this->assertLessThanOrEqual(8, count($input['rows']));
            $answers = [];
            foreach ($input['rows'] as $row)
            {
                $asked[] = $row['key'];
                $answers[$row['key']] = $case['answers'][$row['key']] ?? ['applicable' => 'unknown', 'basis' => ['ref' => '', 'quote' => ''], 'executor' => NULL, 'values' => []];
            }
            $model = Service_Prx407_Limits::model();
            $pipeline->store_result($job, 1, ['answers' => $answers, 'prompt_version' => Service_Prx407_Pipeline::PROMPT_VERSION, 'model' => str_contains($model, '::') ? explode('::', $model, 2)[1] : $model]);
        }
        return $asked;
    }

    private function expect_code(string $code, int $status, callable $fn): void
    {
        try { $fn(); }
        catch (Prx407_Error $e)
        {
            $this->assertSame($code, $e->getMessage());
            $this->assertSame($status, $e->getCode());
            return;
        }
        $this->fail('Ожидалась ошибка '.$code);
    }

    private static function cells(array $document): array
    {
        $out = [];
        foreach ($document['rows'] as $row) $out[$row['key']] = array_map(static fn ($c): array => (array) $c, (array) $row['cells']);
        return $out;
    }

    public function test_golden_documents_become_expected_plans(): void
    {
        foreach (['01-labour-by-product', '02-tests-machine-hours', '03-conflicting-money', '04-hallucinations'] as $name)
        {
            $case = $this->golden($name);
            $id = $this->submit($this->actor(), $case['documents'])['id'];
            $asked = $this->work($id, $case);
            foreach (array_keys($case['answers']) as $key) $this->assertTrue(in_array($key, $asked, TRUE), $name.': поиск не нашёл источник для '.$key);

            $document = (new Service_Prx407_Plan)->document($this->actor(), $id);
            $this->assertSame('review', $document['plan']['status'], $name);
            foreach (['name', 'customer'] as $field) $this->assertSame($case['expected']['dossier'][$field], $document['dossier'][$field]['value'], $name.' '.$field);
            foreach (['platforms', 'stages'] as $field) $this->assertSame($case['expected']['dossier'][$field], $document['dossier'][$field], $name.' '.$field);
            $this->assertSame($case['expected']['columns'], array_column($document['columns'], 'title'), $name);
            $cells = self::cells($document);
            foreach ($case['expected']['cells'] as $key => $columns)
                foreach ($columns as $col => [$value, $state, $reason])
                {
                    $cell = $cells[$key][$col];
                    $this->assertSame($value === NULL ? NULL : (float) $value, $cell['value'] === NULL ? NULL : (float) $cell['value'], "$name $key $col");
                    $this->assertSame([$state, $reason], [$cell['state'], $cell['reason'] ?? NULL], "$name $key $col");
                    if ($state === 'from_document') $this->assertTrue($cell['evidence'][0]['verified'], "$name $key $col");
                }
            $rows = array_column($document['rows'], NULL, 'key');
            foreach ($case['expected']['executors'] as $key => $executor) $this->assertSame($executor, $rows[$key]['executor'], "$name $key");
            $this->assertSame("PK\x03\x04", substr(Prx407_Workbook::build($document), 0, 4), $name);
        }
    }

    public function test_edits_survive_refill_and_versions_are_immutable(): void
    {
        $case = $this->golden('01-labour-by-product');
        $id = $this->submit($this->actor(), $case['documents'])['id'];
        $service = new Service_Prx407_Plan;
        $this->expect_code('plan_not_ready', 409, fn () => $service->document($this->actor(), $id));
        $this->expect_code('plan_busy', 409, fn () => $service->approve($this->actor(), $id));
        $this->work($id, $case);

        $this->expect_code('not_found', 404, fn () => $service->document($this->actor(1), $id));
        $this->expect_code('not_found', 404, fn () => $service->edit($this->actor(1), $id, [['row' => 'design.1.1.1', 'column' => 'system', 'value' => 1]]));
        // Всё или ничего: вторая правка неверна — первая не сохраняется.
        $this->expect_code('invalid_value', 400, fn () => $service->edit($this->actor(), $id, [['row' => 'design.1.1.1', 'column' => 'system', 'value' => 5], ['row' => 'design.1.1.2', 'column' => 'system', 'value' => 'много']]));
        $this->assertSame(NULL, self::cells($service->document($this->actor(), $id))['design.1.1.1']['system']['value']);
        $this->expect_code('invalid_row', 400, fn () => $service->edit($this->actor(), $id, [['row' => 'summary.labour', 'column' => 'system', 'value' => 5]]));

        $edited = self::cells($service->edit($this->actor(), $id, [['row' => 'design.1.1.1', 'column' => 'p2', 'value' => '7,5'], ['row' => 'design.1.1.2', 'applicable' => FALSE]]));
        $this->assertSame([7.5, 'manual'], [$edited['design.1.1.1']['p2']['value'], $edited['design.1.1.1']['p2']['state']]);
        $this->assertSame('not_applicable', $edited['design.1.1.2']['system']['state']);

        $this->assertSame(1, $service->approve($this->actor(), $id));
        $this->assertSame(1, $service->approve($this->actor(), $id), 'повторное подтверждение не плодит версии');
        $first = $service->document($this->actor(), $id, 1);

        // Досье меняет порядок изделий: ручное значение идёт за изделием, ответы модели — из кэша или заново.
        $service->edit_dossier($this->actor(), $id, ['products' => ['Пульт управления', 'Блок вычислителя']]);
        $this->fill($id, $case);
        $after = self::cells($service->document($this->actor(), $id));
        $this->assertSame(7.5, $after['design.1.1.1']['p1']['value']);
        $this->assertSame('not_applicable', $after['design.1.1.2']['system']['state']);
        $this->assertSame(json_encode($first), json_encode($service->document($this->actor(), $id, 1)), 'версия неизменна');
        $this->assertSame(2, $service->approve($this->actor(), $id));
        $history = $service->history($this->actor(), $id);
        $this->assertSame([2, 1], array_column($history['versions'], 'version'));
        $this->assertSame('dossier:products', $history['edits'][0]['target']);
        $this->assertSame(-self::OWNER, $history['edits'][0]['by']);
    }

    public function test_worker_lease_failures_and_retry(): void
    {
        $case = $this->golden('03-conflicting-money');
        $key = bin2hex(random_bytes(16));
        $id = $this->submit($this->actor(), $case['documents'], $key)['id'];
        $this->assertSame(['id' => $id, 'replayed' => TRUE], $this->submit($this->actor(), $case['documents'], $key));
        $this->expect_code('idempotency_conflict', 409, fn () => $this->submit($this->actor(), array_slice($case['documents'], 0, 1), $key));

        $pipeline = new Service_Prx407_Pipeline;
        [$first, $second] = $this->claimed($id, 'ingest');
        $this->expect_code('lease_lost', 409, fn () => $pipeline->read_input($first, 2));
        $this->assertSame('failed', $pipeline->store_result($first, 1, ['error_code' => 'encrypted_document'])['status']);
        $this->assertSame('failed', $pipeline->store_result($first, 1, ['paragraphs' => [['text' => 'поздний ответ']]])['status'], 'результат принимается один раз');
        // Второй документ прочитан: план строится по нему и предупреждает о первом.
        $pipeline->store_result($second, 1, ['paragraphs' => array_map(static fn (string $t): array => ['text' => $t], $case['documents'][1]['paragraphs'])]);
        [$facts] = $this->claimed($id, 'facts');
        $this->assertSame('failed', $pipeline->store_result($facts, 1, ['error_code' => 'llm_config'])['status']);
        $status = (new Service_Prx407_Plan)->status($this->actor(), $id);
        $this->assertSame(['failed', 'llm_config'], [$status['status'], $status['error']['code']]);
        $this->assertTrue(in_array('document_unread', array_column($status['warnings'], 'code'), TRUE));

        // Повтор ставит только непрочитанный документ, затем дочитывает факты.
        $pipeline->retry($this->actor(), $id);
        $this->assertCount(1, Model_Prx407_Plan::steps($id, 'ingest', 'queued'));
        $this->assertCount(1, Model_Prx407_Plan::steps($id, 'ingest', 'done'));
        $this->work($id, $case);
        $document = (new Service_Prx407_Plan)->document($this->actor(), $id);
        $this->assertSame([], $document['warnings']);
        $this->assertSame(2210.0, (float) self::cells($document)['summary.money']['system']['value']);

        // Модель не осилила один фрагмент: план построен с предупреждением, повтор перечитывает только его.
        $partial = $this->submit($this->actor(), $case['documents'])['id'];
        foreach ($this->claimed($partial, 'ingest') as $i => $job)
            $pipeline->store_result($job, 1, ['paragraphs' => array_map(static fn (string $t): array => ['text' => $t], $case['documents'][$i]['paragraphs'])]);
        [$job] = $this->claimed($partial, 'facts');
        $this->assertSame(['1:1', '2:1'], array_column($pipeline->read_input($job, 1)['chunks'], 'id'));
        $pipeline->store_result($job, 1, ['facts' => ['1:1' => $case['facts']['d1']], 'embeddings' => NULL]);
        $this->fill($partial, $case);
        $service = new Service_Prx407_Plan;
        $this->assertSame([['code' => 'chunks_unread', 'total' => 1]], $service->document($this->actor(), $partial)['warnings']);
        $pipeline->retry($this->actor(), $partial);
        [$job] = $this->claimed($partial, 'facts');
        $this->assertSame(['2:1'], array_column($pipeline->read_input($job, 1)['chunks'], 'id'));
        $pipeline->store_result($job, 1, ['facts' => ['2:1' => $case['facts']['d2']], 'embeddings' => NULL]);
        $this->fill($partial, $case);
        $this->assertSame([], $service->document($this->actor(), $partial)['warnings']);

        // Задача остановлена очередью: уборка доводит план до понятного состояния.
        $stuck = $this->submit($this->actor(), $case['documents'])['id'];
        foreach ($this->claimed($stuck, 'ingest') as $job) Prx_Db::execute('UPDATE prx_120_jobs SET status = \'failed\', finished_at = now() WHERE id = :id', [':id' => $job]);
        $pipeline->reconcile($stuck);
        $this->assertSame('failed', (new Service_Prx407_Plan)->status($this->actor(), $stuck)['status']);

        $files = array_column(Model_Prx407_Plan::files($id), 'file_id');
        (new Service_Prx407_Plan)->delete($this->actor(), $id);
        $this->assertSame(NULL, Model_Prx407_Plan::find($id));
        foreach ($files as $file) $this->assertSame(NULL, Storage::read_owned((int) $file, 'prx407', 1024));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_api_contract_keys_scope_and_owner(): void
    {
        $_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'localhost';
        $config = Kohana::$config->load('prx150_api_hub');
        $previous = $config->get('ip_hash_key');
        $config->set('ip_hash_key', 'test-only-hmac-key');
        try
        {
            [$key, $token] = Service_Prx150_Keys::create('prx407 owner', ['prx407.plan'], 600, NULL, 1);
            [$other, $other_token] = Service_Prx150_Keys::create('prx407 other', ['prx407.plan'], 600, NULL, 1);
            [$wrong, $wrong_token] = Service_Prx150_Keys::create('prx407 wrong', ['prx450.parse'], 600, NULL, 1);
            $this->keys = [$key, $other, $wrong];
            $case = $this->golden('03-conflicting-money');
            $id = $this->submit(new Prx150_Principal($key, 'owner', NULL, ['prx407.plan']), $case['documents'])['id'];

            $call = static function (string $uri, ?string $token, string $method = 'GET'): array {
                $request = Request::factory('api/v1/project-plans'.$uri)->method($method);
                if ($token !== NULL) $request->headers('Authorization', 'Bearer '.$token);
                $response = $request->execute();
                return [$response->status(), json_decode($response->body(), TRUE), $response];
            };
            $this->assertSame([401, 'unauthorized'], [$call('/'.$id, NULL)[0], $call('/'.$id, NULL)[1]['error']['code']]);
            $this->assertSame(403, $call('/'.$id, $wrong_token)[0]);
            $this->assertSame([404, 'not_found'], [$call('/'.$id, $other_token)[0], $call('/'.$id.'/plan', $other_token)[1]['error']['code']]);
            $this->assertSame([200, 'ingest'], [$call('/'.$id, $token)[0], $call('/'.$id, $token)[1]['status']]);
            $this->assertSame([409, 'plan_not_ready'], [$call('/'.$id.'/plan', $token)[0], $call('/'.$id.'/xlsx', $token)[1]['error']['code']]);
            $this->assertSame([405, 'GET'], [$call('/'.$id.'/plan', $token, 'POST')[0], $call('/'.$id.'/plan', $token, 'POST')[2]->headers('Allow')]);
            $this->assertSame([415, 'multipart_required'], [$call('', $token, 'POST')[0], $call('', $token, 'POST')[1]['error']['code']]);

            $this->work($id, $case);
            [$status, $document, $response] = $call('/'.$id.'/plan', $token);
            $this->assertSame([200, 'plan/v1', 'no-store'], [$status, $document['schema'], $response->headers('Cache-Control')]);
            $schema = $call('/schema/plan-v1.json', $token)[1];
            $this->assertSame([], array_diff($schema['required'], array_keys($document)));
            $this->assertSame([], array_diff(array_keys($document), array_keys($schema['properties'])));
            $xlsx = $call('/'.$id.'/xlsx', $token)[2];
            $this->assertSame([200, "PK\x03\x04"], [$xlsx->status(), substr($xlsx->body(), 0, 4)]);
            $this->assertSame([404, 'version_not_found'], [$call('/'.$id.'/plan?version=7', $token)[0], $call('/'.$id.'/plan?version=7', $token)[1]['error']['code']]);
        }
        finally { $config->set('ip_hash_key', $previous); }
    }
}
