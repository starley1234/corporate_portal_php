<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Классификация заявки хелпдеска: постановка, статус, приём результата, TTL.
 *
 * Путь: клиент → submit() → вход (текст + срезы) в prx212, задача в prx120
 * (payload пустой) → воркер `helpdesk.classify` берёт вход по аренде
 * (read_input) → LLM выбирает НОМЕР варианта в каждом срезе → store_result()
 * переводит номера в названия (Service_Prx452_Assignment). Текст заявки не
 * хранится в очереди и в таблице модуля и не пишется в лог.
 */
class Service_Prx452_Classification
{
    const CHANNEL = 'helpdesk.classify';
    const MODULE = 'prx452';
    const SCOPE = 'prx452.classify';
    /**
     * Терминальные коды воркера: только они попадают в БД и клиенту, любая
     * другая строка становится job_failed (Prx120_JobOutcome::reported_code).
     */
    const FAILED_CODES = [
        'classification_incomplete', 'llm_config', 'llm_unavailable', 'file_unavailable',
        'worker_auth', 'worker_endpoint_unavailable', 'worker_config', 'lease_lost',
        'invalid_result', 'invalid_attempt', 'method_not_allowed', 'input_too_large',
    ];
    /** Предел ответа воркера: номера вариантов и учёт токенов, не текст. */
    const MAX_RESULT_BYTES = 1048576;

    private Service_Prx120_JobQueue $queue;

    public function __construct()
    {
        // JobQueue::push, INSERT и ключ идемпотентности — одно соединение default.
        $this->queue = Service_Prx120_JobQueue::instance();
    }

    /** Срезы по умолчанию — для справочника API и страницы. */
    public static function default_slices(): array
    {
        return Service_Prx452_Limits::default_slices();
    }

    /** Проверить тело запроса (см. Service_Prx452_Request) с лимитами модуля. */
    public static function input($body): array
    {
        return Service_Prx452_Request::normalize($body, Service_Prx452_Limits::all(), [self::class, 'default_slices']);
    }

    public function submit(Prx_Principal $principal, string $key, $body): int
    {
        $owner = Policy_Prx452_Classification::ownerId($principal);
        if ( ! preg_match('/'.Prx_Idempotency::KEY_PATTERN.'/', $key))
            throw new Prx452_Error('invalid_idempotency_key', 400);
        return $this->register($owner, $key, self::input($body));
    }

    private function register(int $owner, string $key, array $input): int
    {
        if (trim((string) getenv('WORKER_API_TOKEN')) === '') throw new Prx452_Error('worker_not_configured', 503);
        $sha = Service_Prx452_Request::fingerprint($input);
        $json = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        try {
            $file_id = Storage::put($json, 'ticket.txt', self::MODULE, NULL, FALSE, 'text/plain');
        } catch (Storage_Exception $e) {
            Log_Plain::event(Log::ERROR, 'prx452 stage=store_input error_type=:type', [':type' => get_class($e)]);
            throw new Prx452_Error('storage_unavailable', 503);
        }
        try {
            $idem = Prx_Idempotency::begin(self::SCOPE, (string) $owner, $key, $sha);
        } catch (Throwable $e) {
            $this->discard($file_id);
            throw $e;
        }

        if ($idem['state'] !== Prx_Idempotency::STATE_NEW)
        {
            $this->discard($file_id);
            if ($idem['state'] === Prx_Idempotency::STATE_REPLAY)
            {
                $job_id = (int) ($idem['result']['job_id'] ?? 0);
                if ($job_id < 1) throw new Prx452_Error('idempotency_conflict', 409);
                return $job_id;
            }
            throw new Prx452_Error($idem['state'] === Prx_Idempotency::STATE_CONFLICT ? 'idempotency_conflict' : 'idempotency_key_expired', 409);
        }

        try {
            $job_id = (int) Service_Prx120_JobQueue::push(self::CHANNEL, [], [
                'module' => self::MODULE,
                'max_attempts' => Service_Prx452_Limits::get('max_attempts'),
                'timeout_sec' => Service_Prx452_Limits::get('task_timeout_sec'),
                // Правило prx120: без visitor_id задача не попадает в «Мои задачи» и бюджет.
                'visitor_id' => Visitor::uid(),
            ]);
            if ($job_id < 1) throw new RuntimeException('Отсутствует ID задачи');
            Model_Prx452_Classification::insert([
                'job_id' => $job_id, 'owner_id' => $owner, 'file_id' => $file_id,
                'request_key' => hash('sha256', $key), 'input_sha256' => $sha,
                'ticket_id' => $input['ticket_id'], 'slices_count' => count($input['category_slices']),
                'ttl_hours' => Service_Prx452_Limits::get('result_ttl_hours'),
            ]);
            Prx_Idempotency::finish((int) $idem['id'], ['job_id' => $job_id]);
        } catch (Prx120_Budget_Exception $e) {
            // Бюджет токенов исчерпан: снимаем вход и ключ — после пополнения тот же ключ пройдёт.
            Prx_Idempotency::abort();
            $this->discard($file_id);
            throw new Prx452_Error('budget_exceeded', 429);
        } catch (Throwable $e) {
            Prx_Idempotency::abort();
            $this->discard($file_id);
            throw $e;
        }
        Log_Plain::event(Log::INFO, 'prx452 job_id=:id stage=queued slices=:n', [':id' => $job_id, ':n' => count($input['category_slices'])]);
        return $job_id;
    }

    /**
     * Статус для владельца. Результат — ровно контракт клиента:
     * `result: {ticket_id, assigned_categories: [{slice_id, slice_name, selected_category}]}`.
     */
    public function status(Prx_Principal $principal, int $id): array
    {
        $owner = Policy_Prx452_Classification::ownerId($principal);
        $row = Model_Prx452_Classification::owned($id, $owner);
        if ( ! $row) throw new Prx452_Error('not_found', 404);

        $job = $this->queue->get($id);
        $state = $this->public_status((string) $row['status'], $job);
        $result = self::decode($row['result']);
        $response = [
            'job_id' => $id,
            'status' => $state,
            'attempt' => (int) ($job['attempts'] ?? 0),
            'ticket_id' => (int) $row['ticket_id'],
            'slices_count' => (int) $row['slices_count'],
            'result' => $state === 'succeeded' ? $result : NULL,
            'expires_at' => gmdate('c', strtotime($row['expires_at'])),
        ];
        if ($state === 'failed') $response['error'] = ['code' => $row['error_code'] ?: self::error_code($job)];
        return $response;
    }

    /** Последние задания сотрудника (страница). */
    public function recent(Prx_Actor $actor, int $limit = 10): array
    {
        $owner = Policy_Prx452_Classification::ownerId($actor);
        return array_map(static fn (array $row): array => [
            'job_id' => (int) $row['job_id'], 'ticket_id' => (int) $row['ticket_id'],
            'slices_count' => (int) $row['slices_count'], 'status' => (string) $row['status'],
            'error_code' => $row['error_code'], 'created_at' => (string) $row['created_at'],
        ], Model_Prx452_Classification::recent($owner, $limit));
    }

    private function public_status(string $db_status, ?array $job): string
    {
        if (in_array($db_status, ['succeeded', 'failed'], TRUE)) return $db_status;
        if ( ! $job) return 'queued';
        // failed очереди — финал: «queued» обещал бы владельцу повтор, которого не будет.
        return Prx120_JobOutcome::stopped_as($job)
            ?? ['pending' => 'queued', 'processing' => 'running', 'done' => 'running'][$job['status'] ?? ''] ?? 'queued';
    }

    public static function error_code(?array $job): string
    {
        return Prx120_JobOutcome::failure_code($job, self::FAILED_CODES);
    }

    /** Вход для воркера по аренде: {ticket_id, content, category_slices}. */
    public function read_input(int $id, int $attempt): array
    {
        return $this->read_input_row($this->check_lease($id, $attempt));
    }

    /**
     * Результат воркера: `{"picks": [{"slice_id", "option"}], "usage"?}` или
     * `{"error_code": "..."}`. Неполный выбор — failed/classification_incomplete:
     * отдавать клиенту ответ без части срезов нельзя (контракт — все срезы).
     */
    public function store_result(int $id, int $attempt, array $body): array
    {
        $row = $this->check_lease($id, $attempt);
        $error_code = $body['error_code'] ?? NULL;
        if ($error_code !== NULL && $error_code !== '')
        {
            $code = Prx120_JobOutcome::reported_code($error_code, self::FAILED_CODES);
            Model_Prx452_Classification::set_failed($id, $code);
            return ['status' => 'failed', 'error_code' => $code];
        }
        if ( ! isset($body['picks']) || ! is_array($body['picks']) || ! array_is_list($body['picks']))
            throw new Prx452_Error('invalid_result', 400);

        $input = $this->read_input_row($row);
        $built = Service_Prx452_Assignment::build($input['category_slices'], $body['picks']);
        if ($built['missing'] !== [])
        {
            Model_Prx452_Classification::set_failed($id, 'classification_incomplete');
            Log_Plain::event(Log::WARNING, 'prx452 job_id=:id stage=store missing=:n', [':id' => $id, ':n' => count($built['missing'])]);
            return ['status' => 'failed', 'error_code' => 'classification_incomplete', 'missing_slice_ids' => $built['missing']];
        }
        $result = ['ticket_id' => (int) $input['ticket_id'], 'assigned_categories' => $built['assigned']];
        Model_Prx452_Classification::set_result($id, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        Log_Plain::event(Log::INFO, 'prx452 job_id=:id stage=succeeded', [':id' => $id]);
        return ['status' => 'succeeded'];
    }

    private function read_input_row(array $row): array
    {
        $bytes = Storage::read_owned((int) $row['file_id'], self::MODULE, Service_Prx452_Limits::max_body_bytes() * 2);
        $input = is_string($bytes) ? json_decode($bytes, TRUE) : NULL;
        if ( ! is_array($input) || ! hash_equals((string) $row['input_sha256'], Service_Prx452_Request::fingerprint($input)))
            throw new Prx452_Error('file_unavailable', 410);
        return $input;
    }

    private function check_lease(int $id, int $attempt): array
    {
        $row = Model_Prx452_Classification::for_worker($id);
        if ( ! $row) throw new Prx452_Error('not_found', 404);
        $job = $this->queue->get($id);
        if ( ! $job || $job['channel'] !== self::CHANNEL || $job['status'] !== 'processing' || (int) $job['attempts'] !== $attempt)
            throw new Prx452_Error('lease_lost', 409);
        return $row;
    }

    private static function decode($value): ?array
    {
        if (is_array($value)) return $value;
        if ( ! is_string($value) || $value === '') return NULL;
        $decoded = json_decode($value, TRUE);
        return is_array($decoded) ? $decoded : NULL;
    }

    public function purge(): array
    {
        $report = ['purged' => 0, 'orphans' => 0, 'errors' => 0];
        foreach (Model_Prx452_Classification::expired(100) as $row)
        {
            $id = (int) $row['job_id'];
            // Задача ещё ждёт или выполняется — вход ей нужен, доберём позже.
            $job = $this->queue->get($id);
            if ($job !== NULL && in_array((string) $job['status'], ['pending', 'processing'], TRUE)) continue;
            try {
                if ((int) $row['file_id'] > 0) Storage::delete_owned((int) $row['file_id'], self::MODULE);
                Model_Prx452_Classification::delete_expired($id);
                $report['purged']++;
            } catch (Throwable $e) {
                $report['errors']++;
                Log_Plain::event(Log::ERROR, 'prx452 job_id=:id stage=purge error_type=:type', [':id' => $id, ':type' => get_class($e)]);
            }
        }
        $sweep = Storage::sweep_orphans(self::MODULE, [Model_Prx452_Classification::class, 'referenced_files']);
        $report['orphans'] += $sweep['orphans'];
        $report['errors'] += $sweep['errors'];
        return $report;
    }

    private function discard(int $file_id): void
    {
        try { if (Storage::delete_owned($file_id, self::MODULE)) return; } catch (Throwable $e) {}
        Log_Plain::event(Log::ERROR, 'prx452 stage=discard file_id=:id', [':id' => $file_id]);
    }
}
