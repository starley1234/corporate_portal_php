<?php defined('SYSPATH') or die('No direct script access.');

return [
    'id' => 406,
    'kind' => 'module',
    'slug' => 'prx406_spare_parts',
    'title' => 'Разбор писем на запчасти',
    'short' => 'Письмо → позиции запасных частей и структурированный JSON; версии промпта и схемы редактирует администратор',
    'icon' => 'fas fa-screwdriver-wrench',
    'href' => '/prx406_spare_parts',
    'group' => 'Инженерия и производство',
    'sort' => 406,
    'created_at' => '2026-12-16',
    'updated_at' => '2026-12-16',
    'status' => 'beta',
    'audience' => 'auth',
    'acl' => 'prx406.ui',
    'keywords' => 'запчасти запасные части письмо запрос разбор JSON закупки комплектующие',
    'api' => [
        '/api/v1/spare-parts-requests',
        '/api/v1/spare-parts-requests/{job_id}',
    ],
    'api_scopes' => [
        'prx406.parse' => [
            'title' => 'Разбор письма на запчасти',
            'description' => 'Асинхронно разбирает текст письма по активным версии промпта и JSON-схемы; задания видит только создавший их ключ',
            'rate_limit' => 60,
        ],
    ],
    'admin' => [
        'title' => 'Промпт и JSON-схема',
        'href' => '/prx406_spare_parts/settings',
    ],
    'worker' => ['channels' => [
        'spare-parts.parse' => ['label' => 'Разбор письма на запчасти', 'url' => '/prx120_jobs/monitor'],
    ]],
    'schedule' => ['spare_parts_purge' => [
        'label' => 'Удаление истёкших писем и результатов prx406',
        'every' => '10 minutes',
        'command' => 'bin/console prx406:purge',
    ]],
];
