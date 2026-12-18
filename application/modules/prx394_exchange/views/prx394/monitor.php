<?php defined('SYSPATH') or die('No direct script access.'); ?>
<div class="prx-ds w-full px-3.5 pt-4 pb-16 sm:px-6 lg:px-8">
<?php
    echo View::factory('partials/page_header', [
        'crumbs'=>[['Кабинет','/prx103_platform/dashboard'],['Документооборот'],['Обмен с 1С']],
        'title'=>'Обмен с 1С', 'pill'=>['Организация №'.$org,'fa-building'],
        'lead'=>'Перед повтором проверьте регистрацию в 1С. Повтор сохраняет версию и идентификатор документа.',
        'actions'=>[['label'=>'Обновить','href'=>'/prx394_exchange?state='.$state.'&page='.$page,'icon'=>'fa-sync','role'=>'secondary']],
    ]);
    echo View::factory('partials/docflow_flash', ['flash'=>$flash]);
    $reasons = ['lease_exhausted'=>'Нет подтверждения после 6 попыток', 'snapshot_unavailable'=>'Проверьте карточку и PDF',
        'network'=>'Нет соединения', 'bad_ack'=>'Некорректный ответ', 'leased'=>'Ожидание подтверждения',
        'delivered'=>'Подтверждено','ok'=>'Подтверждено','manual_retry'=>'Повтор оператора'];
?>
<nav class="mt-5 flex flex-wrap gap-2" aria-label="Фильтр очереди">
<?php foreach ([''=>'Все'] + $labels as $code=>$title): ?>
    <a class="<?php echo $state===$code ? 'prx-btn-process' : 'prx-btn-secondary'; ?>" href="?state=<?php echo $code; ?>">
        <?php echo $title; ?> · <?php echo $code === '' ? array_sum($counts) : (int) ($counts[$code] ?? 0); ?>
    </a>
<?php endforeach; ?>
</nav>
<div class="mt-5 overflow-x-auto rounded-lg border">
<table class="w-full text-left text-sm">
<thead><tr class="border-b"><th class="p-3">Документ</th><th>Состояние</th><th>Попыток</th><th>Результат</th><th>Обновлено</th><th>Действие</th></tr></thead>
<tbody>
<?php foreach (array_slice($rows,0,50) as $row): $id = (int) substr(strrchr($row['id'], '-'),1); ?>
<tr class="border-b">
    <td class="p-3"><a class="underline" href="/prx391_documents/<?php echo $id; ?>">№ <?php echo $id; ?></a> · v<?php echo (int) $row['rev']; ?></td>
    <td><?php echo HTML::chars($labels[$row['state']]); ?></td>
    <td><?php echo (int) $row['attempts']; ?></td>
    <td><?php echo HTML::chars($row['registration'] ?: ($row['guid'] ?: ($reasons[$row['result']] ?? $row['result'] ?? '—'))); ?></td>
    <td><?php echo HTML::chars(substr($row['updated_at'],0,19)); ?></td>
    <td><?php if ($row['state'] === 'failed'): ?>
        <form method="post" action="/prx394_exchange/retry">
            <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
            <input type="hidden" name="id" value="<?php echo HTML::chars($row['id']); ?>">
            <input type="hidden" name="revision" value="<?php echo (int) $row['rev']; ?>">
            <button class="prx-btn-secondary" type="submit">Повторить</button>
        </form>
    <?php endif; ?></td>
</tr>
<?php endforeach; ?>
<?php if ( ! $rows): ?><tr><td colspan="6" class="p-4">Нет документов в этой выборке.</td></tr><?php endif; ?>
</tbody></table></div>
<div class="mt-3 flex gap-3">
<?php if ($page>1): ?><a href="?state=<?php echo $state; ?>&amp;page=<?php echo $page-1; ?>">← Назад</a><?php endif; ?>
<?php if (count($rows)>50): ?><a href="?state=<?php echo $state; ?>&amp;page=<?php echo $page+1; ?>">Далее →</a><?php endif; ?>
</div>
<details class="mt-5 rounded-lg border p-4">
    <summary class="cursor-pointer font-medium">IMAP · письма с отметкой проверки (последние 50)</summary>
    <?php if ( ! $problems): ?><p class="mt-3">Нет отмеченных писем.</p><?php endif; ?>
    <?php foreach ($problems as $mail): ?>
    <div class="mt-3 flex flex-wrap gap-4 border-t pt-3 text-sm">
        <span><?php echo HTML::chars(substr($mail['created_at'],0,19)); ?> · UID <?php echo (int) $mail['uid']; ?></span>
        <span>Документов: <?php echo (int) $mail['files']; ?></span>
        <?php if ($mail['archived']): ?>
            <a class="underline" href="/prx394_exchange/original?box=<?php echo rawurlencode($mail['box']); ?>&amp;uid=<?php echo (int) $mail['uid']; ?>">Скачать EML</a>
        <?php else: ?>Проверьте оригинал на почтовом сервере<?php endif; ?>
    </div>
    <?php endforeach; ?>
</details>
</div>
