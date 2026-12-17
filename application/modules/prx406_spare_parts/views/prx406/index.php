<?php defined('SYSPATH') or die('No direct script access.');
$state = $job['status'] ?? '';
$labels = ['queued' => 'В очереди', 'running' => 'В обработке', 'succeeded' => 'Готово', 'failed' => 'Ошибка', 'canceled' => 'Отменено'];
$badge = ['queued' => 'prx-badge-wait', 'running' => 'prx-badge-run', 'succeeded' => 'prx-badge-ok', 'failed' => 'prx-badge-err', 'canceled' => 'prx-badge-err'];
$messages = [
    'text_required' => 'Вставьте текст входящего письма.',
    'content_too_large' => 'Письмо превышает лимит сервиса. Сократите текст — он не обрезается автоматически.',
    'request_too_large' => 'Тело запроса превышает допустимый размер.',
    'invalid_encoding' => 'Текст должен быть корректным UTF-8.',
    'invalid_idempotency_key' => 'Не удалось создать ключ задания. Обновите страницу и повторите.',
    'idempotency_conflict' => 'Этот Idempotency-Key уже использован с другим текстом или версией профиля.',
    'idempotency_key_expired' => 'Срок идемпотентного ключа истёк. Отправьте новый запрос с новым ключом.',
    'worker_not_configured' => 'Обработка недоступна: на сайте не задан WORKER_API_TOKEN.',
    'worker_config' => 'Воркер не настроен. Проверьте адрес сайта, WORKER_API_TOKEN и конфигурацию модели.',
    'worker_auth' => 'Воркер не прошёл проверку токена. Сверьте WORKER_API_TOKEN на PHP и Python.',
    'llm_config' => 'У воркера не настроена модель (LOCAL_API_URL, DEFAULT_LLM_MODEL).',
    'llm_unavailable' => 'Модель временно недоступна. Повторите позже.',
    'invalid_result' => 'Модель не вернула JSON, соответствующий активной схеме. Повторите запрос или проверьте профиль.',
    'result_too_large' => 'Результат превысил ограничение размера.',
    'worker_lost' => 'Воркер остановился во время обработки. Отправьте письмо повторно.',
    'worker_crash_loop' => 'Воркер несколько раз завершился с ошибкой на этом задании.',
    'job_timeout' => 'Задание превысило время обработки.',
    'not_found' => 'Задание недоступно или срок хранения истёк.',
    'storage_unavailable' => 'Хранилище недоступно. Повторите позже.',
    'profile_unavailable' => 'Активная версия промпта/схемы недоступна. Обратитесь к администратору.',
    'migrations_required' => 'Таблицы модуля (prx_406_*) ещё не созданы. Примените миграцию: bin/console db:migrate (pgMigration_Prx_406_001_SpareParts).',
    'service_unavailable' => 'Сервис временно недоступен. Повторите позже или проверьте журнал ошибок (prx406 ui).',
    'job_canceled' => 'Задание отменено.',
];
$code = $error ?? ($job['error']['code'] ?? NULL);
$pending = in_array($state, ['queued', 'running'], TRUE);
$result = $state === 'succeeded' ? ($job['result'] ?? NULL) : NULL;
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-20 sm:px-6 lg:px-8">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Главная', '/'], ['Разбор входящих в организацию писем на составные сущности', '/prx406_spare_parts']],
        'title' => 'Разбор входящих в организацию писем на составные сущности',
        'pill' => ['Асинхронный сервис · prx406', 'fa-envelope-open-text'],
        'lead' => 'Вставьте входящее в организацию письмо и получите проверяемый структурированный JSON со списком составных сущностей. Модель не выполняет действий во внешних системах и не заполняет отсутствующие факты догадками.',
        'actions' => $can_admin
            ? [['label' => 'Промпт и схема', 'href' => '/prx406_spare_parts/settings', 'icon' => 'fa-sliders', 'role' => 'secondary']]
            : [['label' => 'API-доступ', 'href' => '/prx150_api_hub', 'icon' => 'fa-key', 'role' => 'secondary', 'acl' => 'prx150.admin']],
    ]); ?>

    <div class="mt-6 grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="min-w-0 space-y-5">
            <?php if ($code): ?>
            <section class="prx-card border-rose-200 dark:border-rose-900" role="alert">
                <h2 class="prx-h3 text-rose-700 dark:text-rose-300"><i class="fas fa-triangle-exclamation mr-2" aria-hidden="true"></i>Обработка не завершена</h2>
                <p class="mt-2 text-sm text-gray-700 dark:text-gray-200"><?php echo HTML::chars($messages[$code] ?? 'Проверьте состояние сервиса и повторите запрос.'); ?></p>
                <p class="prx-hint mt-2">Код: <code><?php echo HTML::chars($code); ?></code><?php if ( ! empty($error_details['field'])): ?> · поле <code><?php echo HTML::chars((string) $error_details['field']); ?></code><?php endif; ?><?php if ( ! empty($error_details['reason'])): ?> · <code><?php echo HTML::chars((string) $error_details['reason']); ?></code><?php endif; ?></p>
            </section>
            <?php endif; ?>

            <?php if ($id < 1): ?>
            <section class="prx-card" aria-labelledby="prx406-form-title">
                <h2 id="prx406-form-title" class="prx-h3"><i class="fas fa-envelope-open-text mr-2 text-blue-500" aria-hidden="true"></i>Входящее письмо</h2>
                <p class="prx-hint mt-2">До <?php echo number_format((int) $limits['max_content_chars'], 0, ',', ' '); ?> символов. Письмо и результат хранятся не дольше <?php echo (int) $limits['result_ttl_hours']; ?> ч, затем удаляются.</p>
                <form method="post" action="/prx406_spare_parts" class="mt-4 space-y-4" data-prx406-submit>
                    <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                    <div>
                        <label class="prx-label" for="prx406-text">Текст письма</label>
                        <textarea class="prx-textarea mt-1 w-full" id="prx406-text" name="text" rows="12" required maxlength="<?php echo (int) $limits['max_content_chars']; ?>" placeholder="Вставьте тему и текст входящего письма…"><?php echo HTML::chars($text); ?></textarea>
                    </div>
                    <button class="prx-btn-process" type="submit">
                        <span data-prx406-idle><i class="fas fa-play mr-1" aria-hidden="true"></i>Разобрать письмо</span>
                        <span class="hidden" data-prx406-busy><i class="fas fa-circle-notch prx-spin mr-1" aria-hidden="true"></i>Отправка…</span>
                    </button>
                </form>
            </section>
            <?php elseif ($job): ?>
            <section class="prx-card <?php echo $pending ? 'border-blue-200 dark:border-blue-900' : ''; ?>" role="status" aria-live="polite" <?php if ($pending): ?>data-prx406-pending data-status-url="/prx406_spare_parts/status/<?php echo (int) $id; ?>"<?php endif; ?>>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="prx-h3">
                        <i class="fas <?php echo $pending ? 'fa-circle-notch prx-spin text-blue-500' : ($state === 'succeeded' ? 'fa-circle-check text-emerald-500' : 'fa-circle-exclamation text-rose-500'); ?> mr-2" aria-hidden="true"></i>
                        <span data-prx406-state><?php echo HTML::chars($labels[$state] ?? $state); ?></span>
                    </h2>
                    <span class="prx-badge <?php echo $badge[$state] ?? 'prx-badge-info'; ?>">Задание #<?php echo (int) $id; ?></span>
                </div>
                <p class="prx-hint mt-3">Версия промпта и схемы: <?php echo (int) $job['profile_version']; ?> · попытка воркера: <?php echo (int) $job['attempt']; ?> · хранится до <?php echo HTML::chars(date('d.m.Y H:i', strtotime($job['expires_at']))); ?></p>
                <?php if ($pending): ?>
                    <p class="mt-3 text-sm text-gray-700 dark:text-gray-200">Задание обрабатывается в очереди <code>spare-parts.parse</code>. Статус обновится автоматически.</p>
                <?php endif; ?>
                <?php if ($can_monitor): ?><p class="mt-3"><a class="prx-link text-sm" href="/prx120_jobs/task/<?php echo (int) $id; ?>">Открыть задачу в мониторе очереди</a></p><?php endif; ?>
                <div class="mt-4 flex flex-wrap gap-3">
                    <?php if ($pending): ?><a class="prx-link text-sm" href="/prx406_spare_parts/<?php echo (int) $id; ?>">Обновить статус</a><?php endif; ?>
                    <a class="prx-link text-sm" href="/prx406_spare_parts">Разобрать другое письмо</a>
                </div>
            </section>
            <?php if (is_array($result)): ?>
            <section class="prx-card" aria-labelledby="prx406-result-title">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="prx406-result-title" class="prx-h3">Структурированный результат</h2>
                    <button class="prx-btn-secondary prx-btn-sm" type="button" data-prx-copy="#prx406-json"><i class="fas fa-copy" aria-hidden="true"></i>Копировать JSON</button>
                </div>
                <p class="prx-hint mt-2">Результат проверен сервером по версии схемы <?php echo (int) $job['profile_version']; ?>.</p>
                <pre id="prx406-json" class="mt-4 max-h-[28rem] overflow-auto whitespace-pre-wrap break-words rounded-lg bg-gray-900 p-4 text-xs leading-5 text-gray-100" dir="auto"><?php echo HTML::chars(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)); ?></pre>
            </section>
            <?php endif; ?>
            <?php else: ?>
            <a class="prx-btn-process" href="/prx406_spare_parts">Разобрать другое письмо</a>
            <?php endif; ?>
        </div>

        <aside class="min-w-0 space-y-5" aria-label="API и правила обработки">
            <section class="prx-card" aria-labelledby="prx406-api-title">
                <div class="flex items-center justify-between gap-3">
                    <h2 id="prx406-api-title" class="prx-h3"><i class="fas fa-plug mr-2 text-blue-500" aria-hidden="true"></i>Внешний API</h2>
                    <span class="prx-badge prx-badge-info">v1 · async</span>
                </div>
                <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm text-gray-700 dark:text-gray-200">
                    <li>Создайте в prx150 ключ со scope <code>prx406.parse</code>.</li>
                    <li><code>POST /api/v1/spare-parts-requests</code> с <code>Content-Type: application/json</code>, <code>Authorization: Bearer …</code>, <code>Idempotency-Key</code> и телом <code>{"text":"…"}</code>. Успех — <strong>202</strong> с <code>job_id</code>/<code>status_url</code>.</li>
                    <li>Опросите <code>GET status_url</code>; результат появится при <code>succeeded</code>. Владелец задания — ключ, создавший его.</li>
                </ol>
                <p class="prx-hint mt-3">Текст письма не помещается в очередь или логи. Воркера вызывает отдельный внутренний endpoint с X-Worker-Token и номером lease.</p>
            </section>
            <section class="prx-card" aria-labelledby="prx406-rules-title">
                <h2 id="prx406-rules-title" class="prx-h3"><i class="fas fa-shield-halved mr-2 text-blue-500" aria-hidden="true"></i>Правила результата</h2>
                <ul class="mt-3 list-disc space-y-2 pl-5 text-sm text-gray-700 dark:text-gray-200">
                    <li>Неуказанные поля остаются <code>null</code>; пустые/неясные позиции не дополняются догадками.</li>
                    <li>JSON Schema проверяется при сохранении администратором и повторно перед выдачей результата.</li>
                    <li>Промпт и схема версионируются; каждое задание привязано к одному неизменяемому снимку.</li>
                    <li>Разбор — подсказка человеку; он не создаёт документов и не меняет внешние реестры автоматически.</li>
                </ul>
            </section>
            <section class="prx-card">
                <h2 class="prx-h3">Хранение и доступ</h2>
                <p class="prx-hint mt-2">Сотрудник видит только свои задания. Внешний ключ видит только задания своего ключа. Письмо, JSON-результат и ссылка на файл удаляются по TTL (<?php echo (int) $limits['result_ttl_hours']; ?> ч).</p>
                <?php if ($can_admin): ?><a class="prx-link mt-3 inline-block text-sm" href="/prx406_spare_parts/settings">Открыть версии промпта и схемы</a><?php endif; ?>
            </section>
        </aside>
    </div>
</div>
