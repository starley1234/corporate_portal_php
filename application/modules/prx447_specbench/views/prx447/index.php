<?php defined('SYSPATH') or die('No direct script access.');

/**
 * /prx447_specbench — прогоны стенда + загрузка PDF.
 *
 * Переменные: $runs (Model_Prx447_Run::recent), $can_run, $max_pdf,
 * $max_pdf_bytes, $flash, $csrf.
 */
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-16 sm:px-6 lg:px-8">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Главная', '/'], ['Стенд разбора спецификаций']],
        'title' => 'Стенд разбора спецификаций',
        'pill' => ['prx447 · диагностика prx400', 'fa-microscope'],
        'lead' => 'Один PDF — несколько этапов: картинка страницы, текст разными движками OCR, шаблон поверх текста и строки LLM. Сравнение бок о бок с синхронной прокруткой показывает, на каком этапе теряются позиции.',
    ]); ?>

    <?php echo View::factory('partials/flash', ['flash' => $flash]); ?>

    <div class="mt-5 gap-5 space-y-5 lg:grid lg:grid-cols-3 lg:items-start lg:space-y-0">
        <section class="prx-card lg:col-span-2">
            <h2 class="prx-h3"><i class="fas fa-file-pdf mr-1.5 text-gray-400"></i>Новый прогон</h2>
<?php if ( ! $can_run): ?>
            <p class="prx-hint mt-3">Загрузка и запуск этапов доступны с правом prx447.run — у вас режим просмотра.</p>
<?php else: ?>
            <form method="post" action="/prx447_specbench" enctype="multipart/form-data" class="mt-4 space-y-3">
                <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                <label class="block">
                    <span class="prx-label">PDF спецификации — тот, что плохо разобрался в prx400, до <?php echo HTML::chars($max_pdf); ?></span>
                    <input type="file" name="pdf" accept="application/pdf,.pdf" required data-max-bytes="<?php echo (int) $max_pdf_bytes; ?>"
                           class="prx-input mt-1 w-full file:mr-3 file:rounded-lg file:border-0 file:bg-blue-600 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-white">
                </label>
                <label class="block">
                    <span class="prx-label">Название прогона (необязательно)</span>
                    <input type="text" name="title" maxlength="255" placeholder="Например: КБ20.01 — скан, потеряны разделы" class="prx-input mt-1 w-full max-w-lg">
                </label>
                <button class="prx-btn-cta" type="submit"><i class="fas fa-upload"></i>Загрузить</button>
            </form>
<?php endif; ?>
        </section>

        <aside class="prx-card">
            <h2 class="prx-h3">Как искать виновника</h2>
            <ol class="mt-3 space-y-2.5 text-sm text-gray-600 dark:text-gray-300">
                <li class="flex gap-2"><span class="prx-count">1</span><span><strong>OCR.</strong> Положите рядом картинку страницы и текст. Пропали строки, перепутаны графы, склеились ячейки — виноват OCR или порядок чтения.</span></li>
                <li class="flex gap-2"><span class="prx-count">2</span><span><strong>Шаблон.</strong> Примените шаблон к тексту: трассировка покажет, какая строка стала шапкой, позицией, продолжением или потерялась.</span></li>
                <li class="flex gap-2"><span class="prx-count">3</span><span><strong>LLM.</strong> Сравните строки модели с картинкой и с результатом шаблона; сырой ответ и промпт сохранены.</span></li>
            </ol>
            <p class="prx-hint mt-3">Шаблоны берутся из библиотеки <a href="/prx400_specflow/templates" class="prx-link">prx400</a>; черновик JSON можно проверить прямо на стенде, не включая его в рабочий разбор.</p>
        </aside>
    </div>

    <section class="prx-card mt-5">
        <h2 class="prx-h3">Прогоны</h2>
<?php if ( ! $runs): ?>
        <div class="prx-empty mt-3">
            <i class="fas fa-microscope prx-empty-icon"></i>
            <p class="prx-empty-title">Прогонов пока нет</p>
            <p class="prx-empty-text">Загрузите PDF — картинки страниц подготовятся сами, дальше запускайте этапы.</p>
        </div>
<?php else: ?>
        <div class="mt-3 overflow-x-auto">
            <table class="prx-table w-full text-sm">
                <thead><tr><th class="text-left">#</th><th class="text-left">Прогон</th><th class="text-left">Файл</th><th class="text-right">Стр.</th><th class="text-right">Этапы</th><th class="text-left">Обновлён</th></tr></thead>
                <tbody>
<?php foreach ($runs as $r): ?>
                    <tr>
                        <td class="font-mono tabular-nums text-gray-500 dark:text-gray-400"><?php echo (int) $r['id']; ?></td>
                        <td><a class="prx-link" href="/prx447_specbench/run/<?php echo (int) $r['id']; ?>"><?php echo HTML::chars($r['title']); ?></a></td>
                        <td class="text-gray-600 dark:text-gray-300"><?php echo HTML::chars($r['original_name']); ?></td>
                        <td class="text-right tabular-nums"><?php echo $r['pages'] !== NULL ? (int) $r['pages'] : '—'; ?></td>
                        <td class="text-right">
                            <span class="tabular-nums"><?php echo (int) $r['stages']; ?></span>
<?php if ((int) $r['active'] > 0): ?>
                            <span class="prx-badge prx-badge-run ml-1">в работе <?php echo (int) $r['active']; ?></span>
<?php endif; ?>
<?php if ((int) $r['failed'] > 0): ?>
                            <span class="prx-badge prx-badge-err ml-1">ошибки <?php echo (int) $r['failed']; ?></span>
<?php endif; ?>
                        </td>
                        <td class="whitespace-nowrap text-gray-500 dark:text-gray-400"><?php echo HTML::chars(substr((string) $r['updated_at'], 0, 16)); ?></td>
                    </tr>
<?php endforeach; ?>
                </tbody>
            </table>
        </div>
<?php endif; ?>
    </section>
</div>
