<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Результат одного прогона самопроверки.
 *
 * Переменные контроллера: $run (строка прогона) и $groups (проверки,
 * сгруппированные по модулям). Всё уже посчитано сервисом — view только
 * раскладывает по компонентам.
 */
$run_states = [
    'passed'  => ['Успешно', 'prx-badge-ok', 'fa-circle-check'],
    'warning' => ['С предупреждениями', 'prx-badge-run', 'fa-triangle-exclamation'],
    'failed'  => ['Есть ошибки', 'prx-badge-err', 'fa-circle-xmark'],
    'error'   => ['Прогон прерван', 'prx-badge-err', 'fa-plug-circle-xmark'],
    'running' => ['Идёт', 'prx-badge-wait', 'fa-circle-notch'],
];
$check_states = [
    'ok'   => ['ОК', 'prx-badge-ok'],
    'warn' => ['Внимание', 'prx-badge-run'],
    'fail' => ['Ошибка', 'prx-badge-err'],
    'skip' => ['Пропущено', 'prx-badge-wait'],
];
$state = $run_states[$run['status']] ?? $run_states['error'];
$created = date('d.m.Y H:i', strtotime((string) $run['created_at']));
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-16 sm:px-6 lg:px-8">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Платформа', '/'], ['Самопроверка модулей', '/prx413_selfcheck'], ['Прогон #'.(int) $run['id']]],
        'title'  => 'Прогон #'.(int) $run['id'],
        'pill'   => [$state[0].' · '.$created, $state[2]],
        'lead'   => 'Проверено модулей: '.(int) $run['modules_total'].', проверок: '.(int) $run['checks_total'].', длительность '.(int) $run['duration_ms'].' мс. Ниже — каждая проверка с ответом; ошибки показывают причину, а не только факт.',
        'actions' => [
            ['label' => 'К настройке', 'href' => '/prx413_selfcheck', 'icon' => 'fa-sliders', 'role' => 'secondary'],
        ],
    ]); ?>

    <section class="mt-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Итоги прогона">
        <div class="prx-card">
            <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Успешно</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-emerald-600 dark:text-emerald-400"><?php echo (int) $run['checks_ok']; ?></p>
        </div>
        <div class="prx-card">
            <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Предупреждения</p>
            <p class="mt-1 text-2xl font-bold tabular-nums <?php echo (int) $run['checks_warn'] > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-500 dark:text-gray-400'; ?>"><?php echo (int) $run['checks_warn']; ?></p>
        </div>
        <div class="prx-card">
            <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Ошибки</p>
            <p class="mt-1 text-2xl font-bold tabular-nums <?php echo (int) $run['checks_fail'] > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-500 dark:text-gray-400'; ?>"><?php echo (int) $run['checks_fail']; ?></p>
        </div>
        <div class="prx-card">
            <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Длительность</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900 dark:text-white"><?php echo (int) $run['duration_ms']; ?> <span class="text-sm font-normal text-gray-500 dark:text-gray-400">мс</span></p>
        </div>
    </section>

    <?php if (empty($groups)): ?>
        <?php echo View::factory('partials/empty_state', [
            'icon'  => 'fas fa-plug-circle-xmark',
            'title' => 'Результатов нет',
            'text'  => 'Прогон прервался до проверок — смотрите журнал сайта (prx103) и повторите запуск.',
            'actions' => [['label' => 'К настройке', 'href' => '/prx413_selfcheck', 'role' => 'secondary']],
        ]); ?>
    <?php else: ?>
    <div class="mt-6 space-y-4">
        <?php foreach ($groups as $group): ?>
        <?php
        $group_state = $group['fail'] > 0 ? $check_states['fail'] : ($group['warn'] > 0 ? $check_states['warn'] : $check_states['ok']);
        ?>
        <section class="prx-card" aria-labelledby="sc-module-<?php echo HTML::chars(md5($group['name'])); ?>">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 id="sc-module-<?php echo HTML::chars(md5($group['name'])); ?>" class="prx-h3"><?php echo HTML::chars($group['title']); ?></h2>
                    <p class="text-xs text-gray-500 dark:text-gray-400"><span class="font-mono"><?php echo HTML::chars($group['name']); ?></span> · проверок: <?php echo count($group['checks']); ?></p>
                </div>
                <span class="prx-badge <?php echo $group_state[1]; ?>"><span class="prx-dot"></span><?php echo HTML::chars($group_state[0]); ?></span>
            </div>
            <ul class="mt-3 divide-y divide-gray-200 dark:divide-gray-700">
                <?php foreach ($group['checks'] as $check): ?>
                <?php $check_state = $check_states[$check['status']] ?? $check_states['fail']; ?>
                <li class="flex flex-wrap items-start justify-between gap-3 py-2.5">
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-semibold text-gray-900 dark:text-white"><?php echo HTML::chars($check['title']); ?></p>
                        <p class="text-sm text-gray-600 dark:text-gray-300"><?php echo HTML::chars($check['message']); ?></p>
                        <p class="prx-hint"><code><?php echo HTML::chars($check['key']); ?></code> · <?php echo (int) $check['duration_ms']; ?> мс</p>
                    </div>
                    <span class="prx-badge <?php echo $check_state[1]; ?>"><?php echo HTML::chars($check_state[0]); ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
