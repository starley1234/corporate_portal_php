<?php defined('SYSPATH') or die('No direct script access.');

/**
 * /prx447_specbench/run/<id> — прогон стенда: запуск этапов, список этапов,
 * сравнение бок о бок (public_html/assets/js/prx447-bench.js) и сверка строк.
 *
 * Переменные: $run, $stages (Service_Prx447_Bench::present), $pages
 * [{page,width,height}], $templates [{id,title}], $template_library (JSON
 * шаблонов для черновика), $engines, $psm, $text_modes, $llm_modes,
 * $can_run, $can_delete, $flash, $csrf.
 */
$run_id = (int) $run['id'];
$status_ru = [
    'queued' => ['prx-badge-wait', 'в очереди'],
    'running' => ['prx-badge-run', 'выполняется'],
    'done' => ['prx-badge-ok', 'готово'],
    'failed' => ['prx-badge-err', 'ошибка'],
];
$kind_ru = ['pages' => 'Страницы', 'ocr' => 'OCR', 'template' => 'Шаблон', 'llm' => 'LLM'];
$ocr_ready = array_values(array_filter($stages, static fn (array $s): bool => $s['kind'] === 'ocr' && $s['status'] === 'done'));
$rows_ready = array_values(array_filter($stages, static fn (array $s): bool => in_array($s['kind'], ['ocr', 'llm'], TRUE) && $s['status'] === 'done'));
$disabled = $can_run ? '' : ' disabled';
$summary_chips = static function (array $s): array {
    $m = $s['summary'];
    $chips = [];
    if (isset($m['pages'])) $chips[] = 'стр. '.(int) $m['pages'];
    if (isset($m['text_layer_pages']) AND $s['kind'] === 'pages') $chips[] = 'с текстовым слоем: '.(int) $m['text_layer_pages'];
    if (isset($m['chars'])) $chips[] = 'символов '.(int) $m['chars'];
    if (isset($m['mean_conf'])) $chips[] = 'уверенность '.HTML::chars((string) $m['mean_conf']).'%';
    if ( ! empty($m['provider'])) $chips[] = HTML::chars(['prx400.local' => 'текстовый слой / tesseract', 'prx400.remote' => 'удалённый OCR', 'pdftotext' => 'текстовый слой + координаты'][(string) $m['provider']] ?? (string) $m['provider']);
    if (isset($m['rows'])) $chips[] = 'строк '.(int) $m['rows'];
    if ( ! empty($m['template_id'])) $chips[] = HTML::chars((string) $m['template_id']);
    if ( ! empty($m['error'])) $chips[] = 'разбор: '.HTML::chars((string) $m['error']);
    if ( ! empty($m['row_errors'])) $chips[] = 'ошибок арифметики '.(int) $m['row_errors'];
    if ( ! empty($m['gaps'])) $chips[] = 'пропусков нумерации '.(int) $m['gaps'];
    if ( ! empty($m['failed_pages'])) $chips[] = 'страниц с ошибкой '.(int) $m['failed_pages'];
    if ( ! empty($m['model'])) $chips[] = HTML::chars((string) $m['model']);
    if ( ! empty($m['warnings'])) $chips[] = 'предупреждений '.(int) $m['warnings'];
    if (isset($m['duration_ms'])) $chips[] = number_format((int) $m['duration_ms'] / 1000, 1, ',', '').' с';

    return $chips;
};
$data = [
    'run_id' => $run_id,
    'pages' => $pages,
    'stages' => $stages,
    'templates' => $template_library,
];
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-16 sm:px-6 lg:px-8">
    <?php
    $actions = [['label' => 'Исходный PDF', 'href' => '/prx447_specbench/file/'.$run_id, 'icon' => 'fa-file-pdf']];
    if ($can_delete)
    {
        $actions[] = ['html' => '<form method="post" action="/prx447_specbench/delete/'.$run_id.'" class="inline">'
            .'<input type="hidden" name="csrf" value="'.HTML::chars($csrf).'">'
            .'<button type="submit" class="prx-btn-danger" data-prx-confirm="Прогон, картинки страниц и результаты всех этапов будут удалены." data-prx-title="Удалить прогон?" data-prx-ok="Удалить">'
            .'<i class="fas fa-trash"></i>Удалить</button></form>'];
    }
    echo View::factory('partials/page_header', [
        'crumbs' => [['Главная', '/'], ['Стенд разбора спецификаций', '/prx447_specbench'], ['Прогон #'.$run_id]],
        'title' => (string) $run['title'],
        'pill' => ['prx447 · '.($run['pages'] !== NULL ? (int) $run['pages'].' стр.' : 'страницы готовятся'), 'fa-microscope'],
        'actions' => $actions,
        'lead' => 'Файл '.(string) $run['original_name'].'. Запускайте этапы с разными настройками и сравнивайте их бок о бок: каждый запуск сохраняется отдельно.',
    ]); ?>

    <?php echo View::factory('partials/flash', ['flash' => $flash]); ?>
<?php if ( ! $can_run): ?>
    <p class="prx-flash prx-flash-info mt-4 block">Режим просмотра: запуск этапов доступен с правом prx447.run.</p>
<?php endif; ?>

    <div class="mt-5 gap-5 space-y-5 xl:grid xl:grid-cols-3 xl:items-start xl:space-y-0">
        <form method="post" action="/prx447_specbench/stage/<?php echo $run_id; ?>" class="prx-card space-y-3">
            <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
            <input type="hidden" name="kind" value="ocr">
            <h2 class="prx-h3"><span class="prx-count mr-1.5">1</span>OCR — текст страницы</h2>
            <fieldset class="space-y-1.5 text-sm text-gray-700 dark:text-gray-300">
<?php foreach ($engines as $code => $title): ?>
                <label class="flex items-start gap-2"><input type="radio" name="engine" value="<?php echo HTML::chars($code); ?>"<?php echo $code === 'pdf_layout' ? ' checked' : ''; ?> class="mt-1 accent-emerald-600" data-prx447-engine><span><strong class="font-mono"><?php echo HTML::chars($code); ?></strong> — <?php echo HTML::chars($title); ?></span></label>
<?php endforeach; ?>
            </fieldset>
            <div class="grid gap-3 sm:grid-cols-2" data-prx447-tesseract>
                <label class="block"><span class="prx-label">Режим страницы tesseract (--psm)</span>
                    <select name="psm" class="prx-input mt-1 w-full">
<?php foreach ($psm as $value => $title): ?>
                        <option value="<?php echo (int) $value; ?>"<?php echo $value === 6 ? ' selected' : ''; ?>><?php echo HTML::chars($title); ?></option>
<?php endforeach; ?>
                    </select>
                </label>
                <label class="block"><span class="prx-label">Сборка текста из слов</span>
                    <select name="text_mode" class="prx-input mt-1 w-full">
<?php foreach ($text_modes as $value => $title): ?>
                        <option value="<?php echo HTML::chars($value); ?>"><?php echo HTML::chars($value.' — '.$title); ?></option>
<?php endforeach; ?>
                    </select>
                </label>
            </div>
            <p class="prx-hint">prx400 сейчас склеивает ячейки одним пробелом — шаблону нечем делить графы. pdf_layout и tesseract layout ставят слова по координатам и сохраняют колонки.</p>
            <button class="prx-btn-process" type="submit"<?php echo $disabled; ?>><i class="fas fa-play"></i>Распознать</button>
        </form>

        <form method="post" action="/prx447_specbench/stage/<?php echo $run_id; ?>" class="prx-card space-y-3">
            <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
            <input type="hidden" name="kind" value="template">
            <h2 class="prx-h3"><span class="prx-count mr-1.5">2</span>Шаблон — поверх OCR или ответа LLM</h2>
            <?php echo View::factory('prx447/_source', ['ready' => $rows_ready, 'required' => TRUE,
                'label' => 'Этап-источник', 'empty' => 'Сначала запустите OCR или LLM']); ?>
            <p class="prx-hint">На тексте OCR шаблон ищет шапку и режет строки на графы. На ответе LLM графы уже найдены моделью — работают правила шаблона: пропуск штампа, разделы, итоги, математика.</p>
            <label class="block"><span class="prx-label">Шаблон prx400</span>
                <select name="template_id" class="prx-input mt-1 w-full" data-prx447-template-pick>
                    <option value="">Авто — по якорям, как prx400</option>
<?php foreach ($templates as $t): ?>
                    <option value="<?php echo HTML::chars($t['id']); ?>"><?php echo HTML::chars($t['title'].' ('.$t['id'].')'); ?></option>
<?php endforeach; ?>
                </select>
            </label>
            <details class="rounded-lg border border-gray-200 p-2 dark:border-gray-700">
                <summary class="cursor-pointer text-sm font-semibold text-gray-700 dark:text-gray-200">Черновик шаблона JSON — вместо библиотечного</summary>
                <textarea name="template_json" rows="10" spellcheck="false" class="prx-textarea mt-2 w-full font-mono text-xs" placeholder="{ &quot;template_id&quot;: &quot;my_spec&quot;, … }" data-prx447-template-json></textarea>
                <button type="button" class="prx-btn-secondary prx-btn-sm mt-2" data-prx447-template-copy><i class="fas fa-copy"></i>Взять выбранный шаблон за основу</button>
                <p class="prx-hint mt-1">Черновик проверяется так же, как при загрузке в prx400, и применяется только на стенде. Пустое поле — используется выбор выше.</p>
            </details>
            <button class="prx-btn-process" type="submit"<?php echo $disabled.($rows_ready ? '' : ' disabled'); ?>><i class="fas fa-play"></i>Применить шаблон</button>
        </form>

        <form method="post" action="/prx447_specbench/stage/<?php echo $run_id; ?>" class="prx-card space-y-3">
            <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
            <input type="hidden" name="kind" value="llm">
            <h2 class="prx-h3"><span class="prx-count mr-1.5">3</span>LLM — строки моделью</h2>
            <fieldset class="space-y-1.5 text-sm text-gray-700 dark:text-gray-300">
<?php foreach ($llm_modes as $code => $title): ?>
                <label class="flex items-start gap-2"><input type="radio" name="mode" value="<?php echo HTML::chars($code); ?>"<?php echo $code === 'hybrid' ? ' checked' : ''; ?> class="mt-1 accent-emerald-600"><span><strong class="font-mono"><?php echo HTML::chars($code); ?></strong> — <?php echo HTML::chars($title); ?></span></label>
<?php endforeach; ?>
            </fieldset>
            <?php echo View::factory('prx447/_source', ['ready' => $ocr_ready, 'required' => FALSE,
                'label' => 'Текст OCR — этап-источник (для text и hybrid)', 'empty' => 'Сначала запустите OCR']); ?>
            <label class="block"><span class="prx-label">Колонки и проверки из шаблона (необязательно)</span>
                <select name="template_id" class="prx-input mt-1 w-full">
                    <option value="">Без шаблона — общая подсказка колонок</option>
<?php foreach ($templates as $t): ?>
                    <option value="<?php echo HTML::chars($t['id']); ?>"><?php echo HTML::chars($t['title']); ?></option>
<?php endforeach; ?>
                </select>
            </label>
            <label class="block"><span class="prx-label">Дополнительные указания модели</span>
                <textarea name="prompt_extra" rows="2" maxlength="2000" class="prx-textarea mt-1 w-full text-sm" placeholder="Например: количество материалов в кг стоит в графе «Примечание»"></textarea>
            </label>
            <button class="prx-btn-process" type="submit"<?php echo $disabled; ?>><i class="fas fa-play"></i>Спросить модель</button>
        </form>
    </div>

    <section class="prx-card mt-5" id="stages">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="prx-h3">Этапы</h2>
            <span class="prx-hint" data-prx447-poll hidden><i class="fas fa-circle-notch fa-spin mr-1"></i>Этапы выполняются — страница обновится сама</span>
        </div>
<?php if ( ! $stages): ?>
        <p class="prx-hint mt-3">Этапов нет.</p>
<?php else: ?>
        <div class="mt-3 overflow-x-auto">
            <table class="prx-table w-full text-sm">
                <thead><tr><th class="text-left">#</th><th class="text-left">Этап</th><th class="text-left">Статус</th><th class="text-left">Итог</th></tr></thead>
                <tbody>
<?php foreach ($stages as $s): ?>
<?php [$badge, $label] = $status_ru[$s['status']] ?? ['prx-badge-info', $s['status']]; ?>
                    <tr id="stage-<?php echo (int) $s['id']; ?>" data-prx447-stage="<?php echo (int) $s['id']; ?>" data-status="<?php echo HTML::chars($s['status']); ?>">
                        <td class="font-mono tabular-nums text-gray-500 dark:text-gray-400"><?php echo (int) $s['id']; ?></td>
                        <td><span class="prx-chip mr-1"><?php echo HTML::chars($kind_ru[$s['kind']] ?? $s['kind']); ?></span><?php echo HTML::chars($s['label']); ?>
<?php if ( ! empty($s['params']['prompt_extra'])): ?>
                            <div class="prx-hint mt-0.5">Указания: <?php echo HTML::chars(mb_substr((string) $s['params']['prompt_extra'], 0, 160)); ?></div>
<?php endif; ?>
                        </td>
                        <td class="whitespace-nowrap"><span class="prx-badge <?php echo $badge; ?>"><?php echo HTML::chars($label); ?></span></td>
                        <td>
<?php if ($s['status'] === 'failed'): ?>
                            <span class="text-rose-700 dark:text-rose-300"><?php echo HTML::chars($s['error_text']); ?></span>
<?php else: ?>
<?php foreach ($summary_chips($s) as $chip): ?>
                            <span class="prx-count mr-1"><?php echo $chip; ?></span>
<?php endforeach; ?>
<?php endif; ?>
                        </td>
                    </tr>
<?php endforeach; ?>
                </tbody>
            </table>
        </div>
<?php endif; ?>
    </section>

    <section class="prx-card mt-5" id="compare">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="prx-h3">Сравнение бок о бок</h2>
                <p class="prx-hint mt-0.5">Прокрутка синхронна по страницам. Наведите на строку текста — на картинке подсветится её место; на позицию шаблона — строки OCR, из которых она собрана.</p>
            </div>
            <div class="flex flex-wrap items-center gap-3 text-sm text-gray-700 dark:text-gray-300">
                <span class="prx-seg" role="group" aria-label="Число панелей">
                    <button type="button" class="prx-seg-item" data-prx447-count="2">2</button>
                    <button type="button" class="prx-seg-item" data-prx447-count="3">3</button>
                    <button type="button" class="prx-seg-item" data-prx447-count="4">4</button>
                </span>
                <label class="flex items-center gap-1.5"><input type="checkbox" data-prx447-sync checked class="accent-emerald-600">синхронная прокрутка</label>
                <label class="flex items-center gap-1.5"><input type="checkbox" data-prx447-wrap class="accent-emerald-600">переносить длинные строки</label>
            </div>
        </div>
        <div class="mt-3 grid gap-3 md:grid-cols-2" data-prx447-panes></div>
        <noscript><p class="prx-hint mt-3">Сравнение работает с включённым JavaScript.</p></noscript>
    </section>

    <section class="prx-card mt-5" id="diff">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="prx-h3">Сверка строк</h2>
                <p class="prx-hint mt-0.5">Две таблицы позиций (шаблон или LLM) по номеру позиции: что совпало, что разошлось, чего нет в одном из результатов.</p>
            </div>
            <div class="flex flex-wrap items-end gap-2">
                <label class="block"><span class="prx-label">A</span><select class="prx-input mt-1" data-prx447-diff="a"></select></label>
                <label class="block"><span class="prx-label">B</span><select class="prx-input mt-1" data-prx447-diff="b"></select></label>
            </div>
        </div>
        <div class="mt-3 overflow-x-auto" data-prx447-diff-out><p class="prx-hint">Нужны два готовых этапа «Шаблон» или «LLM».</p></div>
    </section>
</div>
<script type="application/json" id="prx447-data"><?php echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?></script>
