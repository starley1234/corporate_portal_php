<?php defined('SYSPATH') or die('No direct script access.');

/**
 * ИИ-разбор входящих.
 *
 * Границы модуля:
 *  - читает текст через публичный метод prx390 и карточку через prx391;
 *  - пишет только свои прогоны и предложения;
 *  - в карточку попадает лишь через `apply_analysis()` prx391 после «Применить».
 *
 * Модель обязана быть локальной (`allowed_providers`). Проверка выполняется
 * ДО постановки задачи в очередь.
 */
class Service_Prx392_Analysis
{
    protected static $_config;

    public static function config($key = NULL, $default = NULL)
    {
        if (self::$_config === NULL)
        {
            self::$_config = Kohana::$config->load('prx392_analysis')->as_array();
        }

        if ($key === NULL)
        {
            return self::$_config;
        }

        return array_key_exists($key, self::$_config) ? self::$_config[$key] : $default;
    }

    public static function profiles()
    {
        return self::config('profiles', []);
    }

    public static function profile($code)
    {
        $all = self::profiles();

        return $all[$code] ?? NULL;
    }

    /** Проверка allowlist до очереди. Возвращает провайдера. */
    public static function provider_for_model($model)
    {
        $model = trim((string) $model);
        $pos = strpos($model, '::');
        $provider = $pos === FALSE ? '' : substr($model, 0, $pos);
        $allowed = self::config('allowed_providers', ['local']);

        if ($provider === '' OR ! in_array($provider, $allowed, TRUE))
        {
            throw new RuntimeException('Провайдер модели "'.$provider.'" не разрешён для документов (только '.implode(', ', $allowed).')');
        }

        return $provider;
    }

    // ------------------------------------------------------------------
    // Постановка в очередь
    // ------------------------------------------------------------------

    public static function queue($document_id, $message_id, ?Prx_Actor $actor = NULL, $profile_code = 'classify_extract_v1', bool $restart = FALSE)
    {
        ($actor ?? Prx_Actor::guest())->require('prx392.run');

        return self::_queue($document_id, $message_id, $profile_code, $restart, $actor);
    }

    /**
     * Автоматический запуск от локального cron (prx391 documents:auto) —
     * как prx390 scan_folder_automatically: ACL не проверяется, потому что
     * действуют от имени планировщика, а не пользователя.
     */
    public static function queue_automatically($document_id, $message_id, $profile_code = 'classify_extract_v1', bool $restart = FALSE)
    {
        return self::_queue($document_id, $message_id, $profile_code, $restart);
    }

    private static function _queue($document_id, $message_id, $profile_code = 'classify_extract_v1', bool $restart = FALSE, ?Prx_Actor $actor = NULL)
    {
        $document_id = (int) $document_id;
        $message_id = (int) $message_id;
        $profile = self::profile($profile_code);
        if ( ! $profile)
        {
            throw new InvalidArgumentException('Профиль анализа не найден: '.$profile_code);
        }

        $document = Service_Prx391_Documents::document($document_id, $actor);
        if ( ! $document)
        {
            throw new InvalidArgumentException('Документ не найден');
        }

        $text = Service_Prx390_Intake::analysis_input($message_id);
        if ( ! $text OR (int) $text['chars'] < 40)
        {
            throw new RuntimeException('У документа нет распознанного текста — сначала дождитесь doc.normalize');
        }

        self::provider_for_model($profile['model']);
        $input_hash = md5($text['text']."\n".$profile_code.'|'.$profile['model'].'|'.$profile['prompt_version'].'|'.$profile['schema_version']);

        // Прогон и запись в prx120 фиксируются вместе; параллельные клики
        // для одного документа не должны создавать две задачи.
        return Prx_Db::transaction(function () use ($document_id, $message_id, $profile_code, $profile, $restart, $input_hash, $actor) {
            self::_row('SELECT pg_advisory_xact_lock(392, '.$document_id.')');
            $existing = self::_row("
                SELECT * FROM prx_392_runs
                WHERE document_id = ".$document_id." AND profile = :profile
                  ".($restart ? '' : 'AND input_hash = :input_hash')."
                ORDER BY id DESC LIMIT 1
            ", [
                ':profile'    => $profile_code,
                ':input_hash' => $input_hash,
            ]);
            if ($existing)
            {
                $job = !empty($existing['job_id']) ? Service_Prx120_JobQueue::instance()->get((int) $existing['job_id']) : NULL;
                $payload = $job['payload'] ?? [];
                if (is_string($payload)) $payload = json_decode($payload, TRUE);
                if ((!$restart && $existing['status'] === 'ready') || ($job && $job['channel'] === 'doc.analyze'
                    && (int) ($payload['run_id'] ?? 0) === (int) $existing['id']
                    && in_array($job['status'], ['pending', 'processing'], TRUE)))
                {
                    return (int) $existing['id'];
                }
                if ($restart) $existing = NULL;
            }
            if ($existing)
            {
                self::_exec("UPDATE prx_392_runs SET status = 'queued', job_id = NULL, error = NULL,
                    started_at = NULL, finished_at = NULL WHERE id = ".(int) $existing['id']);
                $run = $existing;
            }

            else
            {
                // Явный повтор — отдельный прогон, старое предложение не перезаписывается.
                if ($restart) $input_hash = md5($input_hash.'|'.bin2hex(random_bytes(16)));
                $run = self::_row("
                    INSERT INTO prx_392_runs
                        (document_id, message_id, profile, model, prompt_version, schema_version, input_hash, status, created_by)
                    VALUES (
                        ".$document_id.", ".$message_id.", :profile, :model,
                        :prompt_version, :schema_version,
                        :input_hash, 'queued', ".self::_int_or_null($actor ? $actor->id() : NULL)."
                    )
                    RETURNING id
                ", [
                    ':profile'        => $profile_code,
                    ':model'          => $profile['model'],
                    ':prompt_version' => $profile['prompt_version'],
                    ':schema_version' => $profile['schema_version'],
                    ':input_hash'     => $input_hash,
                ]);

            }

            $run_id = (int) $run['id'];

            $job_id = Service_Prx120_JobQueue::push('doc.analyze', [
                'run_id' => $run_id,
                'document_id' => $document_id,
                'profile' => $profile_code,
            ], [
                'module' => 'prx392',
                'priority' => 40,
                'max_attempts' => 2,
                'timeout_sec' => 900,
                'created_by' => ($actor ? $actor->id() : 0),
            ]);

            self::_exec("UPDATE prx_392_runs SET job_id = ".(int) $job_id." WHERE id = ".$run_id);

            return $run_id;
        });
    }


    public static function document_progress(int $id, ?Prx_Actor $actor = NULL): array
    {
        if (!Service_Prx391_Documents::document($id, $actor)) throw new InvalidArgumentException('Документ не найден');
        $runs = self::runs_for_document($id, 1);
        $run = $runs[0] ?? NULL;
        if (!$run) return ['found' => FALSE, 'status' => 'none'];
        $base = ['run_id' => (int) $run['id'], 'run_status' => $run['status']];
        $queue = Service_Prx120_JobQueue::instance();
        $job = !empty($run['job_id']) ? $queue->get((int) $run['job_id']) : NULL;
        $payload = $job['payload'] ?? [];
        if (is_string($payload)) $payload = json_decode($payload, TRUE);
        if (!$job || $job['channel'] !== 'doc.analyze' || (int) ($payload['run_id'] ?? 0) !== (int) $run['id'])
            return $base + ['found' => TRUE, 'status' => 'failed', 'error' => 'Задача анализа отсутствует в очереди. Повторите запуск.'];
        $status = $queue->status_of((int) $run['job_id']);
        if (in_array($run['status'], ['queued', 'running'], TRUE) && $status['status'] === 'done')
            $status = array_merge($status, ['status' => 'failed', 'error' => 'Воркер завершил задачу, но результат анализа не принят. Проверьте callback и токен.']);
        return $base + $status;
    }

    public static function queue_for_document($document_id, ?Prx_Actor $actor = NULL, bool $restart = FALSE)
    {
        ($actor ?? Prx_Actor::guest())->require('prx392.run');
        $document = Service_Prx391_Documents::document($document_id, $actor);
        if ( ! $document)
        {
            throw new InvalidArgumentException('Документ не найден');
        }
        if (empty($document['source_message_id']))
        {
            throw new RuntimeException('У документа нет конверта prx390');
        }

        return self::queue($document_id, (int) $document['source_message_id'], $actor, 'classify_extract_v1', $restart);
    }

    // ------------------------------------------------------------------
    // Контракт воркера
    // ------------------------------------------------------------------

    public static function input_for_worker($run_id)
    {
        $run = self::run($run_id);
        if ( ! $run)
        {
            throw new InvalidArgumentException('Прогон не найден');
        }
        if (in_array($run['status'], ['ready', 'failed'], TRUE))
        {
            return ['done' => TRUE, 'status' => $run['status']];
        }

        $profile = self::profile($run['profile']);
        if ( ! $profile)
        {
            throw new RuntimeException('Профиль анализа не найден');
        }
        self::provider_for_model($run['model']);

        $document = Service_Prx391_Documents::document_for_processing((int) $run['document_id']);
        if ( ! $document)
        {
            throw new RuntimeException('Документ не найден');
        }

        $max = (int) self::config('max_input_chars', 60000);
        $text_row = Service_Prx390_Intake::analysis_input((int) $run['message_id'], $max);
        if ( ! $text_row)
        {
            throw new RuntimeException('Текст документа не найден');
        }

        $text = (string) $text_row['text'];
        if (mb_strlen($text) > $max)
        {
            $text = mb_substr($text, 0, $max)."\n\n[... текст обрезан ...]";
        }

        $types = [];
        foreach (array_slice(Service_Prx391_Documents::types(), 0, (int) self::config('max_types_in_prompt', 30)) as $type)
        {
            $types[] = $type['code'].' — '.$type['title'];
        }

        $meta = [
            'reg_no' => $document['reg_no'],
            'subject' => $document['subject'],
            'received_at' => $document['received_at'],
            'sender' => $document['sender_name'] ?: $document['correspondent_name'],
            'type' => $document['type_code'] ?: 'other',
            'attachments' => isset($document['message']['files']) ? count($document['message']['files']) : 0,
        ];

        $user = strtr($profile['user'], [
            '{{types}}' => implode("\n", $types),
            '{{meta}}' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            '{{text}}' => $text,
        ]);

        return [
            'done' => FALSE,
            'run_id' => (int) $run['id'],
            'profile' => $run['profile'],
            'model' => $run['model'],
            'temperature' => (float) $profile['temperature'],
            'max_tokens' => (int) $profile['max_tokens'],
            // JSON mode is advisory: workers fall back to a plain request when
            // the local OpenAI-compatible server does not support it. This
            // reduces malformed model replies without making server support a
            // prerequisite for the document-analysis queue.
            'response_format' => $profile['response_format'] ?? NULL,
            'messages' => [
                ['role' => 'system', 'content' => $profile['system']],
                ['role' => 'user', 'content' => $user],
            ],
            'schema_version' => $profile['schema_version'],
        ];
    }

    public static function store_result($run_id, array $data)
    {
        $run = self::run($run_id);
        if ( ! $run)
        {
            throw new InvalidArgumentException('Прогон не найден');
        }
        if ($run['status'] === 'ready')
        {
            return self::latest_suggestion((int) $run['document_id']);
        }

        $raw = $data['result'] ?? NULL;
        if (is_string($raw))
        {
            $raw = json_decode($raw, TRUE);
        }
        if ( ! is_array($raw))
        {
            self::_fail_run($run_id, 'Модель вернула не JSON');

            throw new InvalidArgumentException('Пустой или невалидный ответ модели');
        }

        try
        {
            $normalized = self::normalize_result($raw);
        }
        catch (Exception $e)
        {
            self::_fail_run($run_id, $e->getMessage());

            throw $e;
        }

        $payload = json_encode(
            $normalized,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        $suggestion = self::_row("
            INSERT INTO prx_392_suggestions (run_id, document_id, payload, confidence, status)
            VALUES (
                ".(int) $run_id.", ".(int) $run['document_id'].",
                CAST(:payload AS jsonb),
                ".self::_num_or_null($normalized['type_confidence']).", 'proposed'
            )
            ON CONFLICT (run_id) DO UPDATE SET payload = EXCLUDED.payload, confidence = EXCLUDED.confidence
            RETURNING id
        ", [':payload' => $payload]);

        self::_exec("
            UPDATE prx_392_runs
            SET status = 'ready', tokens = ".self::_int_or_null($data['tokens'] ?? NULL).",
                duration_ms = ".self::_int_or_null($data['duration_ms'] ?? NULL).",
                finished_at = now(), error = NULL
            WHERE id = ".(int) $run_id."
        ");

        if ( ! empty($run['job_id']) AND class_exists('Service_Prx120_JobQueue'))
        {
            try
            {
                Service_Prx120_JobQueue::instance()->mark_delivered((int) $run['job_id'], 'analysis ready');
            }
            catch (Exception $e)
            {
                Log::instance()->add(Log::WARNING, 'prx392: mark_delivered не удался: :e', [':e' => $e->getMessage()]);
            }
        }

        $document = Service_Prx391_Documents::document_for_processing((int) $run['document_id']);
        Event::publish('prx392.analysis.ready', [
            'document_id' => (int) $run['document_id'],
            'run_id' => (int) $run_id,
            'suggestion_id' => (int) $suggestion['id'],
            'reg_no' => $document['reg_no'] ?? '',
            'confidence' => $normalized['type_confidence'],
            'href' => '/prx391_documents/'.(int) $run['document_id'],
        ], (int) ($run['created_by'] ?? 0) ?: NULL);

        return self::suggestion((int) $suggestion['id']);
    }

    /**
     * Нормализация ответа модели. Публичная — для стенда и тестов.
     */
    public static function normalize_result(array $raw)
    {
        $types = [];
        foreach (Service_Prx391_Documents::types() as $type)
        {
            $types[$type['code']] = TRUE;
        }

        $type = trim((string) ($raw['type'] ?? ''));
        if ($type === '' OR ! isset($types[$type]))
        {
            $type = 'other';
        }

        $confidence = self::_confidence($raw['type_confidence'] ?? 0);
        if ($type === 'other')
        {
            $confidence = min($confidence, 0.500);
        }

        $allowed = [
            'correspondent_name' => 255,
            'sender_inn' => 12,
            'outbound_no' => 120,
            'outbound_date' => 10,
            'contract_no' => 120,
            'amount' => 32,
            'deadline_hint_days' => 5,
            'deadline_hint_unit' => 12,
        ];

        $fields = [];
        $raw_fields = isset($raw['fields']) && is_array($raw['fields']) ? $raw['fields'] : [];
        foreach ($allowed as $name => $max_len)
        {
            $item = $raw_fields[$name] ?? NULL;
            $value = '';
            $quote = '';
            $conf = 0.0;

            if (is_array($item))
            {
                $value = $item['value'] ?? '';
                $quote = $item['quote'] ?? '';
                $conf = self::_confidence($item['confidence'] ?? 0);
            }
            elseif (is_scalar($item))
            {
                $value = $item;
            }

            if (is_array($value))
            {
                $value = '';
            }
            $value = trim(strip_tags((string) $value));
            $quote = trim(strip_tags((string) $quote));

            if ($name === 'sender_inn')
            {
                $value = preg_replace('/\D+/', '', $value);
                if ($value !== '' AND ! in_array(strlen($value), [10, 12], TRUE))
                {
                    $conf = 0.0;
                }
            }
            elseif ($name === 'outbound_date')
            {
                $dt = DateTimeImmutable::createFromFormat('Y-m-d', $value);
                if ( ! $dt OR $dt->format('Y-m-d') !== $value)
                {
                    $value = '';
                    $conf = 0.0;
                }
            }
            elseif ($name === 'amount')
            {
                $value = str_replace([' ', "\xc2\xa0", ','], ['', '', '.'], $value);
                if ($value !== '' AND ! is_numeric($value))
                {
                    $value = '';
                    $conf = 0.0;
                }
            }
            elseif ($name === 'deadline_hint_days')
            {
                $value = preg_replace('/\D+/', '', $value);
                if ($value !== '')
                {
                    $value = (string) min(365, max(1, (int) $value));
                }
            }
            elseif ($name === 'deadline_hint_unit')
            {
                $value = strtolower($value);
                if ( ! in_array($value, ['calendar', 'business', ''], TRUE))
                {
                    $value = '';
                }
            }

            $value = mb_substr($value, 0, $max_len);
            $quote = mb_substr($quote, 0, 500);
            $fields[$name] = ['value' => $value, 'quote' => $quote, 'confidence' => $conf];
        }

        $summary = trim(strip_tags((string) ($raw['summary'] ?? '')));
        $summary = mb_substr($summary, 0, 2000);

        $risk = isset($raw['risk']) && is_array($raw['risk']) ? $raw['risk'] : [];
        $level = (string) ($risk['level'] ?? 'low');
        if ( ! in_array($level, ['low', 'medium', 'high'], TRUE))
        {
            $level = 'low';
        }
        $reasons = [];
        foreach ((array) ($risk['reasons'] ?? []) as $reason)
        {
            $reason = trim(strip_tags((string) $reason));
            if ($reason !== '')
            {
                $reasons[] = mb_substr($reason, 0, 300);
            }
            if (count($reasons) >= 5)
            {
                break;
            }
        }

        $findings = [];
        foreach ((array) ($raw['findings'] ?? []) as $finding)
        {
            if ( ! is_array($finding))
            {
                continue;
            }
            $kind = preg_replace('/[^a-z_]/', '', strtolower((string) ($finding['kind'] ?? 'note')));
            $text = trim(strip_tags((string) ($finding['text'] ?? '')));
            if ($text !== '')
            {
                $findings[] = ['kind' => $kind ?: 'note', 'text' => mb_substr($text, 0, 400)];
            }
            if (count($findings) >= 10)
            {
                break;
            }
        }

        $filled = 0;
        foreach ($fields as $f)
        {
            $filled += $f['value'] === '' ? 0 : 1;
        }
        if ($summary === '' AND $filled === 0)
        {
            throw new InvalidArgumentException('В ответе модели нет ни полей, ни краткого содержания');
        }

        return [
            'type' => $type,
            'type_confidence' => $confidence,
            'fields' => $fields,
            'summary' => $summary,
            'risk' => ['level' => $level, 'reasons' => $reasons],
            'findings' => $findings,
            'schema_version' => 'doc_card_v1',
        ];
    }

    // ------------------------------------------------------------------
    // Проверка человеком
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    // Чтение (делегирует в Runs — см. Service/Prx392/Runs.php)
    // ------------------------------------------------------------------

    public static function latest_for_document($document_id)
    {
        return Service_Prx392_Runs::latest_for_document($document_id);
    }

    public static function latest_suggestion($document_id)
    {
        return Service_Prx392_Runs::latest_suggestion($document_id);
    }

    public static function proposals($limit = 50)
    {
        return Service_Prx392_Runs::proposals($limit);
    }

    public static function runs_for_document($document_id, $limit = 10)
    {
        return Service_Prx392_Runs::runs_for_document($document_id, $limit);
    }

    public static function runs($limit = 50)
    {
        return Service_Prx392_Runs::runs($limit);
    }

    public static function run($id)
    {
        return Service_Prx392_Runs::run($id);
    }

    public static function suggestion($id)
    {
        return Service_Prx392_Runs::suggestion($id);
    }

    public static function stats()
    {
        return Service_Prx392_Runs::stats();
    }

    public static function accept($suggestion_id, array $overrides = [], ?Prx_Actor $actor = NULL)
    {
        ($actor ?? Prx_Actor::guest())->require('prx392.run');
        $suggestion = self::suggestion($suggestion_id);
        if ( ! $suggestion)
        {
            throw new InvalidArgumentException('Предложение не найдено');
        }
        if ( ! in_array($suggestion['status'], ['proposed', 'edited'], TRUE))
        {
            throw new RuntimeException('Предложение уже обработано');
        }

        $payload = $suggestion['payload'];
        if ( ! empty($overrides['type']))
        {
            $payload['type'] = (string) $overrides['type'];
        }
        if (isset($overrides['summary']))
        {
            $payload['summary'] = (string) $overrides['summary'];
        }
        foreach ((array) ($overrides['fields'] ?? []) as $key => $value)
        {
            if ( ! isset($payload['fields'][$key]) OR ! is_array($payload['fields'][$key]))
            {
                $payload['fields'][$key] = ['value' => '', 'quote' => '', 'confidence' => 0];
            }
            $payload['fields'][$key]['value'] = (string) $value;
        }

        $result = Service_Prx391_Documents::apply_analysis((int) $suggestion['document_id'], $payload, (int) $suggestion_id, $actor, ! empty($overrides['overwrite']));

        self::_exec("
            UPDATE prx_392_suggestions
            SET status = :status,
                reviewed_by = ".self::_int_or_null($actor ? $actor->id() : NULL).",
                reviewed_at = now()
            WHERE id = ".(int) $suggestion_id."
        ", [':status' => empty($overrides) ? 'accepted' : 'edited']);

        return $result;
    }

    public static function reject($suggestion_id, ?Prx_Actor $actor = NULL, $note = '')
    {
        ($actor ?? Prx_Actor::guest())->require('prx392.run');
        $suggestion = self::suggestion($suggestion_id);
        if ( ! $suggestion)
        {
            throw new InvalidArgumentException('Предложение не найдено');
        }

        if ( ! Service_Prx391_Documents::document((int) $suggestion['document_id'], $actor))
            throw new InvalidArgumentException('Документ не найден');

        self::_exec("
            UPDATE prx_392_suggestions
            SET status = 'rejected', reviewed_by = ".self::_int_or_null($actor ? $actor->id() : NULL).", reviewed_at = now()
            WHERE id = ".(int) $suggestion_id."
        ");

        return TRUE;
    }

    // ------------------------------------------------------------------
    // Внутреннее
    // ------------------------------------------------------------------

    protected static function _fail_run($run_id, $error)
    {
        self::_exec("
            UPDATE prx_392_runs SET status = 'failed', error = :error, finished_at = now()
            WHERE id = ".(int) $run_id."
        ", [':error' => $error]);
    }

    protected static function _confidence($value)
    {
        $value = (float) $value;
        if ($value < 0)
        {
            return 0.0;
        }
        if ($value > 1)
        {
            return 1.0;
        }

        return round($value, 3);
    }

    // ------------------------------------------------------------------
    // Мини-слой БД
    // ------------------------------------------------------------------

    protected static function _int_or_null($value)
    {
        return ($value === NULL OR $value === '') ? 'NULL' : (string) (int) $value;
    }

    protected static function _num_or_null($value)
    {
        return ($value === NULL OR $value === '') ? 'NULL' : (string) (float) $value;
    }

    protected static function _row($sql, array $params = [])
    {
        return Prx_Db::one($sql, $params);
    }

    protected static function _all($sql, array $params = [])
    {
        return Prx_Db::select($sql, $params);
    }

    protected static function _exec($sql, array $params = [])
    {
        return Prx_Db::execute($sql, $params);
    }
}