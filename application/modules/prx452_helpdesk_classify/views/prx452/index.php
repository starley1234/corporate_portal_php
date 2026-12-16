<?php defined('SYSPATH') or die('No direct script access.');
$state = $job['status'] ?? '';
$labels = ['queued' => 'В очереди', 'running' => 'Классифицируем', 'succeeded' => 'Готово', 'failed' => 'Ошибка', 'canceled' => 'Отменено'];
$badges = ['queued' => 'prx-badge-wait', 'running' => 'prx-badge-run', 'succeeded' => 'prx-badge-ok', 'failed' => 'prx-badge-err', 'canceled' => 'prx-badge-err'];
$messages = [
    'content_required' => 'Введите текст заявки.',
    'content_too_large' => 'Текст заявки длиннее '.number_format((int) $limits['max_content_chars'], 0, ',', ' ').' символов. Сократите его — сервис не обрезает текст молча.',
    'invalid_ticket_id' => 'Номер заявки — целое неотрицательное число.',
    'invalid_category_slices' => 'Срезы не прошли проверку. Каждый срез: уникальный целый id, непустое name и непустой список различных categories.',
    'too_many_slices' => 'Срезов больше '.(int) $limits['max_slices'].'.',
    'too_many_categories' => 'В срезе больше '.(int) $limits['max_categories'].' вариантов.',
    'classification_incomplete' => 'Модель не выбрала вариант для части срезов даже после уточняющих запросов. Повторите или упростите срезы.',
    'llm_config' => 'У воркера не настроена модель (LOCAL_API_URL, DEFAULT_LLM_MODEL).',
    'llm_unavailable' => 'Модель недоступна. Повторите позже.',
    'worker_not_configured' => 'На стороне PHP не задан WORKER_API_TOKEN.',
    'worker_config' => 'У воркера нет адреса сайта или токена. Проверьте PRX120_API_BASE и WORKER_API_TOKEN.',
    'worker_auth' => 'PHP не принял токен воркера. Сверьте WORKER_API_TOKEN на PHP и Python.',
    'worker_lost' => 'Воркер остановился посреди обработки. Отправьте заявку ещё раз.',
    'worker_crash_loop' => 'Воркер падает на этой заявке — повтор не поможет.',
    'job_timeout' => 'Классификация не уложилась в отведённое время. Повторите позже.',
    'budget_exceeded' => 'Исчерпан бюджет токенов. Обратитесь к администратору.',
    'not_found' => 'Задание недоступно или срок хранения истёк.',
    'storage_unavailable' => 'Хранилище недоступно. Повторите позже.',
];
$code = $error ?? $job['error']['code'] ?? NULL;
$pending = in_array($state, ['queued', 'running'], TRUE);
$elapsed = max(0, (int) ($progress['elapsed_sec'] ?? 0));
$result = $state === 'succeeded' ? ($job['result'] ?? NULL) : NULL;
$recent_labels = ['queued' => 'В очереди', 'succeeded' => 'Готово', 'failed' => 'Ошибка'];
$recent_badges = ['queued' => 'prx-badge-wait', 'succeeded' => 'prx-badge-ok', 'failed' => 'prx-badge-err'];
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-20 sm:px-6 lg:px-8">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Главная', '/'], ['Классификация заявок', '/prx452_helpdesk_classify']],
        'title' => 'Классификация заявок',
        'pill' => ['Асинхронный сервис · prx452', 'fa-tags'],
        'lead' => 'Заявка хелпдеска → одна категория в каждом срезе. Модель выбирает только номер варианта из списка, название подставляет код — выдуманных категорий не бывает.',
        'actions' => [['label' => 'API-доступ', 'href' => '/prx150_api_hub', 'icon' => 'fa-key', 'role' => 'secondary', 'acl' => 'prx150.admin']],
    ]); ?>
    <div class="mt-6 grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="min-w-0 space-y-5">
            <?php if ($code): ?>
            <section class="prx-card border-rose-200 dark:border-rose-900" role="alert">
                <h2 class="prx-h3 text-rose-700 dark:text-rose-300"><i class="fas fa-triangle-exclamation mr-2" aria-hidden="true"></i>Не удалось классифицировать</h2>
                <p class="mt-2 text-sm text-gray-700 dark:text-gray-200"><?php echo HTML::chars($messages[$code] ?? 'Проверьте состояние воркера и повторите запрос.'); ?></p>
                <p class="prx-hint mt-2">Код: <code><?php echo HTML::chars($code); ?></code><?php if ( ! empty($error_details['field'])): ?> · поле <code><?php echo HTML::chars((string) $error_details['field']); ?></code><?php endif; ?><?php if ( ! empty($error_details['reason'])): ?> · <code><?php echo HTML::chars((string) $error_details['reason']); ?></code><?php endif; ?></p>
            </section>
            <?php endif; ?>

            <?php if ( ! $id): ?>
            <section class="prx-card" aria-labelledby="prx452-form-title">
                <h2 id="prx452-form-title" class="prx-h3"><i class="fas fa-ticket mr-2 text-blue-500" aria-hidden="true"></i>Заявка</h2>
                <p class="prx-hint mt-2">Текст до <?php echo number_format((int) $limits['max_content_chars'], 0, ',', ' '); ?> символов. Хранится <?php echo (int) $limits['result_ttl_hours']; ?> ч, затем удаляется вместе с результатом.</p>
                <form method="post" action="/prx452_helpdesk_classify" class="mt-4 space-y-4" data-prx452-submit>
                    <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                    <div>
                        <label class="prx-label" for="prx452-ticket-id">Номер заявки</label>
                        <input class="prx-input mt-1 w-full max-w-xs" id="prx452-ticket-id" name="ticket_id" type="text" inputmode="numeric" pattern="[0-9]{1,18}" placeholder="например, 10452" value="<?php echo HTML::chars($form['ticket_id']); ?>">
                        <p class="prx-hint mt-1">Необязательно: вернётся в ответе как <code>ticket_id</code>. Пусто — 0.</p>
                    </div>
                    <div>
                        <label class="prx-label" for="prx452-content">Текст заявки</label>
                        <textarea class="prx-textarea mt-1 w-full" id="prx452-content" name="content" rows="8" required maxlength="<?php echo (int) $limits['max_content_chars']; ?>" placeholder="Не открывается 1С на складе Северного филиала, ошибка лицензии с утра. Блокирует отгрузку."><?php echo HTML::chars($form['content']); ?></textarea>
                    </div>
                    <details class="rounded-lg border border-gray-200 p-3 dark:border-gray-700" <?php if ($form['custom']): ?>open<?php endif; ?>>
                        <summary class="cursor-pointer text-sm font-semibold text-gray-800 dark:text-gray-100">Свои срезы (JSON) — по умолчанию <?php echo count($defaults); ?> стандартных</summary>
                        <label class="mt-3 flex items-start gap-2 text-sm text-gray-700 dark:text-gray-200">
                            <input type="checkbox" name="custom" value="1" class="mt-1" <?php if ($form['custom']): ?>checked<?php endif; ?>>
                            <span>Использовать срезы из поля ниже вместо стандартных</span>
                        </label>
                        <textarea class="prx-textarea mt-2 w-full font-mono text-xs" name="slices" rows="10" spellcheck="false" aria-label="Срезы категорий в формате JSON"><?php echo HTML::chars($form['slices'] !== '' ? $form['slices'] : $defaults_json); ?></textarea>
                        <p class="prx-hint mt-1">Формат <code>{"category_slices": [{"id": 1, "name": "…", "categories": ["…"]}]}</code> или сразу массив срезов.</p>
                    </details>
                    <button class="prx-btn-process" type="submit">
                        <span data-prx-idle><i class="fas fa-play mr-1" aria-hidden="true"></i>Классифицировать</span>
                        <span class="hidden" data-prx-busy><i class="fas fa-circle-notch prx-spin mr-1" aria-hidden="true"></i>Отправка · <span data-prx-clock>0:00</span></span>
                    </button>
                </form>
            </section>
            <?php elseif ($job): ?>
            <section class="prx-card <?php echo $pending ? 'border-blue-200 dark:border-blue-900' : ''; ?>" role="status" aria-live="polite" <?php if ($pending): ?>data-prx452-pending<?php endif; ?>>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="prx-h3">
                        <i class="fas <?php echo $pending ? 'fa-circle-notch prx-spin text-blue-500' : ($state === 'succeeded' ? 'fa-circle-check text-emerald-500' : 'fa-circle-exclamation text-rose-500'); ?> mr-2" aria-hidden="true"></i>
                        <?php echo HTML::chars($labels[$state] ?? $state); ?>
                    </h2>
                    <span class="prx-clock" <?php if ($pending): ?>data-prx-stopwatch="<?php echo $elapsed; ?>"<?php endif; ?>><?php echo sprintf('%d:%02d', intdiv($elapsed, 60), $elapsed % 60); ?></span>
                </div>
                <?php $stages = ['input' => 'Чтение заявки', 'llm' => 'Модель выбирает категории', 'store' => 'Сохранение результата']; ?>
                <?php if ($pending AND isset($stages[$progress['stage'] ?? ''])): ?>
                <p class="mt-3 text-sm font-semibold text-gray-800 dark:text-gray-100"><?php echo HTML::chars($stages[$progress['stage']]); ?></p>
                <?php endif; ?>
                <p class="prx-hint mt-2">Задание #<?php echo (int) $id; ?> · заявка <?php echo (int) $job['ticket_id']; ?> · срезов: <?php echo (int) $job['slices_count']; ?> · попытка <?php echo (int) $job['attempt']; ?><?php if ($pending): ?> · статус обновляется автоматически<?php endif; ?></p>
                <?php if ($state === 'queued'): ?><p class="prx-hint mt-2">Ожидаем воркер канала <code>helpdesk.classify</code>.</p><?php endif; ?>
                <div class="mt-4 flex flex-wrap gap-3">
                    <?php if ($can_monitor): ?><a class="prx-link text-sm" href="/prx120_jobs/task/<?php echo (int) $id; ?>">Задача в мониторе</a><?php endif; ?>
                    <?php if ($pending): ?><a class="prx-link text-sm" href="/prx452_helpdesk_classify/<?php echo (int) $id; ?>">Обновить статус</a><?php endif; ?>
                    <a class="prx-link text-sm" href="/prx452_helpdesk_classify">Другая заявка</a>
                </div>
            </section>
            <?php if (is_array($result)): ?>
            <section class="prx-card" aria-labelledby="prx452-result-title">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="prx452-result-title" class="prx-h3">Категории заявки <?php echo (int) $result['ticket_id']; ?></h2>
                    <button class="prx-btn-secondary prx-btn-sm" type="button" data-prx-copy="#prx452-json"><i class="fas fa-copy" aria-hidden="true"></i>Копировать JSON</button>
                </div>
                <div class="mt-4 overflow-x-auto">
                    <table class="prx-table w-full text-sm">
                        <thead><tr><th scope="col" class="w-16">ID</th><th scope="col">Срез</th><th scope="col">Категория</th></tr></thead>
                        <tbody>
                        <?php foreach ($result['assigned_categories'] as $row): ?>
                            <tr>
                                <td class="tabular-nums text-gray-500 dark:text-gray-400"><?php echo (int) $row['slice_id']; ?></td>
                                <td class="text-gray-700 dark:text-gray-200"><?php echo HTML::chars($row['slice_name']); ?></td>
                                <td class="font-semibold text-gray-900 dark:text-white"><?php echo HTML::chars($row['selected_category']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <details class="mt-4">
                    <summary class="prx-hint cursor-pointer font-semibold">Ответ в формате API</summary>
                    <pre id="prx452-json" class="mt-2 max-h-[28rem] overflow-auto whitespace-pre-wrap break-words rounded-lg bg-gray-900 p-4 text-xs leading-5 text-gray-100"><?php echo HTML::chars(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)); ?></pre>
                </details>
            </section>
            <?php endif; ?>
            <?php else: ?>
            <a class="prx-btn-process" href="/prx452_helpdesk_classify">Классифицировать другую заявку</a>
            <?php endif; ?>

            <section class="prx-card" aria-labelledby="prx452-recent-title">
                <h2 id="prx452-recent-title" class="prx-h3"><i class="fas fa-clock-rotate-left mr-2 text-blue-500" aria-hidden="true"></i>Мои последние задания</h2>
                <?php if ($recent === []): ?>
                <p class="prx-hint mt-2">Пока пусто. Задания хранятся <?php echo (int) $limits['result_ttl_hours']; ?> ч.</p>
                <?php else: ?>
                <div class="mt-3 overflow-x-auto">
                    <table class="prx-table w-full text-sm">
                        <thead><tr><th scope="col">Задание</th><th scope="col">Заявка</th><th scope="col">Срезов</th><th scope="col">Статус</th><th scope="col">Создано</th></tr></thead>
                        <tbody>
                        <?php foreach ($recent as $row): ?>
                            <tr>
                                <td><a class="prx-link" href="/prx452_helpdesk_classify/<?php echo (int) $row['job_id']; ?>">#<?php echo (int) $row['job_id']; ?></a></td>
                                <td class="tabular-nums"><?php echo (int) $row['ticket_id']; ?></td>
                                <td class="tabular-nums"><?php echo (int) $row['slices_count']; ?></td>
                                <td><span class="prx-badge <?php echo $recent_badges[$row['status']] ?? 'prx-badge-info'; ?>"><?php echo HTML::chars($recent_labels[$row['status']] ?? $row['status']); ?></span></td>
                                <td class="whitespace-nowrap text-gray-500 dark:text-gray-400"><?php echo HTML::chars(date('d.m.Y H:i', strtotime($row['created_at']))); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>
        </div>

        <aside class="min-w-0 space-y-5" aria-label="Подключение API">
            <section class="prx-card" aria-labelledby="prx452-api-title">
                <div class="flex items-center justify-between gap-3">
                    <h2 id="prx452-api-title" class="prx-h3"><i class="fas fa-plug mr-2 text-blue-500" aria-hidden="true"></i>Подключение API</h2>
                    <span class="prx-badge prx-badge-info">v1 · async</span>
                </div>
                <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm text-gray-700 dark:text-gray-200">
                    <li>Получите у администратора ключ с правом <code>prx452.classify</code> (раздел <?php if ($can_monitor): ?><a class="prx-link" href="/prx150_api_hub">API-доступ</a><?php else: ?>«API-доступ»<?php endif; ?>).</li>
                    <li><code>POST /api/v1/helpdesk-classifications</code> с JSON <code>{ticket_data, category_slices}</code>, заголовками <code>Authorization: Bearer</code> и <code>Idempotency-Key</code>. Ответ <strong>202</strong> с <code>job_id</code> и <code>status_url</code>.</li>
                    <li>Опрашивайте <code>status_url</code> раз в 1–3 секунды. При <code>succeeded</code> заберите <code>result</code> — <code>{ticket_id, assigned_categories}</code>.</li>
                </ol>
                <p class="prx-hint mt-3">Без <code>category_slices</code> берутся <?php echo count($defaults); ?> стандартных срезов: <code>GET /api/v1/helpdesk-classifications/default-slices</code>. В ответе — все срезы входа в том же порядке.</p>
            </section>
            <section class="prx-card" aria-labelledby="prx452-rules-title">
                <h2 id="prx452-rules-title" class="prx-h3"><i class="fas fa-scale-balanced mr-2 text-blue-500" aria-hidden="true"></i>Как выбирается категория</h2>
                <ul class="mt-3 list-disc space-y-2 pl-5 text-sm text-gray-700 dark:text-gray-200">
                    <li>Модель видит только текст заявки и списки вариантов, отвечает номером варианта.</li>
                    <li>Номер вне списка или пропущенный срез — уточняющий запрос только по этим срезам; не помогло — ошибка <code>classification_incomplete</code>, а не догадка кода.</li>
                    <li>Время суток, день недели и месяц модель оценивает по тексту: даты заявки во входе нет.</li>
                    <li>Срез с одним вариантом заполняется без модели.</li>
                </ul>
            </section>
            <section class="prx-card" aria-labelledby="prx452-defaults-title">
                <details>
                    <summary id="prx452-defaults-title" class="prx-h3 cursor-pointer">Стандартные срезы (<?php echo count($defaults); ?>)</summary>
                    <ol class="mt-3 space-y-2 text-sm">
                        <?php foreach ($defaults as $slice): ?>
                        <li class="border-b border-gray-100 pb-2 last:border-0 dark:border-gray-800">
                            <span class="font-semibold text-gray-900 dark:text-white"><?php echo (int) $slice['id']; ?>. <?php echo HTML::chars($slice['name']); ?></span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400"><?php echo HTML::chars(implode(' · ', $slice['categories'])); ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                </details>
            </section>
        </aside>
    </div>
</div>
