<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Реестр проверок: что именно проверять у конкретного модуля.
 *
 * Здесь живут только «глубокие» проверки — таблицы, классы, вызовы сервисов,
 * каналы воркера и переменные окружения. Общие проверки (манифест, маршрут,
 * права) добавляет Service_Prx413_Probe для каждого подключённого модуля сам.
 *
 * Правило реестра: проверка не меняет данные и не требует секретов в ответе.
 * Типы: table | class | call | worker | env (см. Service_Prx413_Probe::TYPES).
 *
 * `default` => TRUE — модуль отмечен галочкой у нового стенда. Набор галочек
 * администратор меняет на странице модуля; реестр задаёт только начальное
 * состояние и то, какие проверки для модуля существуют.
 */
return ['modules' => [

    'prx103_platform' => [
        'title' => 'Платформа: аудит, расписания, журналы',
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблицы аудита и расписаний', 'type' => 'table',
                'tables' => ['prx_103_audit_log', 'prx_103_schedule_runs']],
            ['key' => 'classes', 'title' => 'Сервисы диагностики и расписаний', 'type' => 'class',
                'classes' => ['Service_Prx103_Doctor', 'Service_Prx103_Schedule']],
        ],
    ],

    'prx120_jobs' => [
        'title' => 'Очередь задач и воркеры',
        'default' => TRUE,
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблицы очереди', 'type' => 'table',
                'tables' => ['prx_120_jobs', 'prx_120_job_events']],
            ['key' => 'stats', 'title' => 'Очередь отвечает (JobQueue::stats)', 'type' => 'call',
                'class' => 'Service_Prx120_JobQueue', 'method' => 'stats', 'singleton' => TRUE],
        ],
    ],

    'prx208_events' => [
        'title' => 'Шина доменных событий',
        'default' => TRUE,
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблица журнала событий', 'type' => 'table',
                'tables' => ['prx_208_events']],
            ['key' => 'classes', 'title' => 'Фасад Event и шина', 'type' => 'class',
                'classes' => ['Event', 'Service_Prx208_EventBus']],
        ],
    ],

    'prx212_file_storage' => [
        'title' => 'Файловое хранилище',
        'default' => TRUE,
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблица файлов', 'type' => 'table',
                'tables' => ['prx_212_files']],
            ['key' => 'classes', 'title' => 'Фасад Storage', 'type' => 'class',
                'classes' => ['Storage']],
        ],
    ],

    'prx150_api_hub' => [
        'title' => 'Ключи внешнего API',
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблицы клиентов и журнала вызовов', 'type' => 'table',
                'tables' => ['prx_150_api_clients']],
            ['key' => 'classes', 'title' => 'Сервисы ключей и scopes', 'type' => 'class',
                'classes' => ['Service_Prx150_Keys', 'Service_Prx150_Services']],
        ],
    ],

    'prx218_module_manager' => [
        'title' => 'Менеджер модулей',
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблица реестра модулей', 'type' => 'table',
                'tables' => ['prx_218_modules']],
            ['key' => 'classes', 'title' => 'Сканер модулей', 'type' => 'class',
                'classes' => ['Service_Prx218_Scanner']],
        ],
    ],

    'prx300_employee' => [
        'title' => 'Справочник сотрудников',
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблицы справочника', 'type' => 'table',
                'tables' => ['prx_300_employees', 'prx_300_organizations']],
            ['key' => 'classes', 'title' => 'Сервис справочника', 'type' => 'class',
                'classes' => ['Service_Prx300_Directory']],
        ],
    ],

    'prx395_document_extract' => [
        'title' => 'Распознавание PDF (извлечение текста)',
        'default' => TRUE,
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблицы заданий и результатов', 'type' => 'table',
                'tables' => ['prx_395_extractions', 'prx_395_results']],
            ['key' => 'classes', 'title' => 'Сервисы извлечения и лимитов', 'type' => 'class',
                'classes' => ['Service_Prx395_Extraction', 'Service_Prx395_Limits']],
            ['key' => 'worker', 'title' => 'Канал document.extract и обработчик', 'type' => 'worker',
                'channel' => 'document.extract', 'package' => 'prx395_document_extract'],
            ['key' => 'env', 'title' => 'Токен воркера на стороне PHP', 'type' => 'env',
                'vars' => ['WORKER_API_TOKEN'], 'level' => 'warn'],
        ],
    ],

    'prx450_document_ocr' => [
        'title' => 'Распознавание документов (OCR-шлюз)',
        'default' => TRUE,
        'checks' => [
            ['key' => 'classes', 'title' => 'Сервис OCR', 'type' => 'class',
                'classes' => ['Service_Prx450_Ocr']],
            ['key' => 'summary', 'title' => 'Настройки шлюза читаются (Ocr::summary)', 'type' => 'call',
                'class' => 'Service_Prx450_Ocr', 'method' => 'summary', 'must' => ['has_key' => TRUE],
                'level' => 'warn'],
        ],
    ],

    'prx451_data_detection' => [
        'title' => 'Поиск чувствительных данных (Presidio)',
        'checks' => [
            ['key' => 'classes', 'title' => 'Сервисы поиска и клиента Presidio', 'type' => 'class',
                'classes' => ['Service_Prx451_Detector', 'Service_Prx451_Presidio']],
        ],
    ],

    'prx452_helpdesk_classify' => [
        'title' => 'Классификация заявок (LLM-канал)',
        'default' => TRUE,
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблица заданий классификации', 'type' => 'table',
                'tables' => ['prx_452_classifications']],
            ['key' => 'classes', 'title' => 'Сервисы классификации и лимитов', 'type' => 'class',
                'classes' => ['Service_Prx452_Classification', 'Service_Prx452_Limits']],
            ['key' => 'worker', 'title' => 'Канал helpdesk.classify и обработчик', 'type' => 'worker',
                'channel' => 'helpdesk.classify', 'package' => 'prx452_helpdesk_classify'],
            ['key' => 'limits', 'title' => 'Лимиты читаются (Limits::all)', 'type' => 'call',
                'class' => 'Service_Prx452_Limits', 'method' => 'all'],
        ],
    ],

    'prx560_knowledge' => [
        'title' => 'База знаний платформы',
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблица документов', 'type' => 'table',
                'tables' => ['prx_560_docs']],
            ['key' => 'classes', 'title' => 'Сервис базы знаний', 'type' => 'class',
                'classes' => ['Service_Prx560_Knowledge']],
        ],
    ],

    'prx597_notifications' => [
        'title' => 'Уведомления',
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблицы уведомлений и настроек', 'type' => 'table',
                'tables' => ['prx_597_notifications', 'prx_597_prefs']],
            ['key' => 'classes', 'title' => 'Движок доставки', 'type' => 'class',
                'classes' => ['Service_Prx597_Engine']],
        ],
    ],

    'prx412_example' => [
        'title' => 'Пример модуля (эталон)',
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблица журнала примеров', 'type' => 'table',
                'tables' => ['prx_412_examples']],
        ],
    ],

    'prx413_selfcheck' => [
        'title' => 'Самопроверка (этот модуль)',
        'default' => TRUE,
        'checks' => [
            ['key' => 'tables', 'title' => 'Таблицы прогонов и выбора модулей', 'type' => 'table',
                'tables' => ['prx_413_runs', 'prx_413_run_items', 'prx_413_selections']],
            ['key' => 'classes', 'title' => 'Движок проверок', 'type' => 'class',
                'classes' => ['Service_Prx413_Runner', 'Service_Prx413_Probe']],
        ],
    ],
]];
