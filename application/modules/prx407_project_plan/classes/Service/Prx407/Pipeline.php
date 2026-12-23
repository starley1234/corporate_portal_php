<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Конвейер плана: файлы → абзацы и чанки → факты и досье → ячейки → черновик.
 * Человека не ждёт. Этап закончен, когда у плана нет шагов в очереди; следующий
 * ставит тот, кто завершил последний шаг (под блокировкой строки плана).
 */
final class Service_Prx407_Pipeline
{
    public const MODULE = 'prx407';
    public const CHANNELS = ['ingest' => 'project-plan.ingest', 'facts' => 'project-plan.facts', 'fill' => 'project-plan.fill'];
    /** Менять вместе с PROMPT_VERSION воркера: входит в ключ кэша ответов. */
    public const PROMPT_VERSION = '1';
    public const FAILED_CODES = [
        'invalid_result', 'result_too_large', 'input_too_large', 'llm_config', 'llm_unavailable', 'file_unavailable', 'worker_auth', 'worker_config',
        'worker_endpoint_unavailable', 'lease_lost', 'invalid_attempt', 'method_not_allowed', 'invalid_document', 'encrypted_document', 'no_text',
        'too_many_pages', 'text_too_large', 'ocr_unavailable', 'ocr_failed', 'timeout',
    ];
    private const CHUNKS_PER_STEP = 4;
    private const ROWS_PER_BATCH = 8;
    private const EVIDENCE_TOKENS = 5500;
    private const FACTS_PER_ROW = 5;
    private const CHUNKS_PER_ROW = 2;
    private const PARAGRAPHS_PER_CHUNK = 3;

    // ------------------------------------------------------------ создание

    /**
     * @param array<int, array{name:string, format:string, sha256:string, path:string}> $files проверенные Service_Prx407_Upload
     * @return array{id:int, replayed:bool}
     */
    public function submit(Prx_Principal $principal, string $key, string $title, array $files): array
    {
        $owner = Policy_Prx407_Plan::owner_id($principal);
        if ( ! preg_match('/'.Prx_Idempotency::KEY_PATTERN.'/', $key)) throw new Prx407_Error('invalid_idempotency_key', 400);
        if (trim((string) getenv('WORKER_API_TOKEN')) === '') throw new Prx407_Error('worker_not_configured', 503);
        $title = Service_Prx407_Facts::text($title, 300) ?? '';
        Service_Prx407_Template::get();
        $request = hash('sha256', $title."\n".implode("\n", array_map(static fn (array $f): string => $f['sha256'].' '.$f['name'], $files)));

        $stored = [];
        try
        {
            foreach ($files as $file)
            {
                $bytes = file_get_contents($file['path']);
                if ($bytes === FALSE) throw new Prx407_Error('storage_unavailable', 503);
                $stored[] = ['file_id' => Storage::put($bytes, $file['name'], self::MODULE)] + $file;
            }
            $idem = Prx_Idempotency::begin(Policy_Prx407_Plan::SCOPE, (string) $owner, $key, $request);
        }
        catch (Throwable $e)
        {
            $this->discard($stored);
            if ($e instanceof Storage_Exception) throw new Prx407_Error('storage_unavailable', 503);
            throw $e;
        }
        if ($idem['state'] !== Prx_Idempotency::STATE_NEW)
        {
            $this->discard($stored);
            $id = (int) ($idem['result']['plan_id'] ?? 0);
            if ($idem['state'] === Prx_Idempotency::STATE_REPLAY && $id > 0) return ['id' => $id, 'replayed' => TRUE];
            throw new Prx407_Error($idem['state'] === Prx_Idempotency::STATE_EXPIRED ? 'idempotency_key_expired' : 'idempotency_conflict', 409);
        }

        try
        {
            $id = Model_Prx407_Plan::insert($owner, Service_Prx407_Template::CURRENT, $title, Service_Prx407_Limits::get('ttl_hours'));
            foreach ($stored as $i => $file)
            {
                Model_Prx407_Plan::insert_file($id, $i + 1, $file);
                $this->push($id, $owner, 'ingest', [$i + 1]);
            }
            Prx_Idempotency::finish((int) $idem['id'], ['plan_id' => $id]);
        }
        catch (Throwable $e)
        {
            Prx_Idempotency::abort();
            $this->discard($stored);
            throw $e instanceof Prx120_Budget_Exception ? new Prx407_Error('budget_exceeded', 429) : $e;
        }
        self::log($id, 'created', ['files' => count($stored)]);
        return ['id' => $id, 'replayed' => FALSE];
    }

    private function push(int $plan, int $owner, string $kind, array $items): void
    {
        $options = ['module' => self::MODULE, 'max_attempts' => Service_Prx407_Limits::get('max_attempts'), 'timeout_sec' => Service_Prx407_Limits::get('task_timeout_sec')];
        if ($owner < 0) $options['created_by'] = -$owner;
        $job = (int) Service_Prx120_JobQueue::push(self::CHANNELS[$kind], [], $options);
        if ($job < 1) throw new RuntimeException('Отсутствует ID задачи');
        Model_Prx407_Plan::insert_step($plan, $kind, $job, $items);
    }

    // ------------------------------------------------------------ воркер

    /** Шаг задачи — только воркеру, который её сейчас держит. */
    private function lease(int $job, int $attempt): array
    {
        $step = Model_Prx407_Plan::step_by_job($job);
        if ( ! $step) throw new Prx407_Error('not_found', 404);
        $row = Service_Prx120_JobQueue::instance()->get($job);
        if ( ! $row || ($row['channel'] ?? '') !== self::CHANNELS[$step['kind']] || ($row['status'] ?? '') !== 'processing' || (int) ($row['attempts'] ?? 0) !== $attempt)
            throw new Prx407_Error('lease_lost', 409);
        $step['items'] = json_decode((string) $step['items'], TRUE, 16, JSON_THROW_ON_ERROR);
        return $step;
    }

    public function read_input(int $job, int $attempt): array
    {
        $step = $this->lease($job, $attempt);
        if ($step['status'] !== 'queued') throw new Prx407_Error('lease_lost', 409);
        $plan = (int) $step['plan_id'];
        return ['kind' => $step['kind'], 'prompt_version' => self::PROMPT_VERSION] + match ($step['kind']) {
            'ingest' => $this->ingest_input($plan, (int) $step['items'][0]),
            'facts' => $this->facts_input($plan, $step['items']),
            'fill' => $this->fill_input($plan, $step['items']),
        };
    }

    /** @return array{bytes:string, sha256:string} */
    public function read_file(int $job, int $attempt): array
    {
        $step = $this->lease($job, $attempt);
        if ($step['kind'] !== 'ingest') throw new Prx407_Error('not_found', 404);
        $file = $this->file((int) $step['plan_id'], (int) $step['items'][0]);
        $bytes = Storage::read_owned((int) $file['file_id'], self::MODULE, Service_Prx407_Limits::get('max_file_bytes'));
        if ($bytes === NULL || ! hash_equals((string) $file['sha256'], hash('sha256', $bytes))) throw new Prx407_Error('file_unavailable', 410);
        return ['bytes' => $bytes, 'sha256' => (string) $file['sha256']];
    }

    /** Результат принимается один раз: повтор после потерянного ответа ничего не меняет. */
    public function store_result(int $job, int $attempt, array $body): array
    {
        $step = $this->lease($job, $attempt);
        return Prx_Db::transaction(function () use ($step, $job, $body): array {
            $id = (int) $step['plan_id'];
            $plan = Model_Prx407_Plan::lock($id);
            $current = Model_Prx407_Plan::step_by_job($job);
            if ( ! $plan || ! $current) throw new Prx407_Error('file_unavailable', 410);
            if ($current['status'] !== 'queued') return ['status' => $current['status'] === 'done' ? 'succeeded' : 'failed'];

            $reported = $body['error_code'] ?? NULL;
            $error = $reported !== NULL && $reported !== '' ? Prx120_JobOutcome::reported_code($reported, self::FAILED_CODES) : $this->apply($plan, $step, $body);
            $this->finish($plan, $step, $error);
            $this->advance($id);
            return $error === NULL ? ['status' => 'succeeded'] : ['status' => 'failed', 'error_code' => $error];
        });
    }

    private function apply(array $plan, array $step, array $body): ?string
    {
        return match ($step['kind']) {
            'ingest' => $this->apply_ingest((int) $plan['id'], (int) $step['items'][0], $body),
            'facts' => $this->apply_facts($plan, $step, $body),
            'fill' => $this->apply_fill($plan, $step['items'], $body),
        };
    }

    private function finish(array $plan, array $step, ?string $error): void
    {
        $id = (int) $plan['id'];
        Model_Prx407_Plan::finish_step((int) $step['id'], $error === NULL ? 'done' : 'failed', $error);
        if ($error !== NULL && $step['kind'] === 'ingest') Model_Prx407_Plan::set_file($id, (int) $step['items'][0], 'failed', NULL, $error);
        if ($error !== NULL && $step['kind'] === 'facts') $this->warn_unread($id, count($step['items']));
        // Пакет не ответил — строки ждут проверки, а не остаются молча пустыми.
        if ($error !== NULL && $step['kind'] === 'fill')
        {
            $checker = new Service_Prx407_Answers([]);
            foreach ($step['items'] as $item)
                foreach ($checker->unresolved(['cells' => []], 'invalid_answer')['cells'] as $col => $cell) Model_Prx407_Sheet::save_cell($id, $item['row'], $col, $cell);
        }
        self::log($id, $step['kind'].'_'.($error === NULL ? 'done' : 'failed'), ['job_id' => $step['job_id'], 'code' => $error ?? '']);
    }

    /** Задачи, которые очередь остановила без ответа воркера, и планы, где этап закончен, а следующий не поставлен. */
    public function reconcile(int $id): void
    {
        $dead = [];
        $queued = 0;
        foreach (array_keys(self::CHANNELS) as $kind)
            foreach (Model_Prx407_Plan::steps($id, $kind, 'queued') as $step)
            {
                $queued++;
                $job = Service_Prx120_JobQueue::instance()->get((int) $step['job_id']);
                if ($job === NULL || Prx120_JobOutcome::stopped_as($job) !== NULL || ($job['status'] ?? '') === 'done')
                    $dead[(int) $step['job_id']] = Prx120_JobOutcome::failure_code($job, self::FAILED_CODES);
            }
        if ($queued > 0 && $dead === []) return;

        Prx_Db::transaction(function () use ($id, $dead): void {
            $plan = Model_Prx407_Plan::lock($id);
            if ( ! $plan) return;
            foreach ($dead as $job => $code)
            {
                $step = Model_Prx407_Plan::step_by_job($job);
                if ( ! $step || $step['status'] !== 'queued') continue;
                $step['items'] = json_decode((string) $step['items'], TRUE, 16, JSON_THROW_ON_ERROR);
                $this->finish($plan, $step, $code);
            }
            $this->advance($id);
        });
    }

    // ------------------------------------------------------------ переходы

    /** Вызывать в транзакции с заблокированным планом. */
    private function advance(int $id): void
    {
        $plan = Model_Prx407_Plan::lock($id);
        $kind = (string) $plan['status'];
        if ( ! isset(self::CHANNELS[$kind]) || Model_Prx407_Plan::steps($id, $kind, 'queued') !== []) return;
        $failed = Model_Prx407_Plan::steps($id, $kind, 'failed');
        $code = (string) ($failed[0]['error_code'] ?? '');

        if ($kind === 'ingest')
        {
            $ready = array_filter(Model_Prx407_Plan::files($id), static fn (array $f): bool => $f['status'] === 'ready');
            $ready === [] ? $this->fail($id, $code ?: 'no_text') : $this->start_facts($plan);
        }
        elseif ($kind === 'facts')
        {
            if ($failed !== [] && Model_Prx407_Plan::steps($id, 'facts', 'done') === []) $this->fail($id, $code);
            else $this->start_fill($plan);
        }
        elseif ($failed !== [] && Model_Prx407_Plan::steps($id, 'fill', 'done') === []) $this->fail($id, $code);
        else
        {
            Model_Prx407_Plan::set_status($id, 'review');
            self::log($id, 'review');
        }
    }

    private function fail(int $id, string $code): void
    {
        Model_Prx407_Plan::set_status($id, 'failed', $code ?: 'job_failed');
        self::log($id, 'failed', ['code' => $code]);
    }

    /** Повтор после сбоя: только то, что не удалось. Готовые чанки и ответы не пересчитываются. */
    public function retry(Prx_Principal $principal, int $id): void
    {
        Prx_Db::transaction(function () use ($principal, $id): void {
            $plan = Policy_Prx407_Plan::require_own($principal, Model_Prx407_Plan::lock($id));
            if (isset(self::CHANNELS[$plan['status']])) throw new Prx407_Error('plan_busy', 409);
            if ($plan['status'] === 'approved') throw new Prx407_Error('plan_approved', 409);
            $failed = Model_Prx407_Plan::steps($id, 'ingest', 'failed');
            if ($failed === [])
            {
                $this->start_facts($plan);
                return;
            }
            Model_Prx407_Plan::delete_steps($id, 'ingest', 'failed');
            Model_Prx407_Plan::set_status($id, 'ingest');
            foreach ($failed as $step)
            {
                $items = json_decode((string) $step['items'], TRUE, 16, JSON_THROW_ON_ERROR);
                Model_Prx407_Plan::set_file($id, (int) $items[0], 'queued', NULL, NULL);
                $this->push($id, (int) $plan['owner_id'], 'ingest', $items);
            }
        });
    }

    /** Досье изменили: пересобрать ячейки, ручные правки сохраняются. Внутри транзакции вызывающего. */
    public function refill(array $plan): void
    {
        $this->start_fill($plan);
        $this->advance((int) $plan['id']);
    }

    // ------------------------------------------------------------ ингест

    private function ingest_input(int $plan, int $no): array
    {
        $file = $this->file($plan, $no);
        return ['format' => $file['format'], 'sha256' => $file['sha256'], 'limits' => [
            'max_file_bytes' => Service_Prx407_Limits::get('max_file_bytes'), 'max_pages' => Service_Prx407_Limits::get('max_pages'),
            'max_text_bytes' => Service_Prx407_Limits::get('max_text_bytes'), 'max_paragraphs' => Service_Prx407_Limits::get('max_paragraphs'),
        ]];
    }

    private function apply_ingest(int $plan, int $no, array $body): ?string
    {
        $rows = [];
        $bytes = 0;
        $raw = $body['paragraphs'] ?? NULL;
        if ( ! is_array($raw) || ! array_is_list($raw)) return 'invalid_result';
        if (count($raw) > Service_Prx407_Limits::get('max_paragraphs')) return 'text_too_large';
        foreach ($raw as $p)
        {
            $text = Service_Prx407_Facts::text($p['text'] ?? NULL, 2000);
            if ($text === NULL) continue;
            $bytes += strlen($text);
            $page = $p['page'] ?? NULL;
            $rows[] = ['no' => count($rows) + 1, 'page' => is_int($page) && $page > 0 ? $page : NULL, 'locator' => Service_Prx407_Facts::text($p['locator'] ?? NULL, 100), 'text' => $text];
        }
        if ($rows === []) return 'no_text';
        if ($bytes > Service_Prx407_Limits::get('max_text_bytes')) return 'text_too_large';
        Model_Prx407_Content::replace_paragraphs($plan, $no, $rows);
        Model_Prx407_Content::replace_chunks($plan, $no, Prx407_Text::chunks($rows));
        $pages = $body['pages'] ?? NULL;
        Model_Prx407_Plan::set_file($plan, $no, 'ready', is_int($pages) && $pages > 0 ? $pages : NULL, NULL);
        return NULL;
    }

    private function file(int $plan, int $no): array
    {
        foreach (Model_Prx407_Plan::files($plan) as $file) if ((int) $file['no'] === $no) return $file;
        throw new Prx407_Error('file_unavailable', 410);
    }

    // ------------------------------------------------------------ факты

    private function start_facts(array $plan): void
    {
        $id = (int) $plan['id'];
        $covered = [];
        foreach (Model_Prx407_Plan::steps($id, 'facts', 'done') as $step)
            foreach (json_decode((string) $step['items'], TRUE, 16, JSON_THROW_ON_ERROR) as [$file, $no]) $covered[$file.':'.$no] = TRUE;
        Model_Prx407_Plan::delete_steps($id, 'facts', 'failed');

        $chunks = Model_Prx407_Content::chunks($id);
        $max = Service_Prx407_Limits::get('max_chunks');
        $warnings = [];
        if (count($chunks) > $max)
        {
            $warnings[] = ['code' => 'chunks_truncated', 'used' => $max, 'total' => count($chunks)];
            $chunks = array_slice($chunks, 0, $max);
        }
        Model_Prx407_Plan::set_warnings($id, $warnings);
        Model_Prx407_Plan::set_status($id, 'facts');
        $todo = [];
        foreach ($chunks as $c) if ( ! isset($covered[$c['file_no'].':'.$c['no']])) $todo[] = [(int) $c['file_no'], (int) $c['no']];
        foreach (array_chunk($todo, self::CHUNKS_PER_STEP) as $items) $this->push($id, (int) $plan['owner_id'], 'facts', $items);
        if ($todo === []) $this->advance($id);
    }

    private function facts_input(int $plan, array $items): array
    {
        $chunks = [];
        foreach ($items as [$file, $no])
        {
            $chunk = Model_Prx407_Content::chunk($plan, $file, $no) ?? throw new Prx407_Error('file_unavailable', 410);
            $paragraphs = Model_Prx407_Content::range($plan, $file, (int) $chunk['first_paragraph'], (int) $chunk['last_paragraph']);
            $chunks[] = ['id' => $file.':'.$no, 'paragraphs' => array_map(static fn (array $p): array => ['no' => (int) $p['no'], 'text' => $p['text']], $paragraphs)];
        }
        return ['chunks' => $chunks, 'embed_rows' => $this->missing_row_texts()];
    }

    private function apply_facts(array $plan, array $step, array $body): ?string
    {
        $id = (int) $plan['id'];
        $facts = $body['facts'] ?? NULL;
        if ( ! is_array($facts)) return 'invalid_result';
        $dropped = 0;
        $read = [];
        foreach ($step['items'] as [$file, $no])
        {
            // Модель не справилась с фрагментом: план строится без него, но человек об этом узнает.
            if ( ! is_array($facts[$file.':'.$no] ?? NULL)) continue;
            $read[] = [$file, $no];
            $chunk = Model_Prx407_Content::chunk($id, $file, $no) ?? throw new Prx407_Error('file_unavailable', 410);
            $texts = array_column(Model_Prx407_Content::range($id, $file, (int) $chunk['first_paragraph'], (int) $chunk['last_paragraph']), 'text', 'no');
            foreach (array_slice($facts[$file.':'.$no], 0, 200) as $raw)
            {
                $fact = Service_Prx407_Facts::check($raw, $file, $texts);
                $fact === NULL ? $dropped++ : Model_Prx407_Content::add_fact($id, $fact);
            }
        }
        $this->save_vectors($id, $body['embeddings'] ?? NULL);
        if ($dropped > 0) self::log($id, 'facts_dropped', ['count' => $dropped]);
        if ($read === []) return 'invalid_result';
        if (count($read) < count($step['items']))
        {
            // За шагом остаётся только прочитанное: «Повторить» поставит остальное заново.
            Model_Prx407_Plan::set_step_items((int) $step['id'], $read);
            $this->warn_unread($id, count($step['items']) - count($read));
        }
        return NULL;
    }

    private function warn_unread(int $id, int $count): void
    {
        $warnings = array_column(self::json(Model_Prx407_Plan::lock($id)['warnings'] ?? NULL), NULL, 'code');
        $warnings['chunks_unread'] = ['code' => 'chunks_unread', 'total' => $count + ($warnings['chunks_unread']['total'] ?? 0)];
        Model_Prx407_Plan::set_warnings($id, array_values($warnings));
    }

    /** @return array<int, array{key:string, text:string}> строки формы без вектора текущей модели */
    private function missing_row_texts(): array
    {
        $model = Service_Prx407_Limits::embedding_model();
        if ($model === '') return [];
        $known = [];
        foreach (Model_Prx407_Content::row_vectors(Service_Prx407_Template::CURRENT) as $v) if ($v['model'] === $model) $known[$v['row_key']] = $v['text_sha256'];
        $out = [];
        foreach ($this->row_texts() as $key => $text) if (($known[$key] ?? '') !== hash('sha256', $text)) $out[] = ['key' => $key, 'text' => $text];
        return $out;
    }

    /** @return array<string, string> */
    private function row_texts(): array
    {
        $template = Service_Prx407_Template::get();
        $terms = self::vocabulary($template->id);
        $out = [];
        foreach ($template->rows as $key => $row)
            if (Service_Prx407_Template::is_editable($row) && ! $row['is_placeholder'])
                $out[$key] = mb_substr($template->path($key).'. '.implode('; ', $terms[$key] ?? []), 0, 1500, 'UTF-8');
        return $out;
    }

    /** @return array<string, string[]> */
    private static function vocabulary(string $template): array
    {
        $out = [];
        foreach (Model_Prx407_Template::vocabulary($template) as $t) $out[(string) $t['row_key']][] = (string) $t['term'];
        foreach ($out as $key => $terms) { sort($terms); $out[$key] = $terms; }
        return $out;
    }

    private function save_vectors(int $plan, $raw): void
    {
        $model = Service_Prx407_Limits::embedding_model();
        // Вектор другой модели несравним: воркер и сайт обязаны говорить об одной.
        if ( ! is_array($raw) || $model === '' || ($raw['model'] ?? NULL) !== $model) return;
        $pack = static function ($v): ?string {
            if ( ! is_array($v) || ! array_is_list($v) || count($v) < 8 || count($v) > 8192) return NULL;
            foreach ($v as $x) if ( ! is_int($x) && ! is_float($x)) return NULL;
            return Service_Prx407_Search::pack($v);
        };
        foreach (is_array($raw['chunks'] ?? NULL) ? $raw['chunks'] : [] as $id => $vector)
            if (preg_match('/\A(\d{1,3}):(\d{1,6})\z/', (string) $id, $m) && ($packed = $pack($vector)) !== NULL) Model_Prx407_Content::set_vector($plan, (int) $m[1], (int) $m[2], $packed, $model);
        $texts = $this->row_texts();
        foreach (is_array($raw['rows'] ?? NULL) ? $raw['rows'] : [] as $key => $vector)
            if (isset($texts[$key]) && ($packed = $pack($vector)) !== NULL)
                Model_Prx407_Content::save_row_vector(Service_Prx407_Template::CURRENT, (string) $key, $model, hash('sha256', $texts[$key]), $packed);
    }

    // ------------------------------------------------------------ заполнение

    private function start_fill(array $plan): void
    {
        $id = (int) $plan['id'];
        $facts = Model_Prx407_Content::facts($id);
        $ids = [];
        foreach (Service_Prx407_Facts::conflicts($facts) as $group) $ids = array_merge($ids, array_column($group, 'id'));
        Model_Prx407_Content::mark_conflicts($id, $ids);

        $dossier = self::dossier($plan);
        if ( ! self::truth($plan['dossier_edited']))
        {
            $dossier = Service_Prx407_Dossier::build($facts, (string) $plan['title']);
            Model_Prx407_Plan::set_dossier($id, $dossier, FALSE);
        }
        $warnings = array_values(array_filter(self::json($plan['warnings']), static fn (array $w): bool => $w['code'] !== 'products_truncated'));
        $total = count($dossier['products']);
        if ($total > Service_Prx407_Dossier::MAX_PRODUCTS) $warnings[] = ['code' => 'products_truncated', 'used' => Service_Prx407_Dossier::MAX_PRODUCTS, 'total' => $total];
        Model_Prx407_Plan::set_warnings($id, $warnings);

        Model_Prx407_Plan::set_status($id, 'fill');
        Model_Prx407_Plan::delete_steps($id, 'fill');
        Model_Prx407_Sheet::clear_auto($id);

        $texts = $this->texts($id);
        $items = $this->select_evidence($id, $dossier, $facts, $texts);
        $cached = Model_Prx407_Sheet::cached($id, array_column($items, 'cache'));
        $checker = $this->checker($texts, $dossier, $facts);
        $columns = array_column(Service_Prx407_Dossier::columns($dossier), 'key');
        $todo = [];
        foreach ($items as $item)
        {
            if ($item['refs'] === []) $this->save_answer($id, $item['row'], $checker->unresolved(['applicable' => NULL, 'executor' => NULL], 'no_data'));
            elseif (isset($cached[$item['cache']])) $this->save_answer($id, $item['row'], $checker->check(Service_Prx407_Template::get()->rows[$item['row']], $columns, self::json($cached[$item['cache']])));
            else $todo[] = $item;
        }
        foreach ($this->batches($todo, $texts) as $batch) $this->push($id, (int) $plan['owner_id'], 'fill', $batch);
        self::log($id, 'fill_planned', ['rows' => count($items), 'llm_rows' => count($todo), 'facts' => count($facts)]);
        if ($todo === []) $this->advance($id);
    }

    /**
     * Источники каждой строки: факты по словам, чанки по словам и векторам, из чанка — лучшие абзацы.
     *
     * @return array<int, array{row:string, refs:string[], cache:string}>
     */
    private function select_evidence(int $id, array $dossier, array $facts, array $texts): array
    {
        $template = Service_Prx407_Template::get();
        $terms = self::vocabulary($template->id);
        $model = Service_Prx407_Limits::embedding_model();
        $vectors = [];
        foreach (Model_Prx407_Content::row_vectors($template->id) as $v) if ($v['model'] === $model) $vectors[$v['row_key']] = $v['vector'];

        $fact_docs = $chunk_docs = $chunks = [];
        foreach ($facts as $f)
            if (in_array($f['type'], array_merge(Service_Prx407_Facts::NUMERIC, ['executor', 'site', 'requirement']), TRUE))
                $fact_docs[$f['id']] = ['text' => $f['subject'].' '.$f['quote'], 'ref' => 'd'.$f['file_no'].':'.$f['paragraph']];
        foreach (Model_Prx407_Content::chunks($id) as $c)
        {
            $text = [];
            for ($no = (int) $c['first_paragraph']; $no <= (int) $c['last_paragraph']; $no++) $text[$no] = $texts['d'.$c['file_no']][$no]['text'] ?? '';
            $key = $c['file_no'].':'.$c['no'];
            $chunks[$key] = ['document' => 'd'.$c['file_no'], 'paragraphs' => $text];
            $chunk_docs[$key] = ['text' => implode("\n", $text), 'vector' => $c['vector'], 'model' => $c['vector_model']];
        }
        $by_fact = new Service_Prx407_Search($fact_docs);
        $by_chunk = new Service_Prx407_Search($chunk_docs);

        $out = [];
        $context = Model_Prx407_Plan::json([self::brief($dossier), Service_Prx407_Dossier::columns($dossier)]);
        foreach ($template->rows as $key => $row)
        {
            if ( ! Service_Prx407_Template::is_editable($row) || $row['is_placeholder']) continue;
            if (Service_Prx407_Dossier::excludes($dossier, $row))
            {
                Model_Prx407_Sheet::save_row($id, $key, FALSE, NULL, NULL, 'auto');
                continue;
            }
            $refs = [];
            foreach ($by_fact->rank($row['title'], $terms[$key] ?? [], NULL, NULL, self::FACTS_PER_ROW) as $fact => $score) $refs[$fact_docs[$fact]['ref']] = TRUE;
            foreach ($by_chunk->rank($row['title'], $terms[$key] ?? [], $vectors[$key] ?? NULL, $model, self::CHUNKS_PER_ROW) as $chunk => $score)
            {
                $paragraphs = array_map(static fn (string $t): array => ['text' => $t], $chunks[$chunk]['paragraphs']);
                $best = array_keys((new Service_Prx407_Search($paragraphs))->rank($row['title'], $terms[$key] ?? [], NULL, NULL, self::PARAGRAPHS_PER_CHUNK));
                foreach ($best as $no) $refs[$chunks[$chunk]['document'].':'.$no] = TRUE;
            }
            $refs = array_keys($refs);
            usort($refs, 'strnatcmp');
            $evidence = implode("\n", array_map(static fn (string $ref): string => $ref.' '.self::paragraph($texts, $ref), $refs));
            $out[] = ['row' => $key, 'refs' => $refs, 'cache' => hash('sha256', implode("\n", [
                $template->id, $key, $row['title'], hash('sha256', $context."\n".$evidence), self::PROMPT_VERSION, Service_Prx407_Limits::model(),
            ]))];
        }
        return $out;
    }

    /** Соседние строки формы ссылаются на одни абзацы: общий блок источников экономит контекст 16k. */
    private function batches(array $items, array $texts): array
    {
        $out = $batch = $used = [];
        $tokens = 0;
        foreach ($items as $item)
        {
            $new = array_diff($item['refs'], array_keys($used));
            $size = array_sum(array_map(static fn (string $ref): int => Prx407_Text::tokens(self::paragraph($texts, $ref)) + 6, $new));
            if ($batch !== [] && (count($batch) >= self::ROWS_PER_BATCH || $tokens + $size > self::EVIDENCE_TOKENS))
            {
                $out[] = $batch;
                $batch = $used = [];
                $tokens = 0;
                $size = array_sum(array_map(static fn (string $ref): int => Prx407_Text::tokens(self::paragraph($texts, $ref)) + 6, $item['refs']));
            }
            $batch[] = $item;
            $used += array_flip($item['refs']);
            $tokens += $size;
        }
        if ($batch !== []) $out[] = $batch;
        return $out;
    }

    private function fill_input(int $id, array $items): array
    {
        $plan = Model_Prx407_Plan::find($id) ?? throw new Prx407_Error('file_unavailable', 410);
        $dossier = self::dossier($plan);
        $template = Service_Prx407_Template::get();
        $texts = $this->texts($id);
        $rows = $evidence = [];
        foreach ($items as $item)
        {
            $row = $template->rows[$item['row']];
            $rows[] = ['key' => $item['row'], 'title' => $template->path($item['row']), 'unit' => Service_Prx407_Template::UNITS[$row['unit']], 'refs' => $item['refs']];
            foreach ($item['refs'] as $ref) $evidence[$ref] = self::paragraph($texts, $ref);
        }
        uksort($evidence, 'strnatcmp');
        return [
            'dossier' => self::brief($dossier),
            'columns' => array_map(static fn (array $c): array => ['key' => $c['key'], 'title' => $c['title']], Service_Prx407_Dossier::columns($dossier)),
            'rows' => $rows,
            'evidence' => array_map(static fn (string $ref, string $text): array => ['ref' => $ref, 'text' => $text], array_keys($evidence), $evidence),
        ];
    }

    private function apply_fill(array $plan, array $items, array $body): ?string
    {
        $id = (int) $plan['id'];
        $answers = $body['answers'] ?? NULL;
        if ( ! is_array($answers)) return 'invalid_result';
        $dossier = self::dossier($plan);
        $texts = $this->texts($id);
        $checker = $this->checker($texts, $dossier, Model_Prx407_Content::facts($id));
        $columns = array_column(Service_Prx407_Dossier::columns($dossier), 'key');
        // Ответ другой версии промпта или модели в кэш не идёт: его ключ врал бы.
        $cacheable = ($body['prompt_version'] ?? NULL) === self::PROMPT_VERSION && ($body['model'] ?? NULL) === self::bare_model();
        foreach ($items as $item)
        {
            $answer = $answers[$item['row']] ?? NULL;
            $this->save_answer($id, $item['row'], $checker->check(Service_Prx407_Template::get()->rows[$item['row']], $columns, $answer));
            if ($cacheable && is_array($answer)) Model_Prx407_Sheet::cache($id, $item['cache'], $answer);
        }
        return NULL;
    }

    private function save_answer(int $id, string $key, array $checked): void
    {
        if (($checked['applicable'] ?? NULL) !== NULL || ($checked['executor'] ?? NULL) !== NULL)
            Model_Prx407_Sheet::save_row($id, $key, $checked['applicable'], $checked['executor'], NULL, 'auto');
        foreach ($checked['cells'] as $col => $cell) Model_Prx407_Sheet::save_cell($id, $key, $col, $cell);
    }

    private function checker(array $texts, array $dossier, array $facts): Service_Prx407_Answers
    {
        return new Service_Prx407_Answers($texts, $dossier['conversion'] ?? [], Service_Prx407_Facts::rivals($facts), Service_Prx407_Facts::executors($facts, $texts));
    }

    /** @return array<string, array<int, array{text:string, page:?int, locator:?string}>> */
    private function texts(int $id): array
    {
        $out = [];
        foreach (Model_Prx407_Content::paragraphs($id) as $p)
            $out['d'.$p['file_no']][(int) $p['no']] = ['text' => (string) $p['text'], 'page' => $p['page'] === NULL ? NULL : (int) $p['page'], 'locator' => $p['locator']];
        return $out;
    }

    private static function paragraph(array $texts, string $ref): string
    {
        [$document, $no] = explode(':', $ref);
        return $texts[$document][(int) $no]['text'] ?? '';
    }

    /** Досье для промпта: только значения, без цитат. */
    private static function brief(array $dossier): array
    {
        return ['name' => $dossier['name']['value'] ?? NULL, 'aircraft_type' => $dossier['aircraft_type']['value'] ?? NULL,
            'platforms' => $dossier['platforms'] ?? [], 'stages' => $dossier['stages'] ?? []];
    }

    private static function bare_model(): string
    {
        $model = Service_Prx407_Limits::model();
        return str_contains($model, '::') ? trim(explode('::', $model, 2)[1]) : $model;
    }

    // ------------------------------------------------------------ уборка

    /** @return array{advanced:int, purged:int, orphans:int, errors:int} */
    public function maintain(): array
    {
        $report = ['advanced' => 0, 'purged' => 0, 'orphans' => 0, 'errors' => 0];
        $guard = static function (string $stage, callable $action) use (&$report): void {
            try { $action(); }
            catch (Throwable $e)
            {
                $report['errors']++;
                Log_Plain::event(Log::ERROR, 'prx407 stage=:stage error_type=:type', [':stage' => $stage, ':type' => get_class($e)]);
            }
        };
        foreach (Model_Prx407_Plan::active_ids(100) as $id) $guard('reconcile', function () use ($id, &$report): void { $this->reconcile($id); $report['advanced']++; });
        foreach (Model_Prx407_Plan::expired_ids(50) as $id) $guard('purge', function () use ($id, &$report): void { $this->purge($id); $report['purged']++; });
        $guard('orphans', static function () use (&$report): void {
            $sweep = Storage::sweep_orphans(self::MODULE, [Model_Prx407_Plan::class, 'referenced_files']);
            $report['orphans'] += $sweep['orphans'];
            $report['errors'] += $sweep['errors'];
        });
        return $report;
    }

    /** Удалить план с файлами и остановить его задачи. */
    public function purge(int $id): void
    {
        foreach (array_keys(self::CHANNELS) as $kind)
            foreach (Model_Prx407_Plan::steps($id, $kind, 'queued') as $step) Service_Prx120_JobQueue::instance()->cancel((int) $step['job_id'], TRUE);
        foreach (Model_Prx407_Plan::files($id) as $file)
            if ( ! Storage::delete_owned((int) $file['file_id'], self::MODULE)) throw new RuntimeException('Хранилище не подтвердило удаление');
        Model_Prx407_Plan::delete($id);
        self::log($id, 'purged');
    }

    private function discard(array $files): void
    {
        foreach ($files as $file)
        {
            try { Storage::delete_owned((int) $file['file_id'], self::MODULE); }
            catch (Throwable $e) { /* сироту удалит следующая уборка */ }
        }
    }

    // ------------------------------------------------------------ общее

    public static function dossier(array $plan): array
    {
        return self::json($plan['dossier']) ?: Service_Prx407_Dossier::build([], (string) $plan['title']);
    }

    public static function json($value): array
    {
        return is_array($value) ? $value : (json_decode((string) $value, TRUE, 32) ?: []);
    }

    public static function truth($value): bool
    {
        return in_array($value, [TRUE, 't', '1', 1, 'true'], TRUE);
    }

    /** Только ID, коды и счётчики: имена файлов, цитаты и названия в журнал не идут. */
    private static function log(int $plan, string $stage, array $extra = []): void
    {
        $line = 'prx407 plan_id=:plan stage=:stage';
        $params = [':plan' => $plan, ':stage' => $stage];
        foreach ($extra as $name => $value) { $line .= ' '.$name.'=:'.$name; $params[':'.$name] = (string) $value; }
        Log_Plain::event(Log::INFO, $line, $params);
    }
}
