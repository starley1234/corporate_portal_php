<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Проверка поиска чувствительных данных: текст или файл → находки, подсветка, JSON.
 *
 * Переменные: $config, $health, $result, $preview, $error, $old, $csrf, $show_infra.
 */
$fmt = function (int $bytes): string {
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 0, ',', ' ').' МиБ' : number_format($bytes / 1024, 0, ',', ' ').' КиБ';
};
$old = $old ?? [];
$labels = [
    'credentials'   => 'Пароли и секреты',
    'tokens'        => 'Токены доступа',
    'api_keys'      => 'API-ключи',
    'personal_data' => 'Персональные данные',
    'financial'     => 'Финансовые',
    'network'       => 'Сетевые',
];
// Полные имена классов (Tailwind не видит склеенные строки).
$marks = [
    // Палитра дизайн-системы: rose — секреты (опасность), blue — персональные,
    // emerald — финансовые, gray — сетевые. Amber зарезервирован под предупреждения.
    'credentials'   => 'bg-rose-100 text-rose-900 dark:bg-rose-900/40 dark:text-rose-100',
    'tokens'        => 'bg-rose-100 text-rose-900 dark:bg-rose-900/40 dark:text-rose-100',
    'api_keys'      => 'bg-rose-100 text-rose-900 dark:bg-rose-900/40 dark:text-rose-100',
    'personal_data' => 'bg-blue-100 text-blue-900 dark:bg-blue-900/40 dark:text-blue-100',
    'financial'     => 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-100',
    'network'       => 'bg-gray-200 text-gray-900 dark:bg-gray-700 dark:text-gray-100',
];
$json = $result ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) : '';
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-16 sm:px-6 lg:px-8">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Администрирование', '/prx103_platform'], ['Поиск чувствительных данных']],
        'title'  => 'Поиск чувствительных данных',
        'pill'   => ['prx451 · Microsoft Presidio', 'fa-user-secret'],
        'lead'   => 'Найдите пароли, токены, API-ключи, персональные, финансовые и сетевые данные в тексте или коде. Данные не маскируются и не сохраняются.',
        'actions'=> [
            ['label' => 'API-доступ', 'href' => '/prx150_api_hub', 'icon' => 'fa-key', 'role' => 'secondary', 'acl' => 'prx150.admin'],
            ['label' => 'Документация', 'href' => '/prx150_api_hub/docs', 'icon' => 'fa-book', 'role' => 'secondary', 'acl' => 'prx150.admin'],
        ],
    ]); ?>

    <div class="mt-6 grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="min-w-0 space-y-5">
            <?php if ($error): ?>
                <section id="prx451-feedback" tabindex="-1" class="prx-card border-rose-300 dark:border-rose-800" role="alert">
                    <h2 class="prx-h3 text-rose-700 dark:text-rose-300"><i class="fas fa-triangle-exclamation mr-1.5" aria-hidden="true"></i>Не удалось проверить текст</h2>
                    <p class="mt-2 text-sm text-gray-700 dark:text-gray-200"><?php echo HTML::chars([
                        400 => 'Вставьте текст или выберите файл.',
                        413 => 'Текст больше допустимого размера. Разделите его на части.',
                        415 => 'Нужен текстовый файл в кодировке UTF-8, ASCII или ISO-8859-1.',
                        422 => 'Проверьте параметры: язык, кодировку, тип содержимого и порог.',
                        502 => 'Presidio вернул ошибку или некорректный ответ. Проверьте журнал контейнера.',
                        503 => 'Контейнер Presidio недоступен. Проверьте его адрес или повторите позже.',
                        504 => 'Presidio не успел ответить. Повторите позже или уменьшите текст.',
                    ][$error['status']] ?? 'Повторите попытку или проверьте настройки сервиса.'); ?></p>
                    <details class="mt-3">
                        <summary class="prx-hint cursor-pointer">Технические сведения</summary>
                        <p class="prx-hint mt-2">Код: <code><?php echo HTML::chars($error['code']); ?></code> · HTTP <?php echo (int) $error['status']; ?></p>
                        <?php if ( ! empty($error['details'])): ?>
                            <pre class="mt-2 overflow-auto rounded-lg bg-gray-900 p-3 text-xs text-gray-100"><?php echo HTML::chars(json_encode($error['details'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); ?></pre>
                        <?php endif; ?>
                    </details>
                </section>
            <?php endif; ?>

            <?php if ($result): ?>
                <section id="prx451-feedback" tabindex="-1" class="prx-card" aria-label="Результат проверки" aria-live="polite">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="prx-h3">
                            <?php if ($result['found_count'] > 0): ?>
                                <i class="fas fa-shield-halved mr-1.5 text-rose-500" aria-hidden="true"></i>Найдено: <?php echo (int) $result['found_count']; ?>
                            <?php else: ?>
                                <i class="fas fa-circle-check mr-1.5 text-emerald-500" aria-hidden="true"></i>Чувствительных данных не найдено
                            <?php endif; ?>
                        </h2>
                        <div class="flex flex-wrap gap-1.5">
                            <span class="prx-badge prx-badge-info"><?php echo HTML::chars($result['input_type']); ?></span>
                            <span class="prx-badge prx-badge-wait"><?php echo HTML::chars($result['encoding']); ?> · <?php echo HTML::chars($result['language']); ?></span>
                        </div>
                    </div>
                    <p class="prx-hint mt-2"><?php echo number_format((int) $result['input_length'], 0, ',', ' '); ?> символов<?php echo $result['truncated'] ? ' · показаны первые '.count($result['details']).' находок' : ''; ?></p>

                    <ul class="mt-3 flex flex-wrap gap-1.5" aria-label="По категориям">
                        <?php foreach ($result['categories'] as $category => $count): ?>
                            <?php if ($count > 0): ?>
                                <li class="rounded-md px-2 py-0.5 text-xs font-medium <?php echo $marks[$category] ?? ''; ?>"><?php echo HTML::chars($labels[$category] ?? $category); ?> · <?php echo (int) $count; ?></li>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </ul>

                    <?php if ($result['details']): ?>
                        <div class="mt-4 overflow-x-auto">
                            <table class="prx-table w-full text-sm">
                                <thead>
                                    <tr>
                                        <th scope="col">Тип</th>
                                        <th scope="col">Категория</th>
                                        <th scope="col" class="text-right">Позиция</th>
                                        <th scope="col" class="text-right">Строка</th>
                                        <th scope="col">Значение</th>
                                        <th scope="col" class="text-right">Score</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach (array_slice($result['details'], 0, 500) as $i => $d): ?>
                                        <tr id="prx451-d<?php echo (int) $i; ?>">
                                            <td><code class="text-xs"><?php echo HTML::chars($d['type']); ?></code><div class="prx-hint break-all"><?php echo HTML::chars($d['rule']); ?></div></td>
                                            <td><span class="whitespace-nowrap rounded-md px-1.5 py-0.5 text-xs <?php echo $marks[$d['category']] ?? ''; ?>"><?php echo HTML::chars($d['category']); ?></span></td>
                                            <td class="text-right tabular-nums whitespace-nowrap"><?php echo (int) $d['start_index']; ?>–<?php echo (int) $d['end_index']; ?></td>
                                            <td class="text-right tabular-nums"><?php echo (int) $d['line']; ?></td>
                                            <td class="max-w-xs"><code class="block max-h-24 overflow-auto whitespace-pre-wrap break-all text-xs"><?php echo HTML::chars(mb_substr($d['original_value'], 0, 400)); ?></code></td>
                                            <td class="text-right tabular-nums"><?php echo number_format((float) $d['score'], 2); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            <?php if (count($result['details']) > 500): ?>
                                <p class="prx-hint mt-2">В таблице первые 500 находок; полный список — в JSON ниже.</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($preview !== NULL AND $result['details']): ?>
                        <details class="mt-4" open>
                            <summary class="cursor-pointer text-sm font-semibold text-gray-700 dark:text-gray-200">Подсветка в тексте</summary>
                            <pre id="prx451-preview" class="mt-2 max-h-[32rem] overflow-auto whitespace-pre-wrap break-words rounded-lg border border-gray-200 bg-gray-50 p-4 text-xs leading-5 text-gray-800 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100" dir="auto"><?php
                                foreach ($preview as $segment)
                                {
                                    if ($segment['index'] === NULL)
                                    {
                                        echo HTML::chars($segment['text']);
                                        continue;
                                    }
                                    $d = $result['details'][$segment['index']];
                                    echo '<mark class="rounded-sm '.($marks[$d['category']] ?? '').'" title="'.HTML::chars($d['type'].' · '.$d['category']).'">'.HTML::chars($segment['text']).'</mark>';
                                }
                            ?></pre>
                        </details>
                    <?php endif; ?>

                    <details class="mt-4">
                        <summary class="cursor-pointer text-sm font-semibold text-gray-700 dark:text-gray-200">JSON-ответ</summary>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button type="button" class="prx-btn-secondary prx-btn-sm" data-prx-copy="#prx451-json">Копировать</button>
                            <button type="button" class="prx-btn-secondary prx-btn-sm" id="prx451-download">Скачать .json</button>
                        </div>
                        <pre id="prx451-json" class="mt-2 max-h-96 overflow-auto rounded-lg bg-gray-900 p-3 text-xs leading-4 text-gray-100"><?php echo HTML::chars((string) $json); ?></pre>
                    </details>
                </section>
            <?php endif; ?>

            <section class="prx-card" aria-labelledby="prx451-form">
                <h2 id="prx451-form" class="prx-h3"><i class="fas fa-magnifying-glass mr-2 text-blue-500" aria-hidden="true"></i>Проверить текст</h2>
                <p id="prx451-hint" class="prx-hint mt-2">Текст уходит в контейнер Presidio и не хранится на платформе. Вставьте текст или выберите файл — файл важнее.</p>
                <form method="post" action="/prx451_data_detection" enctype="multipart/form-data" class="mt-4 space-y-4" id="prx451-form-el"
                      data-max-bytes="<?php echo (int) $config['max_bytes']; ?>">
                    <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                    <label class="block">
                        <span class="prx-label">Текст, код, JSON, XML, HTML или Markdown</span>
                        <textarea class="prx-input mt-1 w-full font-mono text-xs" name="text" rows="10" spellcheck="false" aria-describedby="prx451-hint"
                                  placeholder="password = 'admin123'&#10;stripe.api_key = 'sk_live_…'&#10;Контакт: user@example.com"><?php echo HTML::chars((string) ($old['text'] ?? '')); ?></textarea>
                    </label>
                    <label class="block">
                        <span class="prx-label">или файл</span>
                        <input class="prx-input mt-1 w-full" id="prx451-file" type="file" name="file" aria-describedby="prx451-file-info">
                        <span id="prx451-file-info" class="prx-hint mt-1 block">UTF-8, ASCII или ISO-8859-1 · до <?php echo $fmt((int) $config['max_bytes']); ?></span>
                    </label>
                    <p id="prx451-file-error" class="prx-hint text-rose-700 dark:text-rose-300" role="alert" hidden></p>

                    <details class="rounded-lg border border-gray-200 px-3 py-2 dark:border-gray-700"<?php echo ($error['status'] ?? NULL) === 422 ? ' open' : ''; ?>>
                        <summary class="cursor-pointer text-sm font-semibold text-gray-700 dark:text-gray-200">Параметры</summary>
                        <div class="mt-4 grid gap-4 sm:grid-cols-2">
                            <label class="block">
                                <span class="prx-label">Тип содержимого</span>
                                <select class="prx-select mt-1 w-full" name="input_type">
                                    <?php foreach (array_merge(['auto'], $config['input_types']) as $type): ?>
                                        <option value="<?php echo HTML::chars($type); ?>"<?php echo ($old['input_type'] ?? 'auto') === $type ? ' selected' : ''; ?>><?php echo $type === 'auto' ? 'определить автоматически' : HTML::chars($type); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="block">
                                <span class="prx-label">Язык NLP-модели</span>
                                <select class="prx-select mt-1 w-full" name="language">
                                    <?php foreach ($config['languages'] as $language): ?>
                                        <option value="<?php echo HTML::chars($language); ?>"<?php echo ($old['language'] ?? '') === $language ? ' selected' : ''; ?>><?php echo HTML::chars($language); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="block">
                                <span class="prx-label">Кодировка файла</span>
                                <select class="prx-select mt-1 w-full" name="encoding">
                                    <?php foreach (['auto' => 'определить автоматически', 'utf-8' => 'UTF-8', 'ascii' => 'ASCII', 'iso-8859-1' => 'ISO-8859-1'] as $value => $label): ?>
                                        <option value="<?php echo $value; ?>"<?php echo ($old['encoding'] ?? 'auto') === $value ? ' selected' : ''; ?>><?php echo $label; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="block">
                                <span class="prx-label">Минимальный score</span>
                                <input class="prx-input mt-1 w-full" type="number" name="min_score" min="0" max="1" step="0.05" value="<?php echo HTML::chars((string) ($old['min_score'] ?? $config['min_score'])); ?>">
                            </label>
                        </div>
                        <fieldset class="mt-4">
                            <legend class="prx-label">Категории (пусто — все)</legend>
                            <div class="mt-2 flex flex-wrap gap-x-5 gap-y-2">
                                <?php foreach ($config['categories'] as $category): ?>
                                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                                        <input type="checkbox" name="categories[]" value="<?php echo HTML::chars($category); ?>" class="h-4 w-4 accent-blue-600">
                                        <?php echo HTML::chars($labels[$category] ?? $category); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                    </details>
                    <button class="prx-btn-process" type="submit" data-prx-busy-show="#prx451-busy">
                        <span data-prx-idle><i class="fas fa-user-secret mr-1" aria-hidden="true"></i>Найти чувствительные данные</span>
                        <span data-prx-busy class="hidden"><i class="fas fa-circle-notch prx-spin mr-1" aria-hidden="true"></i>Проверка · <span data-prx-clock>0:00</span></span>
                    </button>
                    <p id="prx451-busy" class="prx-hint mt-2 hidden" role="status" aria-live="polite">Большой текст проверяется частями, это может занять до <?php echo (int) $config['total_timeout']; ?> с.</p>
                </form>
            </section>
        </div>

        <aside class="min-w-0 space-y-5" aria-label="Контейнер Presidio и подключение API">
            <section class="prx-card" aria-labelledby="prx451-upstream">
                <h2 id="prx451-upstream" class="prx-h3">Presidio</h2>
                <dl class="mt-3 space-y-2 text-sm">
                    <div class="flex items-center justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">Состояние</dt><dd><?php echo $health['ok']
                        ? '<span class="prx-badge prx-badge-ok"><span class="prx-dot"></span>отвечает · '.(int) $health['ms'].' мс</span>'
                        : '<span class="prx-badge prx-badge-err"><span class="prx-dot"></span>'.HTML::chars($health['code']).'</span>'; ?></dd></div>
                    <?php if ( ! empty($show_infra)): ?>
                    <div class="flex items-center justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">Адрес</dt><dd class="break-all text-right font-mono text-xs text-gray-800 dark:text-gray-100"><?php echo HTML::chars($config['base_url']); ?>/analyze</dd></div>
                    <?php endif; ?>
                    <div class="flex items-center justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">Таймаут</dt><dd class="tabular-nums"><?php echo (int) $config['timeout']; ?> с на фрагмент · <?php echo (int) $config['total_timeout']; ?> с всего</dd></div>
                    <div class="flex items-center justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">Фрагмент</dt><dd class="tabular-nums"><?php echo $fmt((int) $config['chunk_bytes']); ?> · ×<?php echo (int) $config['concurrency']; ?> параллельно</dd></div>
                    <?php if ( ! empty($show_infra)): ?>
                    <div class="flex items-center justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">Ключ контейнера</dt><dd><?php echo $config['has_key'] ? '<span class="prx-badge prx-badge-ok"><span class="prx-dot"></span>задан</span>' : '<span class="prx-badge prx-badge-wait"><span class="prx-dot"></span>не нужен</span>'; ?></dd></div>
                    <?php endif; ?>
                </dl>
                <?php if ( ! empty($show_infra)): ?>
                <p class="prx-hint mt-3">Меняется в <code>.env</code>: <code>PRX451_PRESIDIO_URL</code>, <code>PRX451_LANGUAGES</code>, <code>PRX451_PRESIDIO_TIMEOUT</code>. Запуск контейнера — <code>docker run -d -p 4000:3000 mcr.microsoft.com/presidio-analyzer</code>, подробнее — <code>docs/integrations/data-detection.md</code>.</p>
                <?php endif; ?>
            </section>

            <section class="prx-card">
                <h2 class="prx-h3">API для потребителя</h2>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Ключ со scope <code>prx451.analyze</code> выдаёт администратор<?php if ( ! empty($show_infra)): ?> в <a class="prx-link" href="/prx150_api_hub">API-доступе</a><?php endif; ?>.</p>
                <pre class="mt-3 overflow-auto rounded-lg bg-gray-900 p-3 text-xs leading-5 text-gray-100"><code>POST /api/v1/data-detection/analyze
Authorization: Bearer prx_…
Content-Type: application/json

{"text": "password = 'admin123'"}</code></pre>
                <p class="prx-hint mt-2">Файл — multipart-поле <code>file</code>. Ответ: <code class="break-all">{"status","input_type","input_length","found_count","details":[…]}</code>.</p>
            </section>

            <section class="prx-card">
                <h2 class="prx-h3">Что ищется · <?php echo (int) $config['rule_count']; ?> правил + Presidio</h2>
                <dl class="mt-3 space-y-3 text-sm">
                    <?php foreach ($config['rules'] as $category => $rules): ?>
                        <div>
                            <dt><span class="rounded-md px-1.5 py-0.5 text-xs font-medium <?php echo $marks[$category] ?? ''; ?>"><?php echo HTML::chars($labels[$category] ?? $category); ?></span> <code class="prx-hint"><?php echo HTML::chars($category); ?></code></dt>
                            <dd class="prx-hint mt-1 break-words"><?php echo HTML::chars(implode(', ', $rules)); ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            </section>
        </aside>
    </div>
</div>

<?php echo View::factory('prx451/script'); ?>
