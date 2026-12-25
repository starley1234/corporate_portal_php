<?php
/**
 * /prx410_drawing_reader/view/<id> — статус задания и сводка результата.
 *
 * @var array  $read, $state, $codes
 * @var int    $attempt
 * @var ?string $error_code
 * @var bool   $refresh
 */
$state_labels = ['queued' => 'В очереди', 'running' => 'Обрабатывается', 'succeeded' => 'Готово', 'failed' => 'Ошибка'];
$kind_labels = ['assembly' => 'Сборочный чертёж', 'electrical' => 'Электрическая схема'];
$summary = is_string($read['summary'] ?? NULL) ? json_decode($read['summary'], TRUE) : ($read['summary'] ?? NULL);
$id = (int) $read['id'];
?>
<?php if ($refresh): ?>
<meta http-equiv="refresh" content="5">
<?php endif; ?>
<div class="prx-page">
    <p class="text-sm"><a class="prx-link" href="/prx410_drawing_reader">← ко всем заданиям</a></p>
    <h1 class="prx-h1 mt-2">Задание #<?php echo $id; ?></h1>

    <div class="prx-card mt-4" aria-live="polite">
        <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
            <div><dt class="prx-label">Статус</dt>
                <dd class="text-gray-900 dark:text-white"><?php echo HTML::chars($state_labels[$state] ?? $state); ?><?php echo $attempt > 0 ? ' (попытка '.(int) $attempt.')' : ''; ?></dd></div>
            <div><dt class="prx-label">Вид</dt>
                <dd><?php echo HTML::chars($kind_labels[$read['kind']] ?? (string) $read['kind']); ?></dd></div>
            <div><dt class="prx-label">Формат</dt>
                <dd><?php echo strtoupper(HTML::chars((string) $read['source'])); ?></dd></div>
            <div><dt class="prx-label">Создано</dt>
                <dd><?php $ts = strtotime((string) $read['created_at']); echo $ts !== FALSE ? HTML::chars(date('d.m.Y H:i', $ts)) : '—'; ?></dd></div>
        </dl>

        <?php if ($state === 'queued' || $state === 'running'): ?>
        <p class="prx-hint mt-4">Страница обновляется сама каждые 5 секунд. Большие PDF разбираются дольше.</p>
        <?php endif; ?>

        <?php if ($state === 'failed'): ?>
        <div class="mt-4 rounded-xl border border-gray-200 p-3 dark:border-gray-700" role="alert">
            <p class="text-sm font-semibold text-red-600 dark:text-red-400">Разбор не выполнен<?php echo $error_code ? ': '.HTML::chars($error_code) : ''; ?></p>
            <?php if ($error_code && isset($codes[$error_code])): ?>
            <p class="mt-1 text-sm text-gray-700 dark:text-gray-200"><?php echo HTML::chars($codes[$error_code]); ?></p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($state === 'succeeded' && is_array($summary)): ?>
        <div class="mt-4">
            <h2 class="prx-label">Сводка</h2>
            <ul class="mt-2 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                <li class="rounded-xl border border-gray-200 p-3 dark:border-gray-700"><span class="block text-xs text-gray-500">листы</span><span class="tabular-nums text-lg"><?php echo (int) ($summary['sheets'] ?? 0); ?></span></li>
                <li class="rounded-xl border border-gray-200 p-3 dark:border-gray-700"><span class="block text-xs text-gray-500">сущности</span><span class="tabular-nums text-lg"><?php echo (int) ($summary['entities'] ?? 0); ?></span></li>
                <li class="rounded-xl border border-gray-200 p-3 dark:border-gray-700"><span class="block text-xs text-gray-500">связи</span><span class="tabular-nums text-lg"><?php echo (int) ($summary['relations'] ?? 0); ?></span></li>
                <li class="rounded-xl border border-gray-200 p-3 dark:border-gray-700"><span class="block text-xs text-gray-500">предупреждения</span><span class="tabular-nums text-lg"><?php echo (int) ($summary['warnings'] ?? 0); ?></span></li>
            </ul>
            <p class="mt-4"><a class="prx-btn-cta" href="/prx410_drawing_reader/result/<?php echo $id; ?>"><i class="fas fa-file-code mr-1" aria-hidden="true"></i>Скачать drawing-result.v1 (JSON)</a></p>
            <p class="prx-hint mt-2">Каждая сущность несёт статус (auto, review, dropped), уверенность и проверки. Поля, которые код не смог подтвердить, помечены.</p>
        </div>
        <?php endif; ?>
    </div>
</div>
