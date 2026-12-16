<?php defined('SYSPATH') or die('No direct script access.');

return [
    'id' => 452,
    'kind' => 'module',
    'slug' => 'prx452_helpdesk_classify',
    'title' => 'Классификация заявок',
    'href' => '/prx452_helpdesk_classify',
    'group' => 'ИИ-сервисы',
    'icon' => 'fas fa-tags',
    'audience' => 'auth',
    'acl' => 'prx452.ui',
    'short' => 'Заявка хелпдеска → одна категория в каждом срезе (LLM выбирает только из списка)',
    'status' => 'beta',
    'created_at' => '2026-12-03',
    'updated_at' => '2026-12-03',
    'api' => ['/api/v1/helpdesk-classifications', '/api/v1/helpdesk-classifications/{id}', '/api/v1/helpdesk-classifications/default-slices'],
    'api_scopes' => [
        'prx452.classify' => [
            'title' => 'Классификация заявок',
            'description' => 'Заявка хелпдеска → категория в каждом срезе (асинхронно, очередь prx120)',
            'rate_limit' => 120,
        ],
    ],
    'worker' => ['channels' => [
        'helpdesk.classify' => ['label' => 'Классификация заявок', 'url' => '/prx120_jobs/monitor'],
    ]],
    'schedule' => ['helpdesk_classify_purge' => [
        'label' => 'Удаление истёкших заявок и результатов prx452',
        'every' => '10 minutes',
        'command' => 'bin/console prx452:purge',
    ]],
];
