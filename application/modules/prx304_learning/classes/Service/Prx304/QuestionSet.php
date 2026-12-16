<?php defined('SYSPATH') or die('No direct script access.');
class Service_Prx304_QuestionSet
{
    public const CHANNEL = 'learning.questions.generate';
    public const MODULE = 'prx304';
    public const SCOPE = Policy_Prx304_QuestionSet::SCOPE;
    public const MAX_RESULT_BYTES = 1048576;
    private array $config;
    public function __construct() { $this->config = (array) Kohana::$config->load('prx304_learning')->as_array(); }

    public function submit(Prx_Principal $principal, string $key, $body, $upload = NULL): int
    {
        $owner = Policy_Prx304_QuestionSet::ownerId($principal);
        if ( ! preg_match('/\A'.Prx_Idempotency::KEY_PATTERN.'\z/', $key)) throw new Prx304_Error('invalid_idempotency_key', 400);
        if (trim((string) getenv('WORKER_API_TOKEN')) === '') throw new Prx304_Error('worker_not_configured', 503);
        $options = self::request_options($body, $this->config);
        if ($upload !== NULL) $source = self::validate_upload($upload, $this->config);
        else {
            $text = is_array($body) ? ($body['source_text'] ?? NULL) : NULL;
            if ( ! is_string($text) || trim($text) === '' || ! mb_check_encoding($text, 'UTF-8')) throw new Prx304_Error('source_required', 400);
            if (mb_strlen($text, 'UTF-8') > $this->config['max_text_chars']) throw new Prx304_Error('source_too_large', 413);
            $source = ['bytes' => $text, 'type' => 'text'];
        }
        $sha = hash('sha256', $source['bytes']);
        try { $file_id = Storage::put($source['bytes'], 'source.'.($source['type'] === 'pdf' ? 'pdf' : ($source['type'] === 'docx' ? 'docx' : 'txt')), self::MODULE, NULL, FALSE, $source['type'] === 'pdf' ? 'application/pdf' : 'application/octet-stream'); }
        catch (Storage_Exception $e) { throw new Prx304_Error('storage_unavailable', 503); }
        $idempotency_hash = hash('sha256', $key);
        try { $idem = Prx_Idempotency::begin(self::SCOPE, (string) $owner, $key, hash('sha256', $sha.json_encode($options))); }
        catch (Throwable $e) { self::discard($file_id); throw $e; }
        if ($idem['state'] !== Prx_Idempotency::STATE_NEW) {
            self::discard($file_id);
            if ($idem['state'] === Prx_Idempotency::STATE_REPLAY) {
                $replayed = (int) ($idem['result']['job_id'] ?? 0);
                if ($replayed < 1) throw new Prx304_Error('idempotency_conflict', 409);
                return $replayed;
            }
            throw new Prx304_Error($idem['state'] === Prx_Idempotency::STATE_CONFLICT ? 'idempotency_conflict' : 'idempotency_key_expired', 409);
        }
        try {
            $job_id = (int) Service_Prx120_JobQueue::push(self::CHANNEL, ['question_count' => $options['question_count'], 'difficulty' => $options['difficulty']], ['module' => self::MODULE, 'max_attempts' => (int) $this->config['max_attempts'], 'timeout_sec' => (int) $this->config['timeout_sec']]);
            if ($job_id < 1) throw new RuntimeException('job_not_created');
            Model_Prx304_QuestionSet::insert(['job_id' => $job_id, 'owner_id' => $owner, 'file_id' => $file_id, 'source_type' => $source['type'], 'request_key' => $idempotency_hash, 'ttl_hours' => (int) $this->config['ttl_hours']]);
            Prx_Idempotency::finish((int) $idem['id'], ['job_id' => $job_id]);
        } catch (Throwable $e) { Prx_Idempotency::abort(); self::discard($file_id); throw $e; }
        Log_Plain::event(Log::INFO, 'prx304 job_id=:id stage=queued source=:type', [':id' => $job_id, ':type' => $source['type']]);
        return $job_id;
    }

    public function status(Prx_Principal $principal, int $id): array
    {
        $owner = Policy_Prx304_QuestionSet::ownerId($principal);
        $row = Model_Prx304_QuestionSet::owned($id, $owner);
        if ( ! $row) throw new Prx304_Error('not_found', 404);
        $job = Service_Prx120_JobQueue::instance()->get($id);
        $state = in_array($row['status'], ['succeeded','failed'], TRUE) ? $row['status'] : (Prx120_JobOutcome::stopped_as($job) ?? ['pending' => 'queued', 'processing' => 'running', 'done' => 'succeeded'][$job['status'] ?? ''] ?? 'failed');
        $out = ['job_id' => $id, 'status' => $state, 'expires_at' => gmdate('c', strtotime($row['expires_at']))];
        if ($state === 'succeeded') $out['result'] = json_decode($row['result'], TRUE, 32, JSON_THROW_ON_ERROR);
        if ($state === 'failed') $out['error'] = ['code' => $row['error_code'] ?: Prx120_JobOutcome::failure_code($job, ['source_unavailable','invalid_document','ocr_unavailable','ocr_config','llm_config','llm_unavailable','generation_invalid','insufficient_source','worker_config','worker_endpoint_unavailable','worker_auth','lease_lost'])];
        return $out;
    }

    public function recent(Prx_Principal $principal, int $limit = 10): array
    {
        $owner = Policy_Prx304_QuestionSet::ownerId($principal);
        $rows = Model_Prx304_QuestionSet::recent($owner, $limit);
        foreach ($rows as &$row) {
            $job = Service_Prx120_JobQueue::instance()->get((int) $row['job_id']);
            $row['status'] = in_array($row['status'], ['succeeded','failed'], TRUE)
                ? $row['status']
                : (Prx120_JobOutcome::stopped_as($job) ?? ['pending' => 'queued', 'processing' => 'running', 'done' => 'succeeded'][$job['status'] ?? ''] ?? 'failed');
        }
        unset($row);
        return $rows;
    }

    public function read_input(int $id, int $attempt): array
    {
        $row = self::lease($id, $attempt); $bytes = Storage::read_owned((int) $row['source_file_id'], self::MODULE, (int) $this->config['max_upload_bytes'] + (int) $this->config['max_text_chars'] * 4);
        if ($bytes === NULL) throw new Prx304_Error('source_unavailable', 410);
        return ['source_type' => $row['source_type'], 'source_base64' => base64_encode($bytes)];
    }

    public function store_result(int $id, int $attempt, array $body): array
    {
        $row = self::lease($id, $attempt);
        if (isset($body['error_code'])) {
            $code = (string) $body['error_code'];
            if ( ! in_array($code, ['source_unavailable','invalid_document','ocr_unavailable','ocr_config','llm_config','llm_unavailable','generation_invalid','insufficient_source','worker_config','worker_endpoint_unavailable'], TRUE)) $code = 'generation_invalid';
            Model_Prx304_QuestionSet::set_failed($id, $code); self::discard((int) $row['source_file_id']); return ['status' => 'failed'];
        }
        $result = self::validate_result($body['result'] ?? NULL, (int) ($body['question_count'] ?? 0));
        Model_Prx304_QuestionSet::set_result($id, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        self::discard((int) $row['source_file_id']);
        return ['status' => 'succeeded'];
    }

    public function purge(): array
    {
        $removed = 0; $errors = 0;
        foreach (Model_Prx304_QuestionSet::expired(200) as $row) {
            try {
                if ( ! self::discard((int) $row['source_file_id'])) { $errors++; continue; }
                Model_Prx304_QuestionSet::delete_expired((int) $row['job_id']); $removed++;
            } catch (Throwable $e) { $errors++; }
        }
        return ['removed' => $removed, 'errors' => $errors];
    }

    public static function request_options($body, array $config): array
    {
        if ( ! is_array($body)) throw new Prx304_Error('invalid_request', 400);
        $count = $body['question_count'] ?? 10;
        $difficulty = $body['difficulty'] ?? 'mixed';
        if ( ! is_int($count) || $count < 1 || $count > (int) $config['max_questions']) throw new Prx304_Error('invalid_question_count', 400);
        if ( ! in_array($difficulty, ['easy','medium','hard','mixed'], TRUE)) throw new Prx304_Error('invalid_difficulty', 400);
        return ['question_count' => $count, 'difficulty' => $difficulty];
    }
    public static function validate_result($result, int $expected): array
    {
        if ( ! is_array($result) || ! isset($result['questions']) || ! is_array($result['questions']) || count($result['questions']) < 1 || count($result['questions']) !== $expected) throw new Prx304_Error('generation_invalid', 422);
        $questions = [];
        foreach ($result['questions'] as $q) {
            if ( ! is_array($q)) throw new Prx304_Error('generation_invalid', 422);
            $question = self::plain($q['question'] ?? NULL, 1000); $answerIndex = $q['correct_option'] ?? NULL;
            $options = $q['options'] ?? NULL;
            if ($question === NULL || ! is_array($options) || count($options) < 3 || count($options) > 6 || ! is_int($answerIndex) || $answerIndex < 1 || $answerIndex > count($options)) throw new Prx304_Error('generation_invalid', 422);
            $clean = []; foreach ($options as $option) { $value = self::plain($option, 500); if ($value === NULL) throw new Prx304_Error('generation_invalid', 422); $clean[] = $value; }
            if (count(array_unique(array_map('mb_strtolower', $clean))) !== count($clean)) throw new Prx304_Error('generation_invalid', 422);
            $answer = self::plain($q['answer'] ?? $clean[$answerIndex - 1], 500);
            if ($answer !== $clean[$answerIndex - 1]) throw new Prx304_Error('generation_invalid', 422);
            $questions[] = ['question' => $question, 'options' => $clean, 'correct_option' => $answerIndex, 'answer' => $answer,
                'explanation' => self::plain($q['explanation'] ?? '', 1000) ?? ''];
        }
        return ['questions' => $questions];
    }
    private static function plain($value, int $max): ?string
    {
        if ( ! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) return NULL;
        $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags($value)));
        return $value !== '' && mb_strlen($value, 'UTF-8') <= $max ? $value : NULL;
    }
    private static function validate_upload($upload, array $config): array
    {
        if ( ! is_array($upload)) throw new Prx304_Error('file_required', 400);
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], TRUE)) throw new Prx304_Error('file_too_large', 413);
        if ($error !== UPLOAD_ERR_OK || ! is_string($upload['tmp_name'] ?? NULL) || ! is_uploaded_file($upload['tmp_name'])) throw new Prx304_Error('file_required', 400);
        $size = filesize($upload['tmp_name']);
        if ($size === FALSE) throw new Prx304_Error('upload_unavailable', 503);
        if ($size > (int) $config['max_upload_bytes']) throw new Prx304_Error('file_too_large', 413);
        $bytes = file_get_contents($upload['tmp_name']);
        if ($bytes === FALSE) throw new Prx304_Error('upload_unavailable', 503);
        $name = strtolower((string) ($upload['name'] ?? ''));
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
        if (str_ends_with($name, '.pdf') && $mime === 'application/pdf' && str_starts_with($bytes, '%PDF-')) $type = 'pdf';
        elseif (str_ends_with($name, '.docx') && in_array($mime, ['application/zip','application/vnd.openxmlformats-officedocument.wordprocessingml.document'], TRUE) && str_starts_with($bytes, "PK\x03\x04")) $type = 'docx';
        else throw new Prx304_Error('unsupported_file_type', 415);
        return ['bytes' => $bytes, 'type' => $type];
    }
    private static function lease(int $id, int $attempt): array
    {
        $row = Model_Prx304_QuestionSet::for_worker($id); $job = Service_Prx120_JobQueue::instance()->get($id);
        if ( ! $row || ! $job || ($job['status'] ?? '') !== 'processing' || (int) ($job['attempts'] ?? 0) !== $attempt) throw new Prx304_Error('lease_lost', 409);
        return $row;
    }
    private static function discard(int $id): bool
    {
        try { return Storage::delete_owned($id, self::MODULE); }
        catch (Throwable $e) { Log_Plain::event(Log::WARNING, 'prx304 source cleanup failed type=:type', [':type' => get_class($e)]); return FALSE; }
    }
}
