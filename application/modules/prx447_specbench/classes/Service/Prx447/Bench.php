<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Стенд разбора спецификаций: прогоны (один PDF) и этапы.
 *
 *   pages    — PNG страниц для просмотра (запускается сам при загрузке);
 *   ocr      — текст движком: prx400 (как сейчас), pdf_layout, tesseract (psm,
 *              plain|layout), remote;
 *   template — шаблон prx400 (авто, из библиотеки или черновик JSON) поверх
 *              готового OCR-этапа, с трассировкой строк;
 *   llm      — строки моделью: text (по OCR), vision (по картинке), hybrid.
 *
 * Каждый этап — задача prx120 канала specbench.run; результат — JSON-артефакт
 * prx212. Этапы не меняются: новый запуск = новый этап, старые остаются для
 * сравнения. Протокол воркера — Service_Prx447_Worker.
 */
final class Service_Prx447_Bench
{
    public const MODULE = 'prx447';
    public const CHANNEL = 'specbench.run';

    public const KINDS = ['pages', 'ocr', 'template', 'llm'];
    public const ENGINES = [
        'prx400' => 'Как prx400 (текстовый слой или tesseract psm 3)',
        'pdf_layout' => 'Текстовый слой PDF с координатами (колонки сохранены)',
        'tesseract' => 'Tesseract с координатами слов',
        'remote' => 'Внешний OCR-шлюз (OCR_SERVICE_URL)',
    ];
    public const PSM = [
        3 => '3 — авто, блоки (как prx400)',
        4 => '4 — одна колонка текста переменного размера',
        6 => '6 — единый блок текста (таблицы)',
        11 => '11 — разреженный текст',
        12 => '12 — разреженный текст + OSD',
    ];
    public const TEXT_MODES = ['layout' => 'по геометрии, колонки пробелами', 'plain' => 'порядок чтения OCR'];
    public const LLM_MODES = [
        'text' => 'Текст OCR → модель',
        'vision' => 'Картинка страницы → модель',
        'hybrid' => 'Картинка + текст OCR → модель',
    ];
    public const STATUSES = ['queued', 'running', 'done', 'failed'];

    /** Коды, которые воркер вправе сообщить (зеркало REPORTED_CODES handler.py). */
    public const FAILED_CODES = [
        'invalid_pdf', 'encrypted_pdf', 'page_limit', 'result_too_large', 'no_text',
        'ocr_config', 'ocr_unavailable', 'ocr_auth', 'ocr_rejected', 'ocr_invalid_response',
        'ocr_incomplete', 'ocr_page_failed', 'file_unavailable', 'render_unavailable',
        'source_missing', 'template_missing', 'llm_config', 'bad_payload',
    ];

    private const MAX_PROMPT_EXTRA = 2000;

    // ------------------------------------------------------------------
    // Прогоны

    public function recent(Prx_Actor $actor, int $limit = 50): array
    {
        Policy_Prx447_Bench::require_view($actor);

        return Model_Prx447_Run::recent($limit);
    }

    /** Загрузить PDF → прогон + этап «страницы». */
    public function create(Prx_Actor $actor, $upload, string $title): int
    {
        $user = Policy_Prx447_Bench::require_run($actor);
        self::require_worker();
        [$file, $name] = self::validated_upload($upload);
        $sha = hash_file('sha256', $file['tmp_name']);
        if ($sha === FALSE) throw new Prx447_Error('upload_unavailable', 503);
        $title = mb_substr(trim(preg_replace('/\s+/u', ' ', $title) ?? ''), 0, 255);

        $file_id = self::save_upload($file);
        try {
            $run_id = Prx_Db::transaction(static function () use ($user, $title, $name, $file_id, $sha, $file, $actor): int {
                $run = Model_Prx447_Run::insert($user, $title !== '' ? $title : $name, $name, $file_id, $sha, (int) $file['size']);
                self::enqueue($actor, (int) $run['id'], 'pages', 'Страницы (PNG)', [], NULL, NULL, []);

                return (int) $run['id'];
            });
        } catch (Throwable $e) {
            self::discard([$file_id]);
            throw self::queue_error($e);
        }
        Log_Plain::event(Log::INFO, 'prx447 run=:r stage=created', [':r' => $run_id]);
        $this->prune($user);

        return $run_id;
    }

    /** Карточка прогона: этапы (со сверкой с очередью), страницы, опции форм. */
    public function card(Prx_Actor $actor, int $run_id): array
    {
        Policy_Prx447_Bench::require_view($actor);
        $run = self::run($run_id);
        $stages = self::reconcile(Model_Prx447_Stage::for_run($run_id));

        return [
            'run' => $run,
            'stages' => array_map([self::class, 'present'], $stages),
            'pages' => array_map(static fn (array $p): array => [
                'page' => (int) $p['page'], 'width' => (int) $p['width'], 'height' => (int) $p['height'],
            ], Model_Prx447_Page::for_run($run_id)),
            'templates' => self::template_options(),
            'template_library' => self::template_library(),
            'can_run' => $actor->can(Policy_Prx447_Bench::RUN_ACL),
            'can_delete' => $actor->can(Policy_Prx447_Bench::RUN_ACL) && (int) $run['owner_id'] === $actor->id(),
        ];
    }

    /** Этапы для опроса страницей (статусы без перезагрузки). */
    public function stages(Prx_Actor $actor, int $run_id): array
    {
        Policy_Prx447_Bench::require_view($actor);
        self::run($run_id);

        return array_map([self::class, 'present'], self::reconcile(Model_Prx447_Stage::for_run($run_id)));
    }

    public function delete(Prx_Actor $actor, int $run_id): void
    {
        $files = Prx_Db::transaction(static function () use ($actor, $run_id): array {
            $run = Model_Prx447_Run::lock($run_id);
            if ($run === NULL) throw new Prx447_Error('not_found', 404);
            Policy_Prx447_Bench::require_owner($actor, $run);
            $files = array_merge([(int) $run['file_id']], Model_Prx447_Page::files_for_run($run_id), Model_Prx447_Stage::files_for_run($run_id));
            Model_Prx447_Run::delete($run_id);

            return $files;
        });
        self::discard($files);
        Log_Plain::event(Log::INFO, 'prx447 run=:r stage=deleted', [':r' => $run_id]);
    }

    // ------------------------------------------------------------------
    // Этапы

    /** Запустить этап по форме страницы; возвращает ID этапа. */
    public function launch(Prx_Actor $actor, int $run_id, array $form): int
    {
        Policy_Prx447_Bench::require_run($actor);
        self::require_worker();
        $run = self::run($run_id);
        $kind = (string) ($form['kind'] ?? '');
        [$label, $params, $source, $template_id, $extra] = match ($kind) {
            'pages' => ['Страницы (PNG)', [], NULL, NULL, []],
            'ocr' => self::ocr_stage($form),
            'template' => self::template_stage($run_id, $form),
            'llm' => self::llm_stage($run_id, $form),
            default => throw new Prx447_Error('stage_invalid', 400),
        };

        try {
            return Prx_Db::transaction(static function () use ($actor, $run, $kind, $label, $params, $source, $template_id, $extra): int {
                $locked = Model_Prx447_Run::lock((int) $run['id']);
                if ($locked === NULL) throw new Prx447_Error('not_found', 404);
                if (Model_Prx447_Stage::count_for_run((int) $run['id']) >= Service_Prx447_Limits::get('max_stages'))
                    throw new Prx447_Error('too_many_stages', 409);
                Model_Prx447_Run::touch((int) $run['id']);

                return self::enqueue($actor, (int) $run['id'], $kind, $label, $params, $source, $template_id, $extra);
            });
        } catch (Throwable $e) {
            throw self::queue_error($e);
        }
    }

    /** Результат этапа (JSON-артефакт) — сырой текст для страницы. */
    public function stage_json(Prx_Actor $actor, int $stage_id): string
    {
        Policy_Prx447_Bench::require_view($actor);
        $stage = Model_Prx447_Stage::get($stage_id);
        if ($stage === NULL OR (string) $stage['status'] !== 'done' OR (int) ($stage['result_file_id'] ?? 0) <= 0)
            throw new Prx447_Error('not_found', 404);
        $json = self::read((int) $stage['result_file_id'], Service_Prx447_Limits::get('max_result_bytes'));
        if ($json === NULL) throw new Prx447_Error('file_unavailable', 410);

        return $json;
    }

    public function page_png(Prx_Actor $actor, int $run_id, int $page): string
    {
        Policy_Prx447_Bench::require_view($actor);
        $row = Model_Prx447_Page::get($run_id, $page);
        if ($row === NULL) throw new Prx447_Error('not_found', 404);
        $png = self::read((int) $row['file_id'], Service_Prx447_Limits::get('max_page_bytes'));
        if ($png === NULL) throw new Prx447_Error('file_unavailable', 410);

        return $png;
    }

    public function pdf(Prx_Actor $actor, int $run_id): array
    {
        Policy_Prx447_Bench::require_view($actor);
        $run = self::run($run_id);
        $pdf = self::read((int) $run['file_id'], Service_Prx447_Limits::get('max_pdf_bytes'));
        if ($pdf === NULL) throw new Prx447_Error('file_unavailable', 410);

        return [$run, $pdf];
    }

    // ------------------------------------------------------------------
    // Параметры этапов (белые списки — зеркало engines.py / llm.py)

    /** @return array{0: string, 1: array, 2: null, 3: null, 4: array} */
    public static function ocr_stage(array $form): array
    {
        $engine = (string) ($form['engine'] ?? '');
        if ( ! isset(self::ENGINES[$engine])) throw new Prx447_Error('stage_invalid', 400);
        $params = ['engine' => $engine];
        $label = 'OCR · '.$engine;
        if ($engine === 'tesseract')
        {
            $psm = (string) ($form['psm'] ?? '6');
            $mode = (string) ($form['text_mode'] ?? 'layout');
            if ( ! preg_match('/\A[0-9]{1,2}\z/', $psm) OR ! isset(self::PSM[(int) $psm]) OR ! isset(self::TEXT_MODES[$mode]))
                throw new Prx447_Error('stage_invalid', 400);
            $params += ['psm' => (int) $psm, 'text_mode' => $mode];
            $label .= ' · psm '.$psm.' · '.$mode;
        }

        return [$label, $params, NULL, NULL, []];
    }

    /** @return array{0: string, 1: array, 2: int, 3: ?string, 4: array} */
    public static function template_stage(int $run_id, array $form): array
    {
        $source = self::source($run_id, $form, ['ocr', 'llm']);
        $library = self::library();
        $draft = trim((string) ($form['template_json'] ?? ''));
        $template_id = trim((string) ($form['template_id'] ?? ''));
        $extra = ['templates' => $library];
        if ($draft !== '')
        {
            $tpl = self::draft($draft);
            $extra['template'] = $tpl;
            $extra['templates'][] = $tpl;
            $label = 'Шаблон · черновик '.$tpl['template_id'];
            $template_id = (string) $tpl['template_id'];
            $params = ['draft' => TRUE];
        }
        elseif ($template_id !== '')
        {
            $tpl = self::library_get($library, $template_id);
            $extra['template'] = $tpl;
            $label = 'Шаблон · '.$template_id;
            $params = ['draft' => FALSE];
        }
        else
        {
            $label = 'Шаблон · авто-детекция';
            $template_id = NULL;
            $params = ['draft' => FALSE];
        }

        return [$label.' ← #'.$source, $params, $source, $template_id, $extra];
    }

    /** @return array{0: string, 1: array, 2: ?int, 3: ?string, 4: array} */
    public static function llm_stage(int $run_id, array $form): array
    {
        $mode = (string) ($form['mode'] ?? '');
        if ( ! isset(self::LLM_MODES[$mode])) throw new Prx447_Error('stage_invalid', 400);
        $source = $mode === 'vision' ? NULL : self::source($run_id, $form, ['ocr']);
        $template_id = trim((string) ($form['template_id'] ?? ''));
        $extra = [];
        if ($template_id !== '') $extra['template'] = self::library_get(self::library(), $template_id);
        $prompt = trim(str_replace("\r\n", "\n", (string) ($form['prompt_extra'] ?? '')));
        if (mb_strlen($prompt) > self::MAX_PROMPT_EXTRA) throw new Prx447_Error('stage_invalid', 400);
        $params = ['mode' => $mode, 'prompt_extra' => $prompt];

        return ['LLM · '.$mode.($template_id !== '' ? ' · '.$template_id : '').($source !== NULL ? ' ← #'.$source : ''),
            $params, $source, $template_id !== '' ? $template_id : NULL, $extra];
    }

    /** Этап-источник: этого прогона, нужного вида, готов. */
    private static function source(int $run_id, array $form, array $kinds): int
    {
        $raw = (string) ($form['source_stage_id'] ?? '');
        if ( ! preg_match('/\A[1-9][0-9]{0,17}\z/', $raw)) throw new Prx447_Error('source_required', 400);
        $stage = Model_Prx447_Stage::get((int) $raw);
        if ($stage === NULL OR (int) $stage['run_id'] !== $run_id OR ! in_array($stage['kind'], $kinds, TRUE))
            throw new Prx447_Error('source_required', 400);
        if ((string) $stage['status'] !== 'done') throw new Prx447_Error('source_not_ready', 409);

        return (int) $stage['id'];
    }

    /** Черновик шаблона: JSON-объект, проверка prx400, код — с суффиксом .draft (не спорит с библиотекой). */
    public static function draft(string $json): array
    {
        if (strlen($json) > Service_Prx447_Limits::get('max_template_bytes')) throw new Prx447_Error('template_too_large', 413);
        try {
            $data = json_decode($json, TRUE, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new Prx447_Error('template_json_invalid', 400);
        }
        if ( ! is_array($data) OR array_is_list($data)) throw new Prx447_Error('template_json_invalid', 400);
        $code = preg_replace('/[^a-z0-9_.-]+/', '_', strtolower(trim((string) ($data['template_id'] ?? 'bench')))) ?: 'bench';
        $code = preg_replace('/\.draft\z/', '', $code);
        $data['template_id'] = substr(ltrim($code, '_.-') ?: 'bench', 0, 58).'.draft';
        if (trim((string) ($data['template_name'] ?? '')) === '') $data['template_name'] = 'Черновик стенда';
        self::templates();
        try {
            Service_Prx400_Templates::validate($data);
        } catch (Prx_DomainError $e) {
            throw new Prx447_Error(in_array($e->getMessage(), ['template_invalid_column', 'template_invalid_regex'], TRUE)
                ? $e->getMessage() : 'template_invalid', 400);
        }

        return $data;
    }

    // ------------------------------------------------------------------
    // Внутреннее

    private static function enqueue(Prx_Actor $actor, int $run_id, string $kind, string $label, array $params,
        ?int $source, ?string $template_id, array $extra): int
    {
        $stage = Model_Prx447_Stage::insert([
            'run_id' => $run_id, 'kind' => $kind, 'label' => mb_substr($label, 0, 160), 'params' => $params,
            'source_stage_id' => $source, 'template_id' => $template_id, 'created_by' => $actor->id(),
        ]);
        $job_id = (int) Service_Prx120_JobQueue::push(self::CHANNEL, [
            'run_id' => $run_id, 'stage_id' => (int) $stage['id'], 'kind' => $kind, 'params' => $params,
        ] + $extra, [
            'module' => self::MODULE,
            'priority' => $kind === 'pages' ? 30 : 50,
            'max_attempts' => 1, // стенд: упавший этап проще перезапустить, чем гадать, что вышло со второй попытки
            'timeout_sec' => Service_Prx447_Limits::get('task_timeout_sec'),
            'created_by' => $actor->id(),
            'visitor_id' => Visitor::uid(), // правило prx120: без visitor_id задача не видна в «Мои задачи»
        ]);
        if ($job_id <= 0) throw new Prx447_Error('queue_unavailable', 503);
        Model_Prx447_Stage::set_job((int) $stage['id'], $job_id);

        return (int) $stage['id'];
    }

    /** Этапы «в работе», чья задача уже не идёт (упала, отменена, исчезла), — failed worker_lost. */
    private static function reconcile(array $stages): array
    {
        foreach ($stages as &$stage)
        {
            if ( ! in_array($stage['status'], ['queued', 'running'], TRUE)) continue;
            $job = (int) ($stage['job_id'] ?? 0) > 0 ? Service_Prx120_JobQueue::instance()->get((int) $stage['job_id']) : NULL;
            if ($job !== NULL AND in_array((string) $job['status'], ['pending', 'processing'], TRUE))
            {
                $stage['job_status'] = (string) $job['status'];
                continue;
            }
            Model_Prx447_Stage::fail((int) $stage['id'], 'worker_lost');
            $stage['status'] = 'failed';
            $stage['error_code'] = 'worker_lost';
        }
        unset($stage);

        return $stages;
    }

    /** Этап для вида и JSON: только безопасные поля. */
    public static function present(array $s): array
    {
        $decode = static fn ($v): array => is_array($v) ? $v : (is_string($v) && $v !== '' ? (array) json_decode($v, TRUE) : []);
        $code = (string) ($s['error_code'] ?? '');

        return [
            'id' => (int) $s['id'],
            'kind' => (string) $s['kind'],
            'label' => (string) $s['label'],
            'status' => (string) $s['status'],
            'params' => $decode($s['params'] ?? NULL),
            'source_stage_id' => isset($s['source_stage_id']) ? (int) $s['source_stage_id'] ?: NULL : NULL,
            'template_id' => (string) ($s['template_id'] ?? ''),
            'summary' => $decode($s['summary'] ?? NULL),
            'error_code' => $code,
            'error_text' => $code !== '' ? Prx447_Messages::text($code) : '',
            'job_status' => (string) ($s['job_status'] ?? ''),
            'created_at' => (string) ($s['created_at'] ?? ''),
            'finished_at' => (string) ($s['finished_at'] ?? ''),
        ];
    }

    public static function run(int $run_id): array
    {
        $run = $run_id > 0 ? Model_Prx447_Run::get($run_id) : NULL;
        if ($run === NULL) throw new Prx447_Error('not_found', 404);

        return $run;
    }

    /** Библиотека prx400: модуль-зависимость подключён раньше (modules.php). */
    private static function templates(): void
    {
        if ( ! class_exists('Service_Prx400_Templates')) throw new Prx447_Error('templates_unavailable', 503);
    }

    public static function library(): array
    {
        self::templates();
        try {
            return Service_Prx400_Templates::for_payload();
        } catch (Prx_DomainError $e) {
            throw new Prx447_Error('template_library_empty', 503);
        }
    }

    private static function library_get(array $library, string $template_id): array
    {
        foreach ($library as $tpl)
        {
            if ((string) ($tpl['template_id'] ?? '') === $template_id) return $tpl;
        }
        throw new Prx447_Error('template_not_found', 400);
    }

    /** [{id, title}] или [] — страница открывается и без prx400 (OCR-этапы работают). */
    public static function template_options(): array
    {
        if ( ! class_exists('Service_Prx400_Templates')) return [];
        try {
            return Service_Prx400_Templates::options();
        } catch (Throwable $e) {
            Log_Plain::event(Log::WARNING, 'prx447 stage=templates error_type=:t', [':t' => get_class($e)]);
            return [];
        }
    }

    /** Шаблоны целиком — основа для черновика на странице; [] без prx400. */
    public static function template_library(): array
    {
        if ( ! class_exists('Service_Prx400_Templates')) return [];
        try {
            return array_values(Service_Prx400_Templates::all());
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function require_worker(): void
    {
        if (trim((string) getenv('WORKER_API_TOKEN')) === '') throw new Prx447_Error('worker_not_configured', 503);
    }

    /** @return array{0: array, 1: string} [файл для Storage::save, отображаемое имя] */
    private static function validated_upload($file): array
    {
        $error = is_array($file) ? ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if (is_array($error)) throw new Prx447_Error('file_required', 400); // pdf[] — один файл на прогон
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], TRUE)) throw new Prx447_Error('file_too_large', 413);
        if (in_array($error, [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], TRUE))
            throw new Prx447_Error('upload_unavailable', 503);
        if ($error !== UPLOAD_ERR_OK OR ! is_string($file['tmp_name'] ?? NULL) OR ! is_uploaded_file($file['tmp_name']))
            throw new Prx447_Error('file_required', 400);

        $path = $file['tmp_name'];
        $size = filesize($path);
        if ($size === FALSE) throw new Prx447_Error('upload_unavailable', 503);
        if ($size > Service_Prx447_Limits::get('max_pdf_bytes')) throw new Prx447_Error('file_too_large', 413);
        if ($size < 5 OR file_get_contents($path, FALSE, NULL, 0, 5) !== '%PDF-'
            OR (new finfo(FILEINFO_MIME_TYPE))->file($path) !== 'application/pdf')
            throw new Prx447_Error('pdf_required', 415);

        $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', basename((string) ($file['name'] ?? ''))) ?? '');
        $name = mb_substr($name !== '' ? $name : 'specification.pdf', 0, 255);

        return [['tmp_name' => $path, 'name' => 'specification.pdf', 'size' => $size, 'type' => 'application/pdf'], $name];
    }

    private static function save_upload(array $file): int
    {
        try {
            return Storage::save($file, self::MODULE, NULL, FALSE, Service_Prx447_Limits::get('max_pdf_bytes'));
        } catch (Storage_Exception $e) {
            Log_Plain::event(Log::ERROR, 'prx447 stage=storage_save error_type=:t', [':t' => get_class($e)]);
            throw new Prx447_Error('storage_unavailable', 503);
        }
    }

    public static function read(int $file_id, int $max): ?string
    {
        try {
            return Storage::read_owned($file_id, self::MODULE, $max);
        } catch (Throwable $e) {
            Log_Plain::event(Log::WARNING, 'prx447 stage=storage_read file_id=:f error_type=:t', [':f' => $file_id, ':t' => get_class($e)]);
            return NULL;
        }
    }

    /** Убрать артефакты; неудача — в журнал (Storage::sweep_orphans доберёт сироту). */
    public static function discard(array $file_ids): void
    {
        foreach (array_unique(array_filter($file_ids)) as $file_id)
        {
            try {
                Storage::delete_owned((int) $file_id, self::MODULE);
            } catch (Throwable $e) {
                Log_Plain::event(Log::WARNING, 'prx447 stage=discard file_id=:f error_type=:t', [':f' => (int) $file_id, ':t' => get_class($e)]);
            }
        }
    }

    /** Хранение: у сотрудника не больше keep_runs прогонов — старые уходят при новой загрузке. */
    private function prune(int $user): void
    {
        foreach (Model_Prx447_Run::beyond($user, Service_Prx447_Limits::get('keep_runs')) as $old)
        {
            try {
                $files = Prx_Db::transaction(static function () use ($old): array {
                    $run = Model_Prx447_Run::lock($old);
                    if ($run === NULL) return [];
                    $files = array_merge([(int) $run['file_id']], Model_Prx447_Page::files_for_run($old), Model_Prx447_Stage::files_for_run($old));
                    Model_Prx447_Run::delete($old);

                    return $files;
                });
                self::discard($files);
            } catch (Throwable $e) {
                Log_Plain::event(Log::WARNING, 'prx447 run=:r stage=prune error_type=:t', [':r' => $old, ':t' => get_class($e)]);
            }
        }
    }

    private static function queue_error(Throwable $e): Throwable
    {
        return $e instanceof Prx120_Budget_Exception ? new Prx447_Error('budget_exceeded', 429) : $e;
    }
}
