<?php defined('SYSPATH') or die('No direct script access.');

/**
 * План проекта: документы → проект плана по формам ЭП/ТП/РКД и испытаний.
 */
return [
    'id' => 407,
    'kind' => 'module',
    'slug' => 'prx407_project_plan',
    'title' => 'План проекта',
    'short' => 'Проект плана работ и испытаний по документам: JSON и Excel',
    'icon' => 'fas fa-list-check',
    'href' => '/prx407_project_plan',
    'group' => 'Управление проектами',
    'sort' => 407,
    'created_at' => '2026-12-23',
    'status' => 'beta',
    'audience' => 'auth',
    'acl' => 'prx407.ui',
    'api' => [
        '/api/v1/project-plans', '/api/v1/project-plans/{plan_id}', '/api/v1/project-plans/{plan_id}/plan',
        '/api/v1/project-plans/{plan_id}/xlsx', '/api/v1/project-plans/schema/plan-v1.json',
    ],
    'api_scopes' => [
        'prx407.plan' => [
            'title' => 'План проекта по документам',
            'description' => 'Создание плана из PDF, DOCX, XLSX и TXT (асинхронно), статус, JSON plan/v1 и XLSX; план видит только создавший его ключ',
            'rate_limit' => 60,
        ],
    ],
    'worker' => ['channels' => [
        'project-plan.ingest' => ['label' => 'План проекта: текст документа', 'url' => '/prx120_jobs/monitor'],
        'project-plan.facts' => ['label' => 'План проекта: факты из текста', 'url' => '/prx120_jobs/monitor'],
        'project-plan.fill' => ['label' => 'План проекта: заполнение строк', 'url' => '/prx120_jobs/monitor'],
    ]],
    'schedule' => ['project_plan_maintain' => [
        'label' => 'Планы проектов: остановленные задачи и удаление истёкших',
        'every' => '5 minutes',
        'command' => 'bin/console prx407:maintain',
    ]],
];
