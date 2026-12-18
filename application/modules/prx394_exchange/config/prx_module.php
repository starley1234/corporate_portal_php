<?php defined('SYSPATH') or die('No direct script access.');

return [
    'kind' => 'platform',
    'id' => 394,
    'slug' => 'prx394_exchange',
    'title' => 'Обмен с 1С',
    'short' => 'Подготовка подтверждаемых снимков входящих документов для 1С',
    'status' => 'beta',
    'api' => ['/api/v1/exchange/check', '/api/v1/exchange/next', '/api/v1/exchange/ack'],
    'api_scopes' => ['prx394.exchange' => [
        'title' => 'Обмен с 1С:Документооборот',
        'description' => 'Получение подтверждённых документов с PDF и подтверждение регистрации в организации ключа',
        'rate_limit' => 60,
    ]],
];
