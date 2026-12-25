<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Сценарий модуля: загрузка, постановка в очередь prx120, статус, выдача файла
 * воркеру по аренде попытки, приём результата, очистка. SQL — в Model.
 *
 * Поток: UI → submit (файл в prx212 + строка + задача drawing.read) → воркер
 * забирает /file, считает и шлёт /result → UI показывает статус и ссылку на JSON.
 * Ошибки воркера приходят кодами очереди (FAILED_CODES), текст — в UI.
 */
class Service_Prx410_Drawing
{
    const CHANNEL = 'drawing.read';
    const MODULE = 'prx410_drawing_reader';
    /** Ability ACL: вход в модуль и работа с собственными заданиями. */
    const ABILITY = 'prx410.ui';
    const KINDS = ['assembly', 'electrical'];
    /** Коды, которые воркер отдаёт в очередь (handler.py, PERMANENT_CODES и временные). */
    const FAILED_CODES = [
        'worker_config', 'kind_invalid', 'source_invalid', 'profile_invalid', 'file_unavailable',
        'invalid_dxf', 'invalid_pdf', 'vision_config', 'vision_unavailable', 'vision_tiles_failed',
        'pdftoppm_unavailable', 'empty_geometry', 'result_invalid', 'worker_endpoint_unavailable',
        'lease_lost', 'result_unavailable',
    ];

    private Service_Prx120_JobQueue $queue;

    public function __construct()
    {
        $this->queue = Service_Prx120_JobQueue::instance();
    }

    /**
     * Поставить чертёж на чтение.
     *
     * @param  array|NULL $upload  элемент $_FILES['file']
     * @return int ID строки (read_id), по нему воркер адресует файл и результат
     * @throws Prx410_Error
     */
    public function submit(Prx_Actor $actor, $upload, string $kind, string $profile_text): int
    {
        $actor->require(self::ABILITY);
        if ( ! in_array($kind, self::KINDS, TRUE)) throw new Prx410_Error('kind_invalid', 400);
        $profile = self::parse_profile($profile_text);
        [$path, $source, $size] = self::validated_upload($upload);

        if (trim((string) getenv('WORKER_API_TOKEN')) === '') throw new Prx410_Error('worker_not_configured', 503);
        $sha = hash_file('sha256', $path);
        if ($sha === FALSE) throw new Prx410_Error('upload_unavailable', 503);

        // ФС не откатывается вместе с БД: файл сохраняем до транзакции и удаляем при сбое.
        $file_id = Storage::save(
            ['tmp_name' => $path, 'name' => 'drawing.'.$source, 'size' => $size, 'type' => Service_Prx410_Format::mime($source)],
            self::MODULE, $actor->id(), FALSE, Service_Prx410_Limits::get('max_file_bytes'));

        try
        {
            $ttl = Service_Prx410_Limits::get('result_ttl_hours');
            $read_id = Prx_Db::transaction(function () use ($actor, $kind, $source, $file_id, $sha, $ttl, $profile): int {
                $id = Model_Prx410_Read::insert_pending($actor->id(), $kind, $source, $file_id, $sha, $ttl);
                if ($id < 1) throw new RuntimeException('Insert did not return read id');

                $payload = ['read_id' => $id, 'kind' => $kind, 'source' => $source];
                if ($profile !== NULL) $payload['profile'] = $profile;
                $job_id = Service_Prx120_JobQueue::push(self::CHANNEL, $payload, [
                    'module' => self::MODULE,
                    'created_by' => $actor->id(),
                    'max_attempts' => Service_Prx410_Limits::get('max_attempts'),
                    'timeout_sec' => Service_Prx410_Limits::get('task_timeout_sec'),
                ]);
                if ($job_id < 1) throw new RuntimeException('Отсутствует ID задачи');
                Model_Prx410_Read::attach_job($id, $job_id);
                return $id;
            });
        }
        catch (Throwable $e)
        {
            $this->discard($file_id);
            throw $e;
        }

        Log_Plain::event(Log::INFO, 'prx410 read_id=:id stage=queued kind=:kind source=:source',
            [':id' => $read_id, ':kind' => $kind, ':source' => $source]);
        return $read_id;
    }

    /** Строки для списка: администратор видит все, остальные — свои. */
    public function list_for(Prx_Actor $actor): array
    {
        $actor->require(self::ABILITY);
        return $actor->isAdmin()
            ? Model_Prx410_Read::list_recent(50)
            : Model_Prx410_Read::list_by_author($actor->id(), 50);
    }

    /**
     * Состояние задания для владельца. Статус берётся из очереди prx120.
     *
     * @return array{read: array, state: string, attempt: int, error_code: ?string}
     */
    public function status(Prx_Actor $actor, int $id): array
    {
        $row = $this->owned($actor, $id);
        $job = $row['job_id'] ? $this->queue->get((int) $row['job_id']) : NULL;
        $state = Prx120_JobOutcome::stopped_as($job)
            ?? (['pending' => 'queued', 'processing' => 'running', 'done' => 'succeeded'][$job['status'] ?? ''] ?? 'failed');
        // Задача закрыта успехом, а результата нет: это сбой модуля, а не успех.
        if ($state === 'succeeded' && $row['result_file_id'] === NULL) $state = 'failed';
        $error_code = NULL;
        if ($state === 'failed')
        {
            $error_code = $job !== NULL && ($job['status'] ?? '') === 'done'
                ? 'result_unavailable'
                : Prx120_JobOutcome::failure_code($job, self::FAILED_CODES);
        }

        return [
            'read' => $row,
            'state' => $state,
            'attempt' => (int) ($job['attempts'] ?? 0),
            'error_code' => $error_code,
        ];
    }

    /** JSON результата для владельца. */
    public function result_json(Prx_Actor $actor, int $id): string
    {
        $row = $this->owned($actor, $id);
        if ($row['result_file_id'] === NULL) throw new Prx410_Error('result_unavailable', 409);
        $json = Storage::read_owned((int) $row['result_file_id'], self::MODULE, Service_Prx410_Limits::get('max_result_bytes'));
        if ($json === NULL) throw new Prx410_Error('result_unavailable', 503);
        return $json;
    }

    /** Файл для воркера. Аренда: задача в processing и номер попытки совпадает. */
    public function read_source(int $id, int $attempt): array
    {
        $row = $this->lease($id, $attempt);
        $bytes = Storage::read_owned((int) $row['file_id'], self::MODULE, Service_Prx410_Limits::get('max_file_bytes'));
        if ($bytes === NULL || ! hash_equals($row['file_sha256'], hash('sha256', $bytes)))
            throw new Prx410_Error('file_unavailable', 410);
        return ['bytes' => $bytes, 'source' => $row['source']];
    }

    /**
     * Приём drawing-result.v1 от воркера. Повтор после потери ответа заменяет
     * прежний файл результата, а не плодит сирот.
     *
     * @param array $body тело запроса {"result": <drawing-result.v1>}
     */
    public function store_result(int $id, int $attempt, array $body): void
    {
        $row = $this->lease($id, $attempt);
        $result = $body['result'] ?? NULL;
        $summary = self::validate_result($result);

        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($json) > Service_Prx410_Limits::get('max_result_bytes'))
            throw new Prx410_Error('result_too_large', 413);

        // text/plain: в allowlist prx212 нет application/json; put() не принимает свой лимит размера.
        $file_id = Storage::put($json, 'drawing-result.json', self::MODULE, (int) $row['created_by'], FALSE, 'text/plain');
        try
        {
            $this->lease($id, $attempt);
            $updated = Model_Prx410_Read::set_result($id, $file_id, json_encode($summary, JSON_THROW_ON_ERROR));
            if ($updated !== 1) throw new Prx410_Error('lease_lost', 409);
        }
        catch (Throwable $e)
        {
            $this->discard($file_id);
            throw $e;
        }

        if ($row['result_file_id'] !== NULL) $this->discard((int) $row['result_file_id']);
        Log_Plain::event(Log::INFO, 'prx410 read_id=:id stage=stored entities=:n', [':id' => $id, ':n' => $summary['entities']]);
    }

    /**
     * Проверка контракта на границе: полная схема — у воркера (validate),
     * здесь — форма и маркер версии, чтобы чужой JSON не лёг как результат.
     *
     * @return array сводка для списка
     */
    public static function validate_result($result): array
    {
        if ( ! is_array($result) || ($result['schema'] ?? NULL) !== 'drawing-result.v1')
            throw new Prx410_Error('result_invalid', 400);
        foreach (['sheets', 'entities', 'relations', 'warnings'] as $key)
        {
            if ( ! isset($result[$key]) || ! is_array($result[$key]) || ! array_is_list($result[$key]))
                throw new Prx410_Error('result_invalid', 400);
        }
        return [
            'kind' => (string) ($result['kind'] ?? ''),
            'sheets' => count($result['sheets']),
            'entities' => count($result['entities']),
            'relations' => count($result['relations']),
            'warnings' => count($result['warnings']),
        ];
    }

    /**
     * Очистка: истёкшие строки вместе с файлами, затем сироты в prx212.
     *
     * @return array{purged: int, orphans: int, errors: int}
     */
    public function purge(): array
    {
        $report = ['purged' => 0, 'orphans' => 0, 'errors' => 0];
        foreach (Model_Prx410_Read::expired(100) as $row)
        {
            $id = (int) $row['id'];
            try
            {
                $files = array_filter([(int) $row['file_id'], $row['result_file_id'] === NULL ? 0 : (int) $row['result_file_id']]);
                foreach ($files as $file_id)
                {
                    if ( ! Storage::delete_owned($file_id, self::MODULE)) throw new RuntimeException('Файл не удалён');
                }
                Model_Prx410_Read::delete_one($id);
                $report['purged']++;
            }
            catch (Throwable $e)
            {
                $report['errors']++;
                Log_Plain::event(Log::ERROR, 'prx410 read_id=:id stage=purge error_type=:type', [':id' => $id, ':type' => get_class($e)]);
            }
        }

        $sweep = Storage::sweep_orphans(self::MODULE, static fn (array $ids): array => Model_Prx410_Read::referenced_files($ids));
        $report['orphans'] += $sweep['orphans'];
        $report['errors'] += $sweep['errors'];
        return $report;
    }

    /** Строка, видимая актору; иначе 404 (чужой ID не раскрываем). */
    private function owned(Prx_Actor $actor, int $id): array
    {
        $actor->require(self::ABILITY);
        $row = Model_Prx410_Read::find($id);
        if ( ! $row || strtotime((string) $row['expires_at']) <= time() || ! Policy_Prx410_Read::can_view($actor, $row))
            throw new Prx410_Error('not_found', 404);
        return $row;
    }

    private function lease(int $id, int $attempt): array
    {
        $row = Model_Prx410_Read::find($id);
        if ( ! $row || strtotime((string) $row['expires_at']) <= time()) throw new Prx410_Error('not_found', 404);
        if ($row['job_id'] === NULL) throw new Prx410_Error('lease_lost', 409);
        $job = $this->queue->get((int) $row['job_id']);
        if ( ! $job || ($job['channel'] ?? '') !== self::CHANNEL || ($job['status'] ?? '') !== 'processing'
            || (int) ($job['attempts'] ?? 0) !== $attempt)
            throw new Prx410_Error('lease_lost', 409);
        return $row;
    }

    /** Профиль: пусто — профиль по умолчанию воркера; иначе JSON-объект в пределах лимита. */
    public static function parse_profile(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') return NULL;
        if (strlen($text) > Service_Prx410_Limits::get('max_profile_bytes'))
            throw new Prx410_Error('profile_too_large', 413);
        try
        {
            $data = json_decode($text, TRUE, 16, JSON_THROW_ON_ERROR);
        }
        catch (JsonException)
        {
            throw new Prx410_Error('profile_invalid', 400);
        }
        if ( ! is_array($data) || array_is_list($data)) throw new Prx410_Error('profile_invalid', 400);
        return $data;
    }

    /** @return array{0: string, 1: string, 2: int} путь, формат ('pdf'|'dxf'), размер */
    private static function validated_upload($file): array
    {
        $error = is_array($file) ? ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], TRUE)) throw new Prx410_Error('file_too_large', 413);
        if (in_array($error, [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], TRUE))
            throw new Prx410_Error('upload_unavailable', 503);
        if ($error !== UPLOAD_ERR_OK || ! is_string($file['tmp_name'] ?? NULL) || ! is_uploaded_file($file['tmp_name']))
            throw new Prx410_Error('file_required', 400);

        $path = $file['tmp_name'];
        $size = filesize($path);
        if ($size === FALSE) throw new Prx410_Error('upload_unavailable', 503);
        if ($size < 1 || $size > Service_Prx410_Limits::get('max_file_bytes')) throw new Prx410_Error('file_too_large', 413);

        $head = (string) file_get_contents($path, FALSE, NULL, 0, Service_Prx410_Format::HEAD_BYTES);
        $source = Service_Prx410_Format::detect($head);
        if ($source === NULL) throw new Prx410_Error('format_unsupported', 415);
        return [$path, $source, $size];
    }

    private function discard(int $file_id): void
    {
        try
        {
            if (Storage::delete_owned($file_id, self::MODULE)) return;
        }
        catch (Throwable)
        {
            // Не заменяем исходную ошибку; ID попадёт в лог как след для уборки.
        }
        Log_Plain::event(Log::ERROR, 'prx410 stage=discard file_id=:id', [':id' => $file_id]);
    }
}
