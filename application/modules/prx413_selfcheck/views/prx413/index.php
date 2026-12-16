<?php defined('SYSPATH') or die('No direct script access.');

/**
 * /prx413_selfcheck — набор проверяемых модулей и кнопка запуска.
 *
 * Переменные контроллера: $modules, $enabled_count, $last_run, $recent,
 * $storage_error, $error, $notice, $csrf, $can_run.
 * Две формы на странице: запуск (POST /run) и сохранение галочек
 * (POST /settings). Обе несут csrf; вложенных форм нет.
 */
$run_states = [
    'passed'  => ['Успешно', 'prx-badge-ok', 'fa-circle-check'],
    'warning' => ['С предупреждениями', 'prx-badge-run', 'fa-triangle-exclamation'],
    'failed'  => ['Есть ошибки', 'prx-badge-err', 'fa-circle-xmark'],
    'error'   => ['Прогон прерван', 'prx-badge-err', 'fa-plug-circle-xmark'],
    'running' => ['Идёт', 'prx-badge-wait', 'fa-circle-notch'],
];
$last_state = $last_run ? ($run_states[$last_run['status']] ?? $run_states['error']) : NULL;
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-16 sm:px-6 lg:px-8">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Платформа', '/'], ['Самопроверка модулей']],
        'title'  => 'Самопроверка модулей',
        'pill'   => ['после обновления · prx413', 'fa-vial-circle-check'],
        'lead'   => 'Отметьте модули, которые важны на стенде, и после выката кода нажмите одну кнопку. Проверки только читают: манифест, маршрут, права, таблицы, классы, каналы воркера и безопасные методы сервисов. Результат сохраняется — видно, что именно сломалось и когда.',
        'actions' => [
            ['label' => 'Монитор очереди', 'href' => '/prx120_jobs/monitor', 'icon' => 'fa-list-check', 'role' => 'secondary', 'acl' => 'prx120.monitor'],
        ],
    ]); ?>

    <?php if ($notice !== ''): ?>
        <?php echo View::factory('partials/flash', ['flash' => ['type' => 'ok', 'text' => $notice]]); ?>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <?php echo View::factory('partials/flash', ['flash' => ['type' => 'err', 'text' => $error]]); ?>
    <?php endif; ?>
    <?php if ($storage_error !== ''): ?>
        <?php echo View::factory('partials/flash', ['flash' => ['type' => 'err', 'text' => $storage_error]]); ?>
    <?php endif; ?>

    <div class="mt-6 grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="min-w-0 space-y-6">
            <section class="prx-card" aria-labelledby="sc-run">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 id="sc-run" class="prx-h3"><i class="fas fa-play mr-2 text-blue-500" aria-hidden="true"></i>Проверить сейчас</h2>
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Будут проверены модули, отмеченные ниже: <span class="font-semibold text-gray-900 dark:text-white"><?php echo (int) $enabled_count; ?></span> из <?php echo count($modules); ?>. Ни одна проверка не меняет данные.</p>
                    </div>
                    <?php if ($last_run && $last_state): ?>
                    <a class="prx-link text-sm" href="/prx413_selfcheck/run/<?php echo (int) $last_run['id']; ?>">Последний прогон #<?php echo (int) $last_run['id']; ?></a>
                    <?php endif; ?>
                </div>

                <?php if ($last_run && $last_state): ?>
                <div class="mt-4 flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    <span class="prx-badge <?php echo $last_state[1]; ?>"><span class="prx-dot"></span><?php echo HTML::chars($last_state[0]); ?></span>
                    <span class="text-sm text-gray-600 dark:text-gray-300">
                        <?php echo HTML::chars(date('d.m.Y H:i', strtotime((string) $last_run['created_at']))); ?> ·
                        проверок <?php echo (int) $last_run['checks_total']; ?> ·
                        ошибок <span class="<?php echo (int) $last_run['checks_fail'] > 0 ? 'font-semibold text-rose-600 dark:text-rose-400' : ''; ?>"><?php echo (int) $last_run['checks_fail']; ?></span> ·
                        предупреждений <span class="<?php echo (int) $last_run['checks_warn'] > 0 ? 'font-semibold text-amber-600 dark:text-amber-400' : ''; ?>"><?php echo (int) $last_run['checks_warn']; ?></span> ·
                        <?php echo (int) $last_run['duration_ms']; ?> мс
                    </span>
                </div>
                <?php endif; ?>

                <?php if ($can_run): ?>
                <form method="post" action="/prx413_selfcheck/run" class="mt-4">
                    <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                    <button class="prx-btn-process" type="submit" <?php echo $enabled_count === 0 ? 'disabled' : ''; ?>>
                        <i class="fas fa-vial-circle-check mr-1" aria-hidden="true"></i>Проверить выбранные модули
                    </button>
                    <p class="prx-hint mt-2">Прогон синхронный: обычно секунды. Если модуль ждёт внешний шлюз, проверка ответит ошибкой, а не повиснет навсегда.</p>
                </form>
                <?php else: ?>
                <p class="prx-hint mt-4">Запуск требует права <code>prx413.run</code>.</p>
                <?php endif; ?>
            </section>

            <section class="prx-card" aria-labelledby="sc-settings">
                <h2 id="sc-settings" class="prx-h3"><i class="fas fa-list-check mr-2 text-blue-500" aria-hidden="true"></i>Какие модули проверять</h2>
                <p class="prx-hint mt-2">Список строится из манифестов подключённых модулей — новый модуль появится здесь сам. «Глубокие проверки» означают, что у модуля есть таблицы, сервисы или канал воркера в реестре <code>config/prx413_registry.php</code>.</p>
                <form method="post" action="/prx413_selfcheck/settings" class="mt-4">
                    <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                    <fieldset <?php echo $can_run ? '' : 'disabled'; ?>>
                        <legend class="sr-only">Модули для проверки</legend>
                        <div class="grid gap-2 md:grid-cols-2">
                            <?php foreach ($modules as $module): ?>
                            <label class="flex items-start gap-2 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                                <input class="mt-1" type="checkbox" name="modules[]" value="<?php echo HTML::chars($module['name']); ?>" <?php echo $module['enabled'] ? 'checked' : ''; ?>>
                                <span class="min-w-0">
                                    <span class="block text-sm font-semibold text-gray-900 dark:text-white"><?php echo HTML::chars($module['title']); ?></span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400"><span class="font-mono"><?php echo HTML::chars($module['name']); ?></span> · <?php echo (int) $module['checks']; ?> проверок<?php if ($module['deep']): ?> · глубокие<?php endif; ?><?php if ($module['status'] !== ''): ?> · <?php echo HTML::chars($module['status']); ?><?php endif; ?></span>
                                </span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <?php if ($can_run): ?>
                    <div class="mt-4">
                        <button class="prx-btn-cta" type="submit"><i class="fas fa-floppy-disk mr-1" aria-hidden="true"></i>Сохранить набор</button>
                        <p class="prx-hint mt-2">Снятые галочки сохраняются, но результаты прошлых прогонов остаются в истории. Хранятся последние <?php echo (int) Service_Prx413_Runner::RETENTION_RUNS; ?> прогонов.</p>
                    </div>
                    <?php endif; ?>
                </form>
            </section>
        </div>

        <aside class="min-w-0 space-y-6" aria-label="Что проверяется и история">
            <section class="prx-card" aria-labelledby="sc-what">
                <h2 id="sc-what" class="prx-h3"><i class="fas fa-magnifying-glass-chart mr-2 text-blue-500" aria-hidden="true"></i>Что проверяется</h2>
                <ul class="mt-3 space-y-2 text-sm text-gray-700 dark:text-gray-200">
                    <li><span class="font-semibold text-gray-900 dark:text-white">Манифест</span> — файл читается, <code>id</code>/<code>slug</code> совпадают с папкой.</li>
                    <li><span class="font-semibold text-gray-900 dark:text-white">Маршрут</span> — <code>href</code> манифеста покрыт зарегистрированным маршрутом.</li>
                    <li><span class="font-semibold text-gray-900 dark:text-white">ACL</span> — ключ права объявлен и содержит роли.</li>
                    <li><span class="font-semibold text-gray-900 dark:text-white">Таблицы</span> — <code>prx_NNN_*</code> существуют в текущей БД.</li>
                    <li><span class="font-semibold text-gray-900 dark:text-white">Классы</span> — сервисы и фасады загружаются автозагрузкой.</li>
                    <li><span class="font-semibold text-gray-900 dark:text-white">Вызов</span> — безопасный метод сервиса отвечает (например, <code>stats()</code> очереди или <code>summary()</code> OCR).</li>
                    <li><span class="font-semibold text-gray-900 dark:text-white">Воркер</span> — канал объявлен в манифесте, обработчик лежит на диске, токен задан.</li>
                    <li><span class="font-semibold text-gray-900 dark:text-white">Окружение</span> — нужные переменные <code>.env</code> не пусты.</li>
                </ul>
                <p class="prx-hint mt-3">Ошибка одной проверки не мешает остальным: результаты сохраняются по одной строке, поэтому видно и «что упало», и «что успело пройти».</p>
            </section>

            <section class="prx-card" aria-labelledby="sc-history">
                <h2 id="sc-history" class="prx-h3"><i class="fas fa-clock-rotate-left mr-2 text-blue-500" aria-hidden="true"></i>История</h2>
                <?php if (empty($recent)): ?>
                <p class="prx-hint mt-2">Прогонов ещё не было. Нажмите «Проверить выбранные модули» — результат появится здесь.</p>
                <?php else: ?>
                <div class="mt-3 overflow-x-auto">
                    <table class="prx-table w-full text-sm">
                        <thead>
                            <tr><th scope="col">Прогон</th><th scope="col">Итог</th><th scope="col">Проверок</th><th scope="col">Когда</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recent as $run): ?>
                            <?php $state = $run_states[$run['status']] ?? $run_states['error']; ?>
                            <tr>
                                <td><a class="prx-link" href="/prx413_selfcheck/run/<?php echo (int) $run['id']; ?>">#<?php echo (int) $run['id']; ?></a></td>
                                <td><span class="prx-badge <?php echo $state[1]; ?>"><?php echo HTML::chars($state[0]); ?></span></td>
                                <td class="tabular-nums text-gray-600 dark:text-gray-300"><span class="text-emerald-600 dark:text-emerald-400"><?php echo (int) $run['checks_ok']; ?></span> / <span class="text-amber-600 dark:text-amber-400"><?php echo (int) $run['checks_warn']; ?></span> / <span class="text-rose-600 dark:text-rose-400"><?php echo (int) $run['checks_fail']; ?></span></td>
                                <td class="whitespace-nowrap text-gray-500 dark:text-gray-400"><?php echo HTML::chars(date('d.m H:i', strtotime((string) $run['created_at']))); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="prx-hint mt-2">Счётчики — успешно / предупреждения / ошибки.</p>
                <?php endif; ?>
            </section>
        </aside>
    </div>
</div>
