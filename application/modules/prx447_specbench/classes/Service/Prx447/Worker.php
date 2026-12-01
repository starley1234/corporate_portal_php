<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Протокол воркера specbench.run (канон prx400):
 *
 *   GET  /prx447_specbench/worker/<job_id>/file      → pdf()    исходный PDF прогона
 *   GET  /prx447_specbench/worker/<job_id>/source    → source() JSON этапа-источника (OCR)
 *   POST /prx447_specbench/worker/<job_id>/page/<n>  → page()   PNG страницы (этап pages)
 *   POST /prx447_specbench/worker/<job_id>/result    → result() артефакт этапа или {error_code}
 *
 * Аренда: задача канала в статусе processing, номер попытки из
 * X-PRX-Worker-Attempt совпадает с attempts очереди, этап ещё в работе.
 * Отменённая/перехваченная задача получает 409 lease_lost и ничего не пишет.
 */
final class Service_Prx447_Worker
{
    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    public function pdf(int $job_id, int $attempt): string
    {
        $stage = $this->lease($job_id, $attempt);
        Model_Prx447_Stage::mark_running((int) $stage['id']);
        $run = Service_Prx447_Bench::run((int) $stage['run_id']);
        $pdf = Service_Prx447_Bench::read((int) $run['file_id'], Service_Prx447_Limits::get('max_pdf_bytes'));
        if ($pdf === NULL) throw new Prx447_Error('file_unavailable', 410);

        return $pdf;
    }

    public function source(int $job_id, int $attempt): string
    {
        $stage = $this->lease($job_id, $attempt);
        $source = (int) ($stage['source_stage_id'] ?? 0) > 0 ? Model_Prx447_Stage::get((int) $stage['source_stage_id']) : NULL;
        if ($source === NULL OR (int) $source['run_id'] !== (int) $stage['run_id'] OR (string) $source['status'] !== 'done'
            OR (int) ($source['result_file_id'] ?? 0) <= 0)
        {
            throw new Prx447_Error('source_missing', 410);
        }
        $json = Service_Prx447_Bench::read((int) $source['result_file_id'], Service_Prx447_Limits::get('max_result_bytes'));
        if ($json === NULL) throw new Prx447_Error('source_missing', 410);

        return $json;
    }

    /** @return array{page: int, width: int, height: int} */
    public function page(int $job_id, int $attempt, int $page, string $png): array
    {
        $stage = $this->lease($job_id, $attempt);
        if ((string) $stage['kind'] !== 'pages') throw new Prx447_Error('wrong_state', 409);
        if ($page < 1 OR $page > Service_Prx447_Limits::get('max_pages')) throw new Prx447_Error('invalid_page', 400);
        if (strlen($png) > Service_Prx447_Limits::get('max_page_bytes')) throw new Prx447_Error('result_too_large', 413);
        [$width, $height] = self::png_size($png);

        $run_id = (int) $stage['run_id'];
        $file_id = self::put($png, 'page-'.$page.'.png', 'image/png');
        try {
            $old = $this->finish($job_id, (int) $stage['id'], static function () use ($run_id, $page, $file_id, $width, $height): ?int {
                $old = Model_Prx447_Page::lock_file($run_id, $page);
                Model_Prx447_Page::upsert($run_id, $page, $file_id, $width, $height);

                return $old;
            });
        } catch (Throwable $e) {
            Service_Prx447_Bench::discard([$file_id]);
            throw $e;
        }
        if ($old !== NULL AND $old !== $file_id) Service_Prx447_Bench::discard([$old]);

        return ['page' => $page, 'width' => $width, 'height' => $height];
    }

    /** @return array{status: string, error_code?: string} */
    public function result(int $job_id, int $attempt, array $body): array
    {
        $stage = $this->lease($job_id, $attempt);
        $stage_id = (int) $stage['id'];

        $error_code = $body['error_code'] ?? NULL;
        if ($error_code !== NULL)
        {
            $code = is_string($error_code) && in_array($error_code, Service_Prx447_Bench::FAILED_CODES, TRUE) ? $error_code : 'job_failed';
            $this->finish($job_id, $stage_id, static fn () => Model_Prx447_Stage::fail($stage_id, $code));
            Log_Plain::event(Log::INFO, 'prx447 stage_id=:s job_id=:j stage=failed code=:c', [':s' => $stage_id, ':j' => $job_id, ':c' => $code]);

            return ['status' => 'failed', 'error_code' => $code];
        }

        if (($body['kind'] ?? NULL) !== (string) $stage['kind']) throw new Prx447_Error('invalid_result', 400);
        $summary = self::summary((string) $stage['kind'], $body);
        $pages = (string) $stage['kind'] === 'pages' ? (int) $summary['pages'] : 0;
        if ((string) $stage['kind'] === 'pages' AND ($pages < 1 OR $pages > Service_Prx447_Limits::get('max_pages')))
            throw new Prx447_Error('invalid_result', 400);

        // Хранилище prx212 пропускает только белый список MIME (application/json в нём
        // нет); внутренние текстовые артефакты кладём как text/plain — как prx395/prx396.
        // Тип отдачи всё равно задаёт контроллер (action_stage_data → application/json).
        $file_id = self::put(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            'stage-'.$stage_id.'.json', 'text/plain');
        try {
            $this->finish($job_id, $stage_id, static function () use ($stage, $stage_id, $file_id, $summary, $pages): void {
                Model_Prx447_Stage::finish($stage_id, $file_id, $summary);
                if ($pages > 0) Model_Prx447_Run::set_pages((int) $stage['run_id'], $pages);
            });
        } catch (Throwable $e) {
            Service_Prx447_Bench::discard([$file_id]);
            throw $e;
        }
        Log_Plain::event(Log::INFO, 'prx447 stage_id=:s job_id=:j stage=done kind=:k', [':s' => $stage_id, ':j' => $job_id, ':k' => $stage['kind']]);

        return ['status' => 'done'];
    }

    /** Сводка этапа для списка (без чтения артефакта). Только числа и короткие коды. */
    public static function summary(string $kind, array $body): array
    {
        $int = static fn ($v): ?int => is_int($v) && $v >= 0 ? $v : NULL;
        $code = static fn ($v): string => is_string($v) && preg_match('/\A[a-z0-9_.-]{1,64}\z/', $v) ? $v : '';
        $list = static fn ($v): array => is_array($v) && array_is_list($v) ? $v : [];
        $out = ['duration_ms' => $int($body['duration_ms'] ?? NULL), 'warnings' => count($list($body['warnings'] ?? NULL))];

        switch ($kind)
        {
            case 'pages':
                $out['pages'] = count($list($body['pages'] ?? NULL));
                $out['text_layer_pages'] = count(array_filter($list($body['pages'] ?? NULL),
                    static fn ($p): bool => is_array($p) && ($p['has_text_layer'] ?? NULL) === TRUE));
                break;
            case 'ocr':
                $pages = $list($body['pages'] ?? NULL);
                $out['pages'] = count($pages);
                $out['chars'] = $int($body['chars'] ?? NULL);
                $out['provider'] = $code($body['provider'] ?? NULL);
                $conf = array_values(array_filter(array_map(static fn ($p) => is_array($p) && is_numeric($p['mean_conf'] ?? NULL) ? (float) $p['mean_conf'] : NULL, $pages),
                    static fn ($v): bool => $v !== NULL));
                $out['mean_conf'] = $conf !== [] ? round(array_sum($conf) / count($conf), 1) : NULL;
                break;
            case 'template':
                $out['rows'] = count($list($body['rows'] ?? NULL));
                $out['error'] = $code($body['error'] ?? NULL);
                $out['template_id'] = $code(($body['template']['id'] ?? NULL));
                $out['header_line'] = $int($body['header']['line'] ?? NULL);
                $out['row_errors'] = count($list($body['math']['row_errors'] ?? NULL));
                $out['gaps'] = count($list($body['math']['gaps'] ?? NULL));
                break;
            case 'llm':
                $out['rows'] = count($list($body['rows'] ?? NULL));
                $out['failed_pages'] = $int($body['failed_pages'] ?? NULL);
                $out['pages'] = count($list($body['pages'] ?? NULL));
                $out['model'] = is_string($body['model'] ?? NULL) ? mb_substr($body['model'], 0, 80) : '';
                $out['row_errors'] = count($list($body['math']['row_errors'] ?? NULL));
                $out['gaps'] = count($list($body['math']['gaps'] ?? NULL));
                break;
        }

        return $out;
    }

    /** @return array{0: int, 1: int} ширина и высота PNG (IHDR) */
    public static function png_size(string $png): array
    {
        if (strlen($png) < 24 OR strncmp($png, self::PNG_MAGIC, 8) !== 0 OR substr($png, 12, 4) !== 'IHDR')
            throw new Prx447_Error('invalid_image', 400);
        $size = unpack('Nwidth/Nheight', substr($png, 16, 8));
        $width = (int) $size['width'];
        $height = (int) $size['height'];
        if ($width < 1 OR $height < 1 OR $width > 10000 OR $height > 20000) throw new Prx447_Error('invalid_image', 400);

        return [$width, $height];
    }

    private function lease(int $job_id, int $attempt): array
    {
        $job = $job_id > 0 ? Service_Prx120_JobQueue::instance()->get($job_id) : NULL;
        if ($job === NULL OR (string) $job['channel'] !== Service_Prx447_Bench::CHANNEL
            OR (string) $job['status'] !== 'processing' OR (int) $job['attempts'] !== $attempt)
        {
            throw new Prx447_Error('lease_lost', 409);
        }
        $stage = Model_Prx447_Stage::get_by_job($job_id);
        if ($stage === NULL) throw new Prx447_Error('lease_lost', 409);
        if ( ! in_array($stage['status'], ['queued', 'running'], TRUE)) throw new Prx447_Error('wrong_state', 409);

        return $stage;
    }

    /** Запись под блокировкой этапа: задача всё та же, статус ещё «в работе». */
    private function finish(int $job_id, int $stage_id, callable $write)
    {
        return Prx_Db::transaction(static function () use ($job_id, $stage_id, $write) {
            $stage = Model_Prx447_Stage::lock($stage_id);
            if ($stage === NULL OR (int) $stage['job_id'] !== $job_id) throw new Prx447_Error('lease_lost', 409);
            if ( ! in_array($stage['status'], ['queued', 'running'], TRUE)) throw new Prx447_Error('wrong_state', 409);

            return $write();
        });
    }

    private static function put(string $content, string $name, string $mime): int
    {
        try {
            return Storage::put($content, $name, Service_Prx447_Bench::MODULE, NULL, FALSE, $mime);
        } catch (Storage_Exception $e) {
            Log_Plain::event(Log::ERROR, 'prx447 stage=storage_put error_type=:t', [':t' => get_class($e)]);
            throw new Prx447_Error('storage_unavailable', 503);
        }
    }
}
