<?php defined('SYSPATH') or die('No direct script access.');
$units = Service_Prx407_Template::UNITS;
$dossier = $document['dossier'];
$columns = $document['columns'];
$files = array_column($document['documents'], 'name', 'id');
$readonly = $version !== NULL;
$approved = $document['plan']['status'] === 'approved';
$number = static function ($value, ?string $unit): string {
    if ($value === NULL) return '';
    if ($unit === 'ratio') $value *= 100;
    return rtrim(rtrim(number_format((float) $value, 4, ',', ' '), '0'), ',').($unit === 'ratio' ? ' %' : '');
};
$tone = [
    'from_document' => 'bg-emerald-50 text-emerald-900 dark:bg-emerald-950/50 dark:text-emerald-200',
    'manual' => 'bg-blue-50 text-blue-900 dark:bg-blue-950/50 dark:text-blue-200',
    'needs_review' => 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-200',
    'empty' => 'text-gray-400', 'not_applicable' => 'text-gray-400',
];
$names = ['from_document' => 'из документа', 'manual' => 'введено вручную', 'needs_review' => 'требует проверки', 'empty' => 'нет данных', 'not_applicable' => 'неприменимо'];
$summary = [];
$counts = ['check' => 0, 'filled' => 0, 'missing' => 0, 'excluded' => 0, 'all' => 0];
$groups = [];
foreach ($document['rows'] as $row)
{
    if ($row['form'] === 'summary') { $summary[$row['key']] = $row; continue; }
    $tags = [];
    if (in_array($row['kind'], ['input', 'factor'], TRUE))
    {
        foreach ((array) $row['cells'] as $cell)
        {
            $cell = (array) $cell;
            if ($cell['state'] === 'needs_review') $tags[in_array($cell['reason'], ['no_data', 'invalid_answer'], TRUE) ? 'missing' : 'check'] = TRUE;
            elseif ($cell['state'] === 'not_applicable') $tags['excluded'] = TRUE;
            elseif ($cell['value'] !== NULL) $tags['filled'] = TRUE;
        }
        if ($tags === []) $tags['missing'] = TRUE;
        foreach ($tags as $tag => $_) $counts[$tag]++;
        $counts['all']++;
    }
    $groups[$row['key']] = array_keys($tags);
}
$filters = ['check' => 'Проверить', 'filled' => 'Заполнено', 'missing' => 'Нет данных', 'excluded' => 'Неприменимо', 'all' => 'Все'];
$active = $counts['check'] ? 'check' : ($counts['filled'] ? 'filled' : 'all');
$warning = static fn (array $w): string => match ($w['code']) {
    'document_unread' => 'Документ «'.($files[$w['document']] ?? '').'» не прочитан: '.mb_strtolower(mb_substr($text($w['reason']), 0, 1)).mb_substr($text($w['reason']), 1),
    'chunks_unread' => 'Часть текста не разобрана моделью (фрагментов: '.$w['total'].'). Данные из неё могли не попасть в план.',
    'chunks_truncated' => 'Текста слишком много: разобрано '.$w['used'].' фрагментов из '.$w['total'].'.',
    'products_truncated' => 'В документах найдено изделий: '.$w['total'].'. В форме помещается '.$w['used'].', лишние убраны.',
    default => (string) $w['code'],
};
$query = $readonly ? '?version='.$version : '';
$hidden = '<input type="hidden" name="csrf" value="'.HTML::chars($csrf).'">';
$link = $home.'/'.$id;
?>
<section class="prx-card mt-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0 max-w-full overflow-x-auto">
            <span class="prx-badge <?php echo $approved ? 'prx-badge-ok' : 'prx-badge-info'; ?>"><?php echo $approved ? 'Версия '.$document['plan']['version'] : 'Черновик'.($document['plan']['version'] ? ' после версии '.$document['plan']['version'] : ''); ?></span>
            <?php if ($readonly): ?><a class="prx-link ml-3 text-sm" href="<?php echo $link; ?>">Вернуться к текущему плану</a><?php endif; ?>
            <table class="mt-3 text-sm">
                <thead><tr><td></td><?php foreach ($columns as $c): ?><th scope="col" class="prx-hint px-3 pb-1 text-right font-normal"><?php echo HTML::chars($c['title']); ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach (['summary.labour' => 'Трудоёмкость', 'summary.machine' => 'Время испытаний', 'summary.money' => 'Затраты'] as $key => $name): ?>
                <tr>
                    <th scope="row" class="py-1 pr-3 text-left font-normal"><?php echo $name.', '.$units[$summary[$key]['unit']]; ?></th>
                    <?php foreach ($columns as $c): $cell = (array) ((array) $summary[$key]['cells'])[$c['key']]; ?>
                    <td class="px-3 text-right text-lg font-semibold tabular-nums"><?php echo $cell['value'] === NULL ? '—' : $number($cell['value'], NULL); ?><?php echo $cell['value'] !== NULL && $cell['completeness'] === 'partial' ? '<span class="text-amber-600 dark:text-amber-300" title="Не хватает значений: '.(int) $cell['missing'].'">*</span>' : ''; ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="flex flex-wrap gap-2">
            <a class="prx-btn-secondary" href="<?php echo $link.'/xlsx'.$query; ?>"><i class="fas fa-file-excel" aria-hidden="true"></i>Скачать Excel</a>
            <a class="prx-btn-secondary" href="<?php echo $link.'/plan'.$query; ?>" download="project-plan-<?php echo $id; ?>.json"><i class="fas fa-code" aria-hidden="true"></i>JSON</a>
            <?php if ( ! $approved && ! $readonly): ?>
            <form method="post" action="<?php echo $link; ?>/approve"><?php echo $hidden; ?><button class="prx-btn-cta" type="submit"><i class="fas fa-check" aria-hidden="true"></i>Подтвердить план</button></form>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($document['warnings'] !== []): ?>
    <ul class="mt-4 space-y-1 text-sm text-amber-800 dark:text-amber-200">
        <?php foreach ($document['warnings'] as $w): ?><li><i class="fas fa-triangle-exclamation mr-2" aria-hidden="true"></i><?php echo HTML::chars($warning($w)); ?></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>

<details class="prx-card mt-4">
    <summary class="cursor-pointer text-sm"><strong>Досье:</strong> <?php echo HTML::chars(implode(' · ', array_filter([
        $dossier['customer']['value'], $dossier['aircraft_type']['value'],
        implode(', ', array_intersect_key(Service_Prx407_Template::PLATFORMS, array_flip($dossier['platforms']))),
        'изделий: '.(count($columns) - 1),
    ]))); ?></summary>
    <form method="post" action="<?php echo $link; ?>/dossier" class="mt-4 grid gap-4 lg:grid-cols-2" data-prx407-submit>
        <?php echo $hidden; ?>
        <?php foreach (['name' => 'Название проекта', 'customer' => 'Заказчик', 'aircraft_type' => 'Тип воздушного судна'] as $field => $name): $e = $dossier[$field]['evidence'][0] ?? NULL; ?>
        <div>
            <label class="prx-label" for="prx407-<?php echo $field; ?>"><?php echo $name; ?></label>
            <input class="prx-input mt-1 block w-full" id="prx407-<?php echo $field; ?>" name="<?php echo $field; ?>" maxlength="1000" value="<?php echo HTML::chars((string) $dossier[$field]['value']); ?>">
            <?php if ($e): ?><p class="prx-hint mt-1"><?php echo HTML::chars(($files[$e['document']] ?? '').($e['page'] ? ', стр. '.$e['page'] : '')); ?></p><?php endif; ?>
        </div>
        <?php endforeach; ?>
        <div>
            <label class="prx-label" for="prx407-products">Изделия, по одному в строке</label>
            <textarea class="prx-textarea mt-1 w-full" id="prx407-products" name="products" rows="4"><?php echo HTML::chars(implode("\n", array_column(array_slice($columns, 1), 'title'))); ?></textarea>
        </div>
        <?php foreach (['platforms' => ['Вид техники', Service_Prx407_Template::PLATFORMS], 'stages' => ['Этапы', Service_Prx407_Template::STAGES]] as $field => [$name, $options]): ?>
        <fieldset>
            <legend class="prx-label"><?php echo $name; ?></legend>
            <div class="mt-1 flex flex-wrap gap-x-4 gap-y-2 text-sm">
                <?php foreach ($options as $value => $label): ?>
                <label class="inline-flex items-center gap-2"><input type="checkbox" name="<?php echo $field; ?>[]" value="<?php echo $value; ?>" <?php echo in_array($value, $dossier[$field], TRUE) ? 'checked' : ''; ?>><?php echo $label; ?></label>
                <?php endforeach; ?>
            </div>
            <p class="prx-hint mt-1">Ничего не отмечено — строки формы не исключаются.</p>
        </fieldset>
        <?php endforeach; ?>
        <div class="flex flex-wrap gap-4">
            <div><label class="prx-label" for="prx407-day">Часов в рабочем дне</label><input class="prx-input mt-1 block w-32" id="prx407-day" name="hours_per_day" inputmode="decimal" value="<?php echo $number($dossier['conversion']['hours_per_day'], NULL); ?>"></div>
            <div><label class="prx-label" for="prx407-person">Нормо-часов в человеко-часе</label><input class="prx-input mt-1 block w-32" id="prx407-person" name="norm_hours_per_person_hour" inputmode="decimal" value="<?php echo $number($dossier['conversion']['norm_hours_per_person_hour'], NULL); ?>"></div>
        </div>
        <?php if ( ! $readonly): ?><div class="lg:col-span-2"><button class="prx-btn-process" type="submit">Пересобрать план</button> <span class="prx-hint ml-2">Значения, введённые вручную, сохранятся.</span></div><?php endif; ?>
    </form>
</details>

<section class="prx-card mt-4" data-prx407-plan>
    <div class="prx-seg" role="group" aria-label="Какие строки показать">
        <?php foreach ($filters as $key => $name): ?>
        <button type="button" class="prx-seg-item" data-prx407-filter="<?php echo $key; ?>" aria-pressed="<?php echo $key === $active ? 'true' : 'false'; ?>"><?php echo $name; ?> · <?php echo $counts[$key]; ?></button>
        <?php endforeach; ?>
    </div>
    <div class="mt-4 max-h-[75vh] overflow-auto">
        <table class="prx-table" data-prx407-table>
            <thead><tr>
                <th scope="col" class="sticky left-0 top-0 z-20 min-w-48 sm:min-w-72 bg-gray-50 dark:bg-gray-900">Работа</th>
                <th scope="col" class="sticky top-0 z-10 bg-gray-50 dark:bg-gray-900">Ед. изм.</th>
                <?php foreach ($columns as $c): ?><th scope="col" class="sticky top-0 z-10 min-w-32 bg-gray-50 text-right dark:bg-gray-900"><?php echo HTML::chars($c['title']); ?></th><?php endforeach; ?>
                <th scope="col" class="sticky top-0 z-10 min-w-40 bg-gray-50 dark:bg-gray-900">Исполнитель</th>
            </tr></thead>
            <tbody>
            <?php foreach ($document['rows'] as $row): if ($row['form'] === 'summary' || $row['kind'] === 'duplicate') continue;
                $cells = (array) $row['cells'];
                $editable = in_array($row['kind'], ['input', 'factor'], TRUE);
                $tags = $groups[$row['key']]; ?>
                <tr id="row-<?php echo str_replace('.', '-', $row['key']); ?>" data-key="<?php echo HTML::chars($row['key']); ?>" data-parent="<?php echo HTML::chars((string) $row['parent']); ?>" data-tags="<?php echo implode(' ', $tags); ?>"
                    data-title="<?php echo HTML::chars(trim($row['code'].' '.$row['title'])); ?>" data-unit="<?php echo HTML::chars((string) $row['unit']); ?>" data-executor="<?php echo HTML::chars((string) $row['executor']); ?>" data-excluded="<?php echo $row['applicable'] === FALSE ? '1' : ''; ?>">
                    <th scope="row" class="sticky left-0 z-10 bg-white text-left text-sm normal-case tracking-normal dark:bg-gray-800 <?php echo $editable ? 'font-normal' : 'font-semibold'; ?>"><span class="prx-hint mr-2"><?php echo HTML::chars($row['code']); ?></span><?php echo HTML::chars($row['title']); ?></th>
                    <td class="whitespace-nowrap text-xs text-gray-500 dark:text-gray-400"><?php echo $units[$row['unit']] ?? ''; ?></td>
                    <?php foreach ($columns as $c): $cell = isset($cells[$c['key']]) ? (array) $cells[$c['key']] : NULL; ?>
                    <?php if ($cell === NULL): ?><td></td>
                    <?php elseif ( ! $editable): ?>
                    <td class="whitespace-nowrap text-right font-semibold" <?php echo ($cell['completeness'] ?? '') === 'partial' ? 'title="Не хватает значений: '.(int) $cell['missing'].'"' : ''; ?>><?php echo $number($cell['value'], $row['unit']); ?><?php echo $cell['value'] !== NULL && ($cell['completeness'] ?? '') === 'partial' ? '<span class="text-amber-600 dark:text-amber-300" aria-label="неполный итог"> *</span>' : ''; ?></td>
                    <?php else: $e = $cell['evidence'][0] ?? NULL;
                        $detail = ['column' => $c['key'], 'name' => $c['title'], 'state' => $cell['state'], 'label' => $names[$cell['state']], 'value' => str_replace([' ', ' %'], '', $number($cell['value'], $row['unit'])),
                            'reason' => isset($cell['reason']) ? Prx407_Workbook::reason($cell['reason']) : '', 'source' => $cell['source_value'] ?? '', 'rule' => isset($cell['rule']),
                            'evidence' => array_map(static fn (array $e): array => ['file' => $files[$e['document']] ?? '', 'place' => trim(($e['page'] ? 'стр. '.$e['page'].', ' : '').($e['locator'] ?? 'абзац '.$e['paragraph'])), 'quote' => $e['quote'], 'verified' => $e['verified']], $cell['evidence'] ?? [])]; ?>
                    <td class="text-right">
                        <button type="button" class="min-h-8 w-full rounded-md px-2 py-1 text-right hover:ring-1 hover:ring-blue-400 <?php echo $tone[$cell['state']]; ?>" data-prx407-cell="<?php echo HTML::chars(json_encode($detail, JSON_UNESCAPED_UNICODE)); ?>" aria-label="<?php echo HTML::chars($c['title'].': '.($number($cell['value'], $row['unit']) ?: '').' '.$names[$cell['state']]); ?>">
                            <?php echo $cell['value'] !== NULL ? $number($cell['value'], $row['unit']) : ['needs_review' => in_array($cell['reason'] ?? '', ['no_data', 'invalid_answer'], TRUE) ? 'нет данных' : HTML::chars($cell['source_value'] ?? 'проверить'), 'not_applicable' => '×'][$cell['state']] ?? '—'; ?>
                        </button>
                    </td>
                    <?php endif; endforeach; ?>
                    <td class="text-xs"><?php echo HTML::chars((string) $row['executor']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="prx-hint mt-3">
        <?php foreach (['from_document', 'manual', 'needs_review'] as $key): ?><span class="mr-2 inline-block rounded px-2 py-0.5 <?php echo $tone[$key]; ?>"><?php echo $names[$key]; ?></span><?php endforeach; ?>
        × — неприменимо, * — итог неполный. Значения «требует проверки» в итоги не входят.
    </p>
</section>

<details class="prx-card mt-4">
    <summary class="cursor-pointer text-sm font-semibold">Документы и история</summary>
    <div class="mt-4 grid gap-6 lg:grid-cols-2">
        <div>
            <ul class="space-y-1 text-sm"><?php foreach ($document['documents'] as $d): ?><li><i class="fas fa-file-lines mr-2 text-gray-400" aria-hidden="true"></i><?php echo HTML::chars($d['name']); ?><?php echo $d['pages'] ? ', '.$d['pages'].' стр.' : ''; ?></li><?php endforeach; ?></ul>
            <?php if ($history['versions'] !== []): ?><h3 class="prx-label mt-4">Версии</h3>
            <ul class="mt-1 space-y-1 text-sm"><?php foreach ($history['versions'] as $v): ?><li><a class="prx-link" href="<?php echo $link.'?version='.$v['version']; ?>">Версия <?php echo $v['version']; ?></a> · <?php echo date('d.m.Y H:i', strtotime($v['at'])); ?></li><?php endforeach; ?></ul><?php endif; ?>
            <?php if ( ! $readonly): ?><div class="mt-4 flex flex-wrap gap-3">
                <?php if ( ! $approved && array_intersect(array_column($document['warnings'], 'code'), ['document_unread', 'chunks_unread'])): ?><form method="post" action="<?php echo $link; ?>/retry"><?php echo $hidden; ?><button class="prx-btn-secondary" type="submit">Повторить чтение документов</button></form><?php endif; ?>
                <form method="post" action="<?php echo $link; ?>/delete"><?php echo $hidden; ?><button class="prx-btn-danger" type="submit" data-prx-arm="Точно удалить?"><i class="fas fa-trash" aria-hidden="true"></i>Удалить план</button></form>
            </div><?php endif; ?>
        </div>
        <div>
            <h3 class="prx-label">Правки</h3>
            <?php if ($history['edits'] === []): ?><p class="prx-hint mt-1">План ещё не правили.</p><?php endif; ?>
            <?php $fields = ['applicable' => 'применимость', 'executor' => 'исполнитель', 'title' => 'название', 'name' => 'название', 'customer' => 'заказчик', 'aircraft_type' => 'тип ВС', 'platforms' => 'вид техники', 'stages' => 'этапы', 'products' => 'изделия', 'conversion' => 'пересчёт'] + array_column($columns, 'title', 'key');
            $rows = array_column($document['rows'], NULL, 'key');
            // Списки досье хранятся в журнале как JSON.
            $words = Service_Prx407_Template::PLATFORMS + Service_Prx407_Template::STAGES;
            $show = static function (?string $value, string $field) use ($words): string {
                if ($value === NULL || $value === '[]') return 'пусто';
                $list = in_array($field, ['platforms', 'stages', 'products', 'conversion'], TRUE) ? json_decode($value, TRUE) : NULL;
                if ( ! is_array($list)) return $value;
                if ($field === 'conversion') return 'день '.$list['hours_per_day'].' ч, чел.-ч = '.$list['norm_hours_per_person_hour'].' н.час';
                return implode(', ', $field === 'products' ? $list : array_map(static fn (string $v): string => $words[$v] ?? $v, $list));
            }; ?>
            <ul class="mt-1 max-h-72 space-y-1 overflow-auto text-sm"><?php foreach ($history['edits'] as $e): [$target, $field] = explode(':', $e['target'], 2) + [1 => '']; ?>
                <li><?php echo date('d.m H:i', strtotime($e['at'])); ?> · <?php echo $e['by'] < 0 ? 'сотрудник № '.-$e['by'] : 'ключ API № '.$e['by']; ?> · <?php echo HTML::chars(($target === 'dossier' ? 'Досье' : trim(($rows[$target]['code'] ?? '').' '.($rows[$target]['title'] ?? $target))).', '.($fields[$field] ?? $field)); ?>: <?php echo HTML::chars($show($e['before'], $field)); ?> → <strong><?php echo HTML::chars($show($e['after'], $field)); ?></strong></li>
            <?php endforeach; ?></ul>
        </div>
    </div>
</details>

<dialog class="prx-modal-box backdrop:bg-gray-900/50 text-gray-900 dark:text-gray-100" data-prx407-dialog data-readonly="<?php echo $readonly ? '1' : ''; ?>" aria-labelledby="prx407-dialog-title">
    <div class="flex items-start justify-between gap-3">
        <h2 id="prx407-dialog-title" class="prx-h3" data-slot="title"></h2>
        <form method="dialog"><button class="prx-btn-icon" type="submit" aria-label="Закрыть"><i class="fas fa-xmark" aria-hidden="true"></i></button></form>
    </div>
    <p class="mt-1 text-sm" data-slot="state"></p>
    <div class="mt-3 max-h-60 space-y-3 overflow-auto text-sm" data-slot="evidence"></div>
    <?php if ( ! $readonly): ?>
    <form method="post" action="<?php echo $link; ?>/edit" class="mt-4 space-y-3" data-prx407-edit>
        <?php echo $hidden; ?>
        <input type="hidden" name="row"><input type="hidden" name="column"><input type="hidden" name="unit">
        <div data-slot="value">
            <label class="prx-label" for="prx407-value">Значение<span data-slot="unit"></span></label>
            <input class="prx-input mt-1 block w-full" id="prx407-value" name="value" inputmode="decimal" autocomplete="off">
        </div>
        <div class="flex flex-wrap gap-2">
            <button class="prx-btn-cta" type="submit" name="do" value="value" data-slot="save">Сохранить</button>
            <button class="prx-btn-secondary" type="submit" name="do" value="accept" data-slot="accept">Число верное</button>
            <button class="prx-btn-secondary" type="submit" name="do" value="not_applicable" data-slot="exclude">Работа не нужна</button>
            <button class="prx-btn-secondary" type="submit" name="do" value="applicable" data-slot="include">Работа нужна</button>
        </div>
        <div>
            <label class="prx-label" for="prx407-executor">Исполнитель</label>
            <div class="mt-1 flex gap-2"><input class="prx-input block w-full" id="prx407-executor" name="executor" maxlength="300"><button class="prx-btn-secondary" type="submit" name="do" value="row">Записать</button></div>
        </div>
    </form>
    <?php endif; ?>
</dialog>
