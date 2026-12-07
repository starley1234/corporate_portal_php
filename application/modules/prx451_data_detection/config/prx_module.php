<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Манифест prx451_data_detection — поиск чувствительных данных (Microsoft Presidio).
 *
 * Модуль работает главным образом как API: потребитель получает ключ prx150 со
 * scope prx451.analyze и адрес /api/v1/data-detection/analyze. Страница
 * /prx451_data_detection — проверка текста и файлов для сотрудников.
 */
return [
    'id' => 451,
    'slug' => 'prx451_data_detection',
    'kind' => 'module',
    'title' => 'Поиск чувствительных данных',
    'short' => 'Пароли, токены, API-ключи и персональные данные в тексте и коде через Presidio; API для интеграций',
    'icon' => 'fas fa-user-secret',
    'href' => '/prx451_data_detection',
    'group' => 'ИИ-сервисы',
    'sort' => 451,
    'status' => 'beta',
    'audience' => 'auth',
    'acl' => 'prx451.view',
    'created_at' => '2026-12-03',
    'keywords' => 'presidio pii dlp секреты пароли токены api-ключи jwt персональные данные паспорт карты iban утечки',
    'api' => ['/api/v1/data-detection/analyze'],
    'api_scopes' => [
        'prx451.analyze' => [
            'title' => 'Поиск чувствительных данных',
            'description' => 'Текст, код, JSON, XML, HTML, Markdown → найденные пароли, токены, ключи и ПДн с координатами',
            'rate_limit' => 60,
        ],
    ],
];
