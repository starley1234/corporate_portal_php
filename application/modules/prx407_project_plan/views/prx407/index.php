<?php defined('SYSPATH') or die('No direct script access.');
$home = '/prx407_project_plan';
$state = $status['status'] ?? '';
$labels = ['ingest' => 'Читаем документы', 'facts' => 'Ищем факты', 'fill' => 'Заполняем форму', 'review' => 'План готов', 'approved' => 'Подтверждён', 'failed' => 'Ошибка'];
$badges = ['ingest' => 'prx-badge-run', 'facts' => 'prx-badge-run', 'fill' => 'prx-badge-run', 'review' => 'prx-badge-ok', 'approved' => 'prx-badge-ok', 'failed' => 'prx-badge-err'];
$messages = [
    'files_required' => 'Выберите хотя бы один документ.',
    'too_many_files' => 'Слишком много файлов.',
    'file_too_large' => 'Файл больше допустимого размера.',
    'request_too_large' => 'Файлы вместе больше допустимого размера. Загрузите меньше файлов.',
    'unsupported_file' => 'Нужен PDF, DOCX, XLSX или TXT. Расширение и содержимое файла должны совпадать.',
    'invalid_file' => 'Файл пуст или не загрузился. Приложите его ещё раз.',
    'invalid_document' => 'Документ повреждён, прочитать его не удалось.',
    'encrypted_document' => 'Документ защищён паролем. Снимите защиту и загрузите снова.',
    'file_unavailable' => 'Файл документа недоступен в хранилище. Создайте план заново.',
    'value_out_of_range' => 'Число слишком большое.',
    'title_is_fixed' => 'Название этой строки задано шаблоном, изменить его нельзя.',
    'nothing_to_accept' => 'В этой ячейке нет найденного значения. Введите число.',
    'export_unavailable' => 'Не удалось собрать XLSX. Обратитесь к администратору.',
    'no_text' => 'В документах нет текста.',
    'too_many_pages' => 'В документе слишком много страниц.',
    'text_too_large' => 'В документе слишком много текста. Разделите его на части.',
    'ocr_unavailable' => 'Это скан, а распознавание недоступно или не настроено на воркере.',
    'ocr_failed' => 'Не удалось распознать скан. Повторите обработку или загрузите файл с текстом.',
    'job_timeout' => 'Обработка не уложилась во время. Повторите её.',
    'worker_not_configured' => 'Обработка недоступна: на сайте не задан WORKER_API_TOKEN.',
    'worker_config' => 'Воркер не настроен: проверьте адрес сайта и WORKER_API_TOKEN.',
    'worker_auth' => 'Воркер не прошёл проверку токена: сверьте WORKER_API_TOKEN на сайте и воркере.',
    'llm_config' => 'У воркера не настроена локальная модель (LOCAL_API_URL, DEFAULT_LLM_MODEL).',
    'llm_unavailable' => 'Модель не отвечает. Повторите позже.',
    'invalid_result' => 'Модель не вернула ответ нужного вида. Повторите обработку.',
    'plan_busy' => 'План ещё обрабатывается. Дождитесь окончания.',
    'plan_not_ready' => 'План ещё не готов.',
    'plan_approved' => 'План уже подтверждён. Чтобы изменить его, исправьте нужное значение.',
    'invalid_value' => 'Нужно неотрицательное число, например 120 или 0,5.',
    'invalid_dossier' => 'Проверьте поля досье: изделий не больше девяти, часы — положительные числа.',
    'budget_exceeded' => 'Исчерпан лимит обработки. Повторите позже.',
    'storage_unavailable' => 'Хранилище файлов недоступно. Повторите позже.',
    'template_unavailable' => 'Шаблон плана не загружен: примените миграции prx407.',
    'version_not_found' => 'Такой версии нет.',
    'not_found' => 'План не найден: он удалён, истёк срок хранения или принадлежит другому сотруднику.',
    'service_unavailable' => 'Сервис временно недоступен. Повторите позже.',
];
$text = static fn (?string $code): string => $messages[$code] ?? 'Обработка остановилась. Повторите её или обратитесь к администратору.';
$processing = in_array($state, ['ingest', 'facts', 'fill'], TRUE);
$actions = $id > 0 ? [['label' => 'Новый план', 'href' => $home, 'icon' => 'fa-plus', 'role' => 'secondary']]
    : [['label' => 'API-доступ', 'href' => '/prx150_api_hub', 'icon' => 'fa-key', 'role' => 'secondary', 'acl' => 'prx150.admin']];
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-20 sm:px-6 lg:px-8">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => $id > 0 ? [['Главная', '/'], ['План проекта', $home], ['План № '.$id]] : [['Главная', '/'], ['План проекта']],
        'title' => $id > 0 && $status ? $status['title'] : 'План проекта',
        'pill' => ['Модуль prx407', 'fa-list-check'],
        'lead' => $id > 0 ? '' : 'Загрузите документы проекта — сервис заполнит форму плана и покажет, из какого места документа взято каждое число.',
        'actions' => $actions,
    ]); ?>

    <?php if ($error): ?>
    <div class="prx-flash prx-flash-err mt-6" role="alert">
        <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
        <span><?php echo HTML::chars($text($error['code'])); ?><?php if ( ! empty($error['details']['file'])): ?> Файл: <?php echo HTML::chars((string) $error['details']['file']); ?>.<?php endif; ?></span>
    </div>
    <?php endif; ?>

    <?php if ($id < 1): ?>
    <div class="mt-6 grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <section class="prx-card" aria-labelledby="prx407-upload">
            <h2 id="prx407-upload" class="prx-h3">Документы проекта</h2>
            <p class="prx-hint mt-2">ТЗ, ведомости, сметы, программы испытаний: PDF (в том числе скан), DOCX, XLSX, TXT. До <?php echo (int) $limits['files']; ?> файлов по <?php echo (int) round($limits['bytes'] / 1048576); ?> МБ<?php if ($limits['total'] < $limits['files'] * $limits['bytes']): ?>, вместе до <?php echo (int) floor($limits['total'] / 1048576); ?> МБ<?php endif; ?>.</p>
            <form method="post" action="<?php echo $home; ?>" enctype="multipart/form-data" class="mt-4 space-y-4" data-prx407-submit>
                <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                <div>
                    <label class="prx-label" for="prx407-files">Файлы</label>
                    <input class="prx-input mt-1 block w-full" id="prx407-files" name="files[]" type="file" multiple required data-max-bytes="<?php echo (int) $limits['total']; ?>" data-max-text="<?php echo HTML::chars($messages['request_too_large']); ?>" accept=".pdf,.docx,.xlsx,.txt">
                </div>
                <div>
                    <label class="prx-label" for="prx407-title">Название плана</label>
                    <input class="prx-input mt-1 block w-full" id="prx407-title" name="title" maxlength="300" placeholder="Необязательно: возьмём из документов">
                </div>
                <button class="prx-btn-process" type="submit"><i class="fas fa-play" aria-hidden="true"></i>Построить план</button>
            </form>
        </section>
        <section class="prx-card" aria-labelledby="prx407-recent">
            <h2 id="prx407-recent" class="prx-h3">Мои планы</h2>
            <?php if ($plans === []): ?><p class="prx-hint mt-2">Планов пока нет.</p><?php endif; ?>
            <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700/60">
                <?php foreach ($plans as $p): ?>
                <li class="flex items-center justify-between gap-3 py-3">
                    <div class="min-w-0">
                        <a class="prx-link block truncate" href="<?php echo $home.'/'.$p['id']; ?>"><?php echo HTML::chars($p['title']); ?></a>
                        <span class="prx-hint"><?php echo date('d.m.Y H:i', strtotime($p['created_at'])); ?> · файлов: <?php echo $p['files']; ?><?php echo $p['version'] ? ' · версия '.$p['version'] : ''; ?></span>
                    </div>
                    <span class="prx-badge <?php echo $badges[$p['status']]; ?> shrink-0"><?php echo $labels[$p['status']]; ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
            <p class="prx-hint mt-3">Планы видите только вы. Черновик хранится <?php echo (int) round($limits['ttl'] / 24); ?> дн.</p>
        </section>
    </div>

    <?php elseif ($processing || $state === 'failed'): ?>
    <section class="prx-card mt-6" role="status" aria-live="polite" <?php if ($processing) echo 'data-prx407-pending="'.$home.'/'.$id.'/status"'; ?>>
        <h2 class="prx-h3">
            <i class="fas <?php echo $processing ? 'fa-circle-notch prx-spin text-blue-500' : 'fa-circle-exclamation text-rose-500'; ?> mr-2" aria-hidden="true"></i><span><?php echo $labels[$state]; ?></span>
        </h2>
        <?php if ($state === 'failed'): ?><p class="mt-2 text-sm text-gray-700 dark:text-gray-200"><?php echo HTML::chars($text($status['error']['code'])); ?></p><?php endif; ?>
        <ol class="mt-4 grid gap-3 sm:grid-cols-3">
            <?php foreach (['ingest' => 'Документы', 'facts' => 'Факты', 'fill' => 'Форма плана'] as $kind => $name): $s = $status['steps'][$kind]; $n = $s['done'] + $s['failed']; ?>
            <li class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="flex justify-between text-sm"><span class="font-semibold"><?php echo $name; ?></span><span class="prx-hint" data-prx407-count="<?php echo $kind; ?>"><?php echo $s['total'] ? $n.' из '.$s['total'] : '—'; ?></span></div>
                <progress class="mt-2 block h-2 w-full appearance-none overflow-hidden rounded-full border-0 bg-gray-200 dark:bg-gray-700 [&::-moz-progress-bar]:bg-blue-600 [&::-webkit-progress-bar]:bg-gray-200 dark:[&::-webkit-progress-bar]:bg-gray-700 [&::-webkit-progress-value]:bg-blue-600" data-prx407-bar="<?php echo $kind; ?>" value="<?php echo $n; ?>" max="<?php echo max(1, $s['total']); ?>" aria-label="<?php echo $name; ?>"></progress>
            </li>
            <?php endforeach; ?>
        </ol>
        <ul class="mt-4 space-y-1 text-sm">
            <?php foreach ($status['files'] as $f): ?>
            <li><i class="fas <?php echo ['ready' => 'fa-check text-emerald-500', 'failed' => 'fa-xmark text-rose-500'][$f['status']] ?? 'fa-clock text-gray-400'; ?> mr-2" aria-hidden="true"></i><?php echo HTML::chars($f['name']); ?><?php if (isset($f['error'])): ?> — <?php echo HTML::chars($text($f['error']['code'])); ?><?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
        <?php if ($processing): ?><p class="prx-hint mt-4">Страницу можно закрыть: план появится в списке.</p><?php endif; ?>
        <div class="mt-4 flex flex-wrap gap-3">
            <?php if ($state === 'failed'): ?>
            <form method="post" action="<?php echo $home.'/'.$id; ?>/retry"><input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>"><button class="prx-btn-process" type="submit"><i class="fas fa-rotate-right" aria-hidden="true"></i>Повторить</button></form>
            <?php endif; ?>
            <form method="post" action="<?php echo $home.'/'.$id; ?>/delete"><input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>"><button class="prx-btn-danger" type="submit" data-prx-arm="Точно удалить?"><i class="fas fa-trash" aria-hidden="true"></i>Удалить</button></form>
        </div>
    </section>

    <?php elseif ($document): ?>
        <?php echo View::factory('prx407/plan', compact('id', 'home', 'csrf', 'document', 'history', 'version', 'status', 'text')); ?>
    <?php endif; ?>
</div>
