<?php defined('SYSPATH') or die('No direct script access.');
$state = $job['status'] ?? '';
$pending = in_array($state, ['queued', 'running'], TRUE);
$labels = ['queued' => 'В очереди', 'running' => 'Обрабатывается', 'succeeded' => 'Готово', 'failed' => 'Ошибка'];
$badges = ['queued' => 'prx-badge-wait', 'running' => 'prx-badge-run', 'succeeded' => 'prx-badge-ok', 'failed' => 'prx-badge-err'];
$errors = [
    'source_required' => 'Добавьте текст учебного материала.',
    'source_too_large' => 'Текст превышает допустимые 200 000 символов.',
    'file_required' => 'Выберите PDF или DOCX-файл.',
    'file_too_large' => 'Файл больше допустимых 10 MiB.',
    'unsupported_file_type' => 'Поддерживаются только PDF и DOCX.',
    'invalid_question_count' => 'Укажите количество вопросов от 1 до 50.',
    'invalid_difficulty' => 'Выберите уровень сложности из списка.',
    'worker_not_configured' => 'Очередь обработки не настроена. Обратитесь к администратору.',
    'storage_unavailable' => 'Приватное хранилище временно недоступно. Повторите позже.',
    'llm_config' => 'На worker не настроена языковая модель.',
    'llm_unavailable' => 'Языковая модель временно недоступна. Попробуйте позже.',
    'ocr_config' => 'На worker не настроен OCR для PDF.',
    'ocr_unavailable' => 'OCR не установлен или недоступен на worker.',
    'invalid_document' => 'Не удалось прочитать документ. Проверьте, что PDF/DOCX не повреждён.',
    'insufficient_source' => 'В материале недостаточно содержания для заданного количества достоверных вопросов. Попробуйте меньше вопросов или дополните текст.',
    'generation_invalid' => 'Не удалось получить корректный набор вопросов. Повторите запрос.',
    'not_found' => 'Задание не найдено, срок хранения истёк или оно принадлежит другому пользователю.',
    'service_unavailable' => 'Сервис временно недоступен. Повторите позже.',
];
$code = $error ?? ($job['error']['code'] ?? NULL);
$result = $state === 'succeeded' ? ($job['result'] ?? NULL) : NULL;
?>
<div class="space-y-6">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Обучение', '/prx304_learning'], ['Генерация тестов']],
        'title' => 'Генерация тестовых вопросов',
        'pill' => ['Обучение · prx304', 'fa-graduation-cap'],
        'lead' => 'Создайте черновик вопросов с вариантами ответов из текста учебного материала, PDF или DOCX.',
    ]); ?>

    <?php if ($code): ?>
    <section class="prx-card border-rose-200 dark:border-rose-900" role="alert">
        <h2 class="prx-h3 text-rose-700 dark:text-rose-300"><i class="fas fa-triangle-exclamation mr-2" aria-hidden="true"></i>Не удалось выполнить запрос</h2>
        <p class="mt-2 text-sm text-gray-700 dark:text-gray-200"><?php echo HTML::chars($errors[$code] ?? 'Проверьте настройки сервиса и повторите запрос.'); ?></p>
        <p class="prx-hint mt-2">Код ошибки: <code><?php echo HTML::chars($code); ?></code></p>
    </section>
    <?php endif; ?>

    <?php if ($id > 0 && $job): ?>
    <section class="prx-card <?php echo $pending ? 'border-blue-200 dark:border-blue-900' : ''; ?>" role="status" aria-live="polite" <?php if ($pending): ?>data-prx304-pending<?php endif; ?>>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="prx-h3"><i class="fas <?php echo $pending ? 'fa-circle-notch prx-spin text-blue-500' : ($state === 'succeeded' ? 'fa-circle-check text-emerald-500' : 'fa-circle-exclamation text-rose-500'); ?> mr-2" aria-hidden="true"></i><?php echo HTML::chars($labels[$state] ?? $state); ?></h2>
            <span class="prx-badge <?php echo $badges[$state] ?? 'prx-badge-info'; ?>"><?php echo HTML::chars($labels[$state] ?? $state); ?></span>
        </div>
        <p class="prx-hint mt-2">Задание #<?php echo (int) $id; ?><?php if ($pending): ?> · страница обновится автоматически<?php endif; ?></p>
        <?php if ($state === 'queued'): ?><p class="prx-hint mt-2">Ожидаем worker. Обычно обработка занимает от нескольких секунд до пары минут.</p><?php endif; ?>
    </section>

    <?php if (is_array($result) && ! empty($result['questions'])): ?>
    <section class="space-y-4" aria-labelledby="prx304-result-title">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="prx304-result-title" class="prx-h2">Черновик · <?php echo count($result['questions']); ?> вопросов</h2>
            <a class="prx-btn-secondary prx-btn-sm" href="/prx304_learning"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Создать ещё</a>
        </div>
        <p class="prx-hint">Проверьте точность вопросов и ответов по исходному материалу перед публикацией.</p>
        <?php foreach ($result['questions'] as $index => $question): ?>
        <article class="prx-card" aria-labelledby="prx304-question-<?php echo (int) $index; ?>">
            <h3 id="prx304-question-<?php echo (int) $index; ?>" class="prx-h3"><span class="prx-pill mr-2"><?php echo (int) ($index + 1); ?></span><?php echo HTML::chars($question['question']); ?></h3>
            <ol class="mt-4 space-y-2">
                <?php foreach ($question['options'] as $optionIndex => $option): ?>
                <li class="flex gap-3 rounded-lg border border-gray-200 px-3 py-2 text-sm dark:border-gray-700 <?php echo ((int) $question['correct_option'] === $optionIndex + 1) ? 'bg-emerald-50 dark:bg-emerald-950/30' : ''; ?>">
                    <span class="font-semibold text-gray-500"><?php echo chr(65 + $optionIndex); ?>.</span>
                    <span class="text-gray-800 dark:text-gray-100"><?php echo HTML::chars($option); ?></span>
                    <?php if ((int) $question['correct_option'] === $optionIndex + 1): ?><span class="ml-auto whitespace-nowrap text-xs font-semibold text-emerald-700 dark:text-emerald-300"><i class="fas fa-check mr-1" aria-hidden="true"></i>Верный ответ</span><?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ol>
            <p class="prx-hint mt-3"><strong>Правильный ответ:</strong> <?php echo HTML::chars($question['answer']); ?></p>
            <?php if ( ! empty($question['explanation'])): ?><p class="prx-hint mt-2"><strong>Пояснение:</strong> <?php echo HTML::chars($question['explanation']); ?></p><?php endif; ?>
        </article>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php elseif ($id > 0): ?>
        <a class="prx-btn-secondary" href="/prx304_learning">Вернуться к созданию</a>
    <?php else: ?>
    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(18rem,2fr)]">
        <section class="prx-card" aria-labelledby="prx304-form-title">
            <h2 id="prx304-form-title" class="prx-h3"><i class="fas fa-file-circle-plus mr-2 text-blue-500" aria-hidden="true"></i>Исходный материал</h2>
            <p class="prx-hint mt-2">Материалы используются только для этой генерации. Исходный файл удаляется после обработки; результат хранится до 24 часов.</p>
            <form method="post" action="/prx304_learning" enctype="multipart/form-data" class="mt-5 space-y-5" data-prx304-submit>
                <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                <fieldset>
                    <legend class="prx-label">Источник</legend>
                    <div class="mt-2 flex flex-wrap gap-3">
                        <label class="prx-chip <?php echo $form['source_mode'] !== 'file' ? 'is-on' : ''; ?>"><input type="radio" name="source_mode" value="text" <?php echo $form['source_mode'] !== 'file' ? 'checked' : ''; ?>> Вставить текст</label>
                        <label class="prx-chip <?php echo $form['source_mode'] === 'file' ? 'is-on' : ''; ?>"><input type="radio" name="source_mode" value="file" <?php echo $form['source_mode'] === 'file' ? 'checked' : ''; ?>> Загрузить PDF или DOCX</label>
                    </div>
                </fieldset>
                <div data-prx304-text-panel <?php echo $form['source_mode'] === 'file' ? 'hidden' : ''; ?>>
                    <label class="prx-label" for="prx304-source-text">Текст материала</label>
                    <textarea class="prx-textarea mt-1 w-full" id="prx304-source-text" name="source_text" rows="12" maxlength="200000" placeholder="Вставьте сюда регламент, инструкцию или учебный материал…" <?php echo $form['source_mode'] !== 'file' ? 'required' : ''; ?>><?php echo HTML::chars($form['source_text']); ?></textarea>
                    <p class="prx-hint mt-1">Не более 200 000 символов. Язык вопросов будет соответствовать языку источника.</p>
                </div>
                <div data-prx304-file-panel <?php echo $form['source_mode'] === 'file' ? '' : 'hidden'; ?>>
                    <label class="prx-label" for="prx304-file">Файл учебного материала</label>
                    <input class="prx-input mt-1 block w-full" id="prx304-file" name="file" type="file" accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document" <?php echo $form['source_mode'] === 'file' ? 'required' : ''; ?>>
                    <p class="prx-hint mt-1">PDF (в том числе сканированный) или DOCX, размер до 10 MiB.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="prx-label" for="prx304-count">Количество вопросов</label>
                        <input class="prx-input mt-1 w-full" id="prx304-count" name="question_count" type="number" min="1" max="50" value="<?php echo HTML::chars($form['question_count']); ?>" required>
                    </div>
                    <div>
                        <label class="prx-label" for="prx304-difficulty">Сложность</label>
                        <select class="prx-select mt-1 w-full" id="prx304-difficulty" name="difficulty">
                            <?php foreach (['mixed' => 'Смешанная', 'easy' => 'Базовая', 'medium' => 'Средняя', 'hard' => 'Повышенная'] as $value => $label): ?>
                            <option value="<?php echo HTML::chars($value); ?>" <?php echo $form['difficulty'] === $value ? 'selected' : ''; ?>><?php echo HTML::chars($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <button class="prx-btn-process" type="submit" data-prx304-submit-button>
                    <span data-prx-idle><i class="fas fa-wand-magic-sparkles mr-2" aria-hidden="true"></i>Сгенерировать вопросы</span>
                    <span data-prx-busy class="hidden"><i class="fas fa-circle-notch prx-spin mr-2" aria-hidden="true"></i>Отправка · <span data-prx-clock>0:00</span></span>
                </button>
            </form>
        </section>

        <aside class="space-y-5" aria-label="Как работает генерация">
            <section class="prx-card">
                <h2 class="prx-h3"><i class="fas fa-list-check mr-2 text-blue-500" aria-hidden="true"></i>Что будет в результате</h2>
                <ul class="mt-3 list-disc space-y-2 pl-5 text-sm text-gray-700 dark:text-gray-200">
                    <li>Вопросы и 3–4 варианта ответа.</li>
                    <li>Отмеченный правильный вариант и пояснение по источнику.</li>
                    <li>Черновик на языке исходного материала.</li>
                </ul>
            </section>
            <section class="prx-card">
                <h2 class="prx-h3"><i class="fas fa-shield-halved mr-2 text-blue-500" aria-hidden="true"></i>Проверка обязательна</h2>
                <p class="mt-3 text-sm text-gray-700 dark:text-gray-200">ИИ может ошибиться или неверно истолковать текст. Сверьте вопросы и ответы с оригиналом перед использованием в тестировании сотрудников.</p>
            </section>
            <section class="prx-card">
                <h2 class="prx-h3"><i class="fas fa-plug mr-2 text-blue-500" aria-hidden="true"></i>API для интеграции</h2>
                <p class="mt-3 text-sm text-gray-700 dark:text-gray-200">Машинный API доступен по scope <code>prx304.generate</code>:</p>
                <ul class="mt-2 space-y-2 text-sm text-gray-700 dark:text-gray-200">
                    <li><code>POST /api/v1/learning-question-sets</code> — создать набор;</li>
                    <li><code>GET /api/v1/learning-question-sets/{job_id}</code> — получить статус и результат.</li>
                </ul>
                <p class="prx-hint mt-3">Задания сотрудника и API-ключа изолированы друг от друга.</p>
            </section>
        </aside>
    </div>
    <?php endif; ?>

    <?php if ($recent): ?>
    <section class="prx-card" aria-labelledby="prx304-recent-title">
        <h2 id="prx304-recent-title" class="prx-h3"><i class="fas fa-clock-rotate-left mr-2 text-blue-500" aria-hidden="true"></i>Мои последние генерации</h2>
        <div class="mt-3 overflow-x-auto">
            <table class="prx-table w-full text-sm">
                <thead><tr><th scope="col">Задание</th><th scope="col">Статус</th><th scope="col">Создано</th></tr></thead>
                <tbody>
                <?php foreach ($recent as $row): ?>
                <tr>
                    <td><a class="prx-link" href="/prx304_learning/<?php echo (int) $row['job_id']; ?>">#<?php echo (int) $row['job_id']; ?></a></td>
                    <td><span class="prx-badge <?php echo $badges[$row['status']] ?? 'prx-badge-info'; ?>"><?php echo HTML::chars($labels[$row['status']] ?? $row['status']); ?></span></td>
                    <td class="whitespace-nowrap text-gray-500 dark:text-gray-400"><?php echo HTML::chars(date('d.m.Y H:i', strtotime($row['created_at']))); ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
</div>
