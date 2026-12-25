<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Модуль «Чтение сложных чертежей» (prx410): сборочные и электрические схемы
 * (DXF и PDF-листы) → drawing-result.v1 для информационных систем и LLM.
 *
 * PHP владеет интерфейсом, очередью, файлами и правами. Расчёт делает воркер
 * (канал `drawing.read`, пакет workers/prx_workers/drawing). Схема манифеста:
 * python3 .tools/manifest_check.py.
 */
return [
    'id' => 410,
    'kind' => 'module',
    'slug' => 'prx410_drawing_reader',
    'title' => 'Чтение чертежей',
    'short' => 'Сборочные и электрические чертежи (DXF, PDF) → структурированный результат для ИС и LLM',
    'icon' => 'fas fa-drafting-compass',
    'href' => '/prx410_drawing_reader',
    'group' => 'ИИ-сервисы',
    'sort' => 410,
    'created_at' => '2026-12-25',
    'updated_at' => '2026-12-25',
    'status' => 'beta',
    'audience' => 'auth',
    'acl' => 'prx410.ui',
    'keywords' => 'чертёж чертежи dxf pdf сборка спецификация выноски электрическая схема цепи позиции vlm',
    'worker' => ['channels' => [
        'drawing.read' => ['label' => 'Чтение чертежей', 'url' => '/prx120_jobs/monitor'],
    ]],
    'schedule' => ['drawing_read_purge' => [
        'label' => 'Удаление истёкших чертежей и результатов prx410',
        'every' => '10 minutes',
        'command' => 'bin/console prx410:purge',
    ]],
];
