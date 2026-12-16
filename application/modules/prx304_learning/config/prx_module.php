<?php defined('SYSPATH') or die('No direct script access.');
return [
    'id' => 304,
    'kind' => 'module',
    'slug' => 'prx304_learning',
    'title' => 'Обучение и генерация тестов',
    'short' => 'API черновиков вопросов с вариантами ответов из текста, PDF и DOCX',
    'href' => '/prx304_learning',
    'group' => 'HR и развитие персонала',
    'icon' => 'fas fa-graduation-cap',
    'status' => 'beta',
    'audience' => 'auth',
    'acl' => 'prx304.ui',
    'created_at' => '2026-12-16',
    'api' => ['/api/v1/learning-question-sets', '/api/v1/learning-question-sets/{job_id}'],
    'api_scopes' => [
        'prx304.generate' => [
            'title' => 'Генерация тестовых вопросов',
            'description' => 'Создание черновика теста из текста, PDF или DOCX (асинхронно)',
            'rate_limit' => 30,
        ],
    ],
    'worker' => ['channels' => [
        'learning.questions.generate' => ['label' => 'Генерация вопросов для теста', 'url' => '/prx120_jobs/monitor'],
    ]],
    'schedule' => ['question_sets_purge' => [
        'label' => 'Удаление исходников и результатов истёкших наборов вопросов',
        'every' => '10 minutes',
        'command' => 'bin/console prx304:purge',
    ]],
];
