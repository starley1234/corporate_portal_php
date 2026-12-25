<?php
/**
 * /prx410_drawing_reader — загрузка чертежа и список заданий.
 * Данные приходят из контроллера; разметка — page-kit `.prx-*`.
 *
 * @var array  $rows, $kinds
 * @var string $error, $storage_error, $kind, $profile, $csrf, $idem_key
 * @var int    $max_mb
 */
$kind_labels = ['assembly' => 'Сборочный чертёж', 'electrical' => 'Электрическая схема'];
$state_labels = ['queued' => 'в очереди', 'running' => 'обрабатывается', 'succeeded' => 'готово', 'failed' => 'ошибка'];
?>
<div class="prx-page">
    <h1 class="prx-h1">Чтение чертежей</h1>
    <p class="prx-hint mt-1">Сборочные и электрические чертежи (DXF или PDF-лист) → структурированный результат
        для информационных систем и LLM: листы, позиции, связи, предупреждения.</p>

    <?php if ($error !== ''): ?>
    <div class="prx-card mt-4" role="alert">
        <p class="text-sm text-red-600 dark:text-red-400"><?php echo HTML::chars($error); ?></p>
    </div>
    <?php endif; ?>
    <?php if ($storage_error !== ''): ?>
    <div class="prx-card mt-4" role="status">
        <p class="text-sm text-gray-700 dark:text-gray-200"><?php echo HTML::chars($storage_error); ?></p>
    </div>
    <?php endif; ?>

    <section aria-labelledby="drw-new" class="mt-6">
        <h2 id="drw-new" class="text-sm font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Новый чертёж</h2>
        <form method="post" action="/prx410_drawing_reader" enctype="multipart/form-data" class="prx-card mt-3 space-y-4">
            <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
            <input type="hidden" name="idem_key" value="<?php echo HTML::chars($idem_key); ?>">

            <div>
                <label class="prx-label" for="drw-file">Файл (DXF или PDF, до <?php echo (int) $max_mb; ?> МБ)</label>
                <input class="prx-input mt-1 w-full" id="drw-file" name="file" type="file" accept=".dxf,.pdf,application/pdf" required>
                <p class="prx-hint mt-1">Формат определяется по содержимому файла, не по расширению.</p>
            </div>

            <div>
                <label class="prx-label" for="drw-kind">Вид чертежа</label>
                <select class="prx-input mt-1 w-full sm:w-auto" id="drw-kind" name="kind">
                    <?php foreach ($kinds as $code): ?>
                    <option value="<?php echo HTML::chars($code); ?>"<?php echo $code === $kind ? ' selected' : ''; ?>>
                        <?php echo HTML::chars($kind_labels[$code] ?? $code); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <details>
                <summary class="prx-label cursor-pointer">Профиль разбора (JSON)</summary>
                <p class="prx-hint mt-1">Имена слоёв, шаблоны обозначений и цепей, допуски. Пустое поле — профиль по умолчанию.
                    Схему проверяет воркер; при ошибке задание завершится с кодом <code>profile_invalid</code>.</p>
                <textarea class="prx-input mt-2 w-full font-mono text-xs" id="drw-profile" name="profile" rows="14"
                    spellcheck="false" aria-label="Профиль разбора"><?php echo HTML::chars($profile); ?></textarea>
            </details>

            <div>
                <button class="prx-btn-cta" type="submit"><i class="fas fa-upload mr-1" aria-hidden="true"></i>Отправить на разбор</button>
            </div>
        </form>
    </section>

    <section aria-labelledby="drw-list" class="mt-8">
        <h2 id="drw-list" class="text-sm font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Задания</h2>
        <?php if (empty($rows)): ?>
            <?php echo View::factory('partials/empty_state', [
                'icon' => 'fas fa-drafting-compass',
                'title' => 'Заданий пока нет',
                'text' => 'Отправьте первый чертёж — здесь появятся статус, сводка и ссылка на результат.',
            ]); ?>
        <?php else: ?>
        <div class="prx-panel mt-3 overflow-x-auto">
            <table class="prx-table w-full text-sm">
                <thead>
                    <tr>
                        <th scope="col">№</th><th scope="col">Вид</th><th scope="col">Формат</th>
                        <th scope="col">Сущности</th><th scope="col">Когда</th><th scope="col"><span class="sr-only">Действия</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row):
                        $summary = is_string($row['summary'] ?? NULL) ? json_decode($row['summary'], TRUE) : ($row['summary'] ?? NULL);
                        $ts = strtotime((string) $row['created_at']);
                    ?>
                    <tr>
                        <td class="tabular-nums"><a class="prx-link" href="/prx410_drawing_reader/view/<?php echo (int) $row['id']; ?>">#<?php echo (int) $row['id']; ?></a></td>
                        <td><?php echo HTML::chars($kind_labels[$row['kind']] ?? (string) $row['kind']); ?></td>
                        <td><?php echo strtoupper(HTML::chars((string) $row['source'])); ?></td>
                        <td class="tabular-nums"><?php echo is_array($summary) ? (int) ($summary['entities'] ?? 0) : '—'; ?></td>
                        <td class="whitespace-nowrap text-gray-500 dark:text-gray-400"><?php echo $ts !== FALSE ? HTML::chars(date('d.m.Y H:i', $ts)) : '—'; ?></td>
                        <td class="text-right">
                            <?php if ($row['result_file_id'] !== NULL): ?>
                            <a class="prx-link" href="/prx410_drawing_reader/result/<?php echo (int) $row['id']; ?>">JSON</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
