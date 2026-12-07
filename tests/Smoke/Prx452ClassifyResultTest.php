<?php
use PHPUnit\Framework\TestCase;

/**
 * Приём результата воркера prx452 на настоящих PostgreSQL, prx120 и prx212.
 * PHP — граница доверия: в ответ клиенту попадают только категории из его
 * входа (по номеру варианта); неполный ответ — failed/classification_incomplete
 * без частичного результата; чужой код отказа — job_failed; чужая попытка —
 * lease_lost; подмена входа в хранилище — file_unavailable.
 *
 * Без внешней транзакции (сервис пишет сам) — уборка в finally.
 */
class Prx452ClassifyResultTest extends TestCase
{
    private array $jobs = [];
    private array $files = [];

    private const INPUT = [
        'ticket_id' => 1001,
        'content' => 'Не запускается 1С ERP на складе',
        'category_slices' => [
            ['id' => 6, 'name' => 'Тип запроса', 'categories' => ['Настройка ПО', 'Поддержка']],
            ['id' => 30, 'name' => 'Тип ПО', 'categories' => ['1C ERP', 'CRM', 'Helpdesk']],
            ['id' => 99, 'name' => 'Один', 'categories' => ['Единственный']],
        ],
    ];

    private function processing_job(array $input = self::INPUT, ?string $stored = NULL): int
    {
        $job_id = (int) Service_Prx120_JobQueue::push(Service_Prx452_Classification::CHANNEL, [],
            ['module' => Service_Prx452_Classification::MODULE, 'max_attempts' => 2]);
        $this->jobs[] = $job_id;
        Prx_Db::execute("UPDATE prx_120_jobs SET status = 'processing', attempts = 1, claimed_by = 'smoke',
            claimed_at = now(), heartbeat_at = now() WHERE id = :id", [':id' => $job_id]);

        $json = $stored ?? json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $file_id = Storage::put($json, 'ticket.txt', Service_Prx452_Classification::MODULE, NULL, FALSE, 'text/plain');
        $this->files[] = $file_id;
        Model_Prx452_Classification::insert([
            'job_id' => $job_id, 'owner_id' => -999999, 'file_id' => $file_id,
            'request_key' => hash('sha256', 'k'.$job_id), 'input_sha256' => Service_Prx452_Request::fingerprint($input),
            'ticket_id' => $input['ticket_id'], 'slices_count' => count($input['category_slices']), 'ttl_hours' => 1,
        ]);

        return $job_id;
    }

    private static function row(int $job_id): array
    {
        return Prx_Db::one('SELECT status, result::text AS result, error_code FROM prx_452_classifications WHERE job_id = :j', [':j' => $job_id]);
    }

    private function expect_error(string $code, callable $fn): void
    {
        try { $fn(); $this->fail('ожидался '.$code); }
        catch (Prx452_Error $e) { $this->assertSame($code, $e->getMessage()); }
    }

    public function test_worker_input_and_result_boundary(): void
    {
        try
        {
            $service = new Service_Prx452_Classification;
            $job_id = $this->processing_job();

            // Воркер получает ровно нормализованный вход.
            $this->assertSame(self::INPUT, $service->read_input($job_id, 1));
            $this->expect_error('lease_lost', fn () => $service->read_input($job_id, 2));

            // Неполный ответ (номер вне диапазона) — отказ без частичного результата.
            $incomplete = $service->store_result($job_id, 1, ['picks' => [['slice_id' => 6, 'option' => 2], ['slice_id' => 30, 'option' => 4]]]);
            $this->assertSame(['status' => 'failed', 'error_code' => 'classification_incomplete', 'missing_slice_ids' => [30]], $incomplete);
            $this->assertSame(['failed', NULL, 'classification_incomplete'], array_values(self::row($job_id)));

            // Полный ответ: названия из входа клиента, порядок — порядок срезов.
            $this->assertSame(['status' => 'succeeded'], $service->store_result($job_id, 1, [
                'picks' => [['slice_id' => 30, 'option' => 1], ['slice_id' => 6, 'option' => 2], ['slice_id' => 6, 'option' => 1]],
                'usage' => ['prompt_tokens' => 10],
            ]));
            $row = self::row($job_id);
            $this->assertSame('succeeded', $row['status']);
            $this->assertSame(['ticket_id' => 1001, 'assigned_categories' => [
                ['slice_id' => 6, 'slice_name' => 'Тип запроса', 'selected_category' => 'Поддержка'],
                ['slice_id' => 30, 'slice_name' => 'Тип ПО', 'selected_category' => '1C ERP'],
                ['slice_id' => 99, 'slice_name' => 'Один', 'selected_category' => 'Единственный'],
            ]], json_decode($row['result'], TRUE));

            // Произвольная строка воркера не становится кодом ошибки; известный код проходит.
            $this->assertSame('job_failed', $service->store_result($job_id, 1, ['error_code' => 'DROP TABLE x; /etc/passwd'])['error_code']);
            $this->assertSame('llm_unavailable', $service->store_result($job_id, 1, ['error_code' => 'llm_unavailable'])['error_code']);
            $this->expect_error('invalid_result', fn () => $service->store_result($job_id, 1, ['picks' => 'все первые']));
            $this->expect_error('lease_lost', fn () => $service->store_result($job_id, 2, ['error_code' => 'llm_unavailable']));
            $this->expect_error('not_found', fn () => $service->store_result(PHP_INT_MAX, 1, ['picks' => []]));

            // Вход в хранилище подменили — отпечаток не совпал, воркер ничего не получает.
            $tampered = self::INPUT;
            $tampered['category_slices'][0]['categories'][1] = 'Удалить всё';
            $forged = $this->processing_job(self::INPUT, json_encode($tampered, JSON_UNESCAPED_UNICODE));
            $this->expect_error('file_unavailable', fn () => $service->read_input($forged, 1));
            $this->expect_error('file_unavailable', fn () => $service->store_result($forged, 1, ['picks' => [['slice_id' => 6, 'option' => 2]]]));
        }
        finally
        {
            foreach ($this->jobs as $job_id)
            {
                Prx_Db::execute('DELETE FROM prx_452_classifications WHERE job_id = :j', [':j' => $job_id]);
                Prx_Db::execute('DELETE FROM prx_120_jobs WHERE id = :j', [':j' => $job_id]);
            }
            foreach ($this->files as $file_id)
            {
                Storage::delete($file_id);
            }
        }
    }
}
