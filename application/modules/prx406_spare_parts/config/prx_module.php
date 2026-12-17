<?php defined('SYSPATH') or die('No direct script access.');

return [
    'id' => 406,
    'kind' => 'module',
    'slug' => 'prx406_spare_parts',
    'title' => 'Разбор входящих в организацию писем на составные сущности',
    'short' => 'Входящее письмо → составные сущности и структурированный JSON; версии промпта и схемы редактирует администратор',
    'icon' => 'fas fa-screwdriver-wrench',
    'href' => '/prx406_spare_parts',
    'group' => 'Инженерия и производство',
    'sort' => 406,
    'created_at' => '2026-12-16',
    'updated_at' => '2026-12-17',
    'status' => 'beta',
    'audience' => 'auth',
    'acl' => 'prx406.ui',
    'keywords' => 'входящие письма письмо организация сущности составные сущности разбор извлечение JSON',
    'api' => [
        '/api/v1/spare-parts-requests',
        '/api/v1/spare-parts-requests/{job_id}',
    ],
    'api_scopes' => [
        'prx406.parse' => [
            'title' => 'Разбор входящего письма на составные сущности',
            'description' => 'Асинхронно разбирает текст письма по активным версии промпта и JSON-схемы; задания видит только создавший их ключ',
            'rate_limit' => 60,
        ],
    ],
    'admin' => [
        'title' => 'Промпт и JSON-схема',
        'href' => '/prx406_spare_parts/settings',
    ],
    'worker' => ['channels' => [
        'spare-parts.parse' => ['label' => 'Разбор входящего письма на составные сущности', 'url' => '/prx120_jobs/monitor'],
    ]],
    'schedule' => ['spare_parts_purge' => [
        'label' => 'Удаление истёкших писем и результатов prx406',
        'every' => '10 minutes',
        'command' => 'bin/console prx406:purge',
    ]],
];
