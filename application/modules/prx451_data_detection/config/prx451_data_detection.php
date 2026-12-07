<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Настройки prx451 — поиск чувствительных данных через Microsoft Presidio.
 *
 * Presidio Analyzer работает отдельным Docker-контейнером (REST `/analyze`).
 * Кастомные правила для кода и токенов лежат в `rules/recognizers.json` и
 * уходят в контейнер с каждым запросом как `ad_hoc_recognizers`: стандартный
 * образ Presidio пересобирать не нужно, правила версионируются вместе с модулем.
 *
 * Секреты — только в .env: PRX451_PRESIDIO_API_KEY (если контейнер за шлюзом).
 */

$prx451_list = static function (string $name, string $default): array {
    $raw = getenv($name);
    $raw = ($raw === FALSE OR trim($raw) === '') ? $default : $raw;
    return array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
};

return [
    'presidio' => [
        // Origin контейнера без пути: http://presidio:3000, http://10.0.0.5:4000.
        'base_url' => rtrim((string) (getenv('PRX451_PRESIDIO_URL') ?: 'http://127.0.0.1:4000'), '/'),
        'analyze_path' => '/analyze',
        'health_path' => '/health',
        // Таймаут одного HTTP-запроса (одного фрагмента) и всего анализа.
        'timeout' => max(5, (int) (getenv('PRX451_PRESIDIO_TIMEOUT') ?: 60)),
        'total_timeout' => max(10, (int) (getenv('PRX451_PRESIDIO_TOTAL_TIMEOUT') ?: 240)),
        'connect_timeout' => max(1, (int) (getenv('PRX451_PRESIDIO_CONNECT_TIMEOUT') ?: 5)),
        // Параллельные запросы к контейнеру для больших текстов.
        'concurrency' => min(16, max(1, (int) (getenv('PRX451_PRESIDIO_CONCURRENCY') ?: 4))),
        'api_key' => (string) getenv('PRX451_PRESIDIO_API_KEY'),
        'auth_header' => (string) (getenv('PRX451_PRESIDIO_AUTH_HEADER') ?: 'Authorization'),
        'auth_scheme' => (string) (getenv('PRX451_PRESIDIO_AUTH_SCHEME') ?: 'Bearer'),
        'verify_tls' => getenv('PRX451_PRESIDIO_VERIFY_TLS') !== '0',
        // Ответ Presidio на один фрагмент: список сущностей; больше — ошибка.
        'max_response_bytes' => max(65536, (int) (getenv('PRX451_PRESIDIO_MAX_RESPONSE_BYTES') ?: 16777216)),
    ],

    // Языки, для которых в контейнере есть NLP-модель. Первый — по умолчанию.
    'languages' => $prx451_list('PRX451_LANGUAGES', 'en'),

    'limits' => [
        // 10 МиБ текста после декодирования (UTF-8 байты).
        'max_text_bytes' => max(1024, (int) (getenv('PRX451_MAX_TEXT_BYTES') ?: 10485760)),
        // Сырой HTTP-запрос: JSON-экранирование кириллицы раздувает текст до ×6.
        'max_body_bytes' => max(4096, (int) (getenv('PRX451_MAX_BODY_BYTES') ?: 62914560)),
        // spaCy ограничен 1 млн символов на документ, поэтому текст режется.
        'chunk_bytes' => max(4096, (int) (getenv('PRX451_CHUNK_BYTES') ?: 100000)),
        // Перекрытие фрагментов: длинные сущности (PEM-ключ ~3 КиБ) не рвутся.
        'chunk_overlap_bytes' => max(256, (int) (getenv('PRX451_CHUNK_OVERLAP_BYTES') ?: 4096)),
        // Не больше стольких находок в ответе (защита потребителя и браузера).
        'max_findings' => max(10, (int) (getenv('PRX451_MAX_FINDINGS') ?: 10000)),
        // Подсветка на странице проверки — только для небольших текстов.
        'preview_chars' => 200000,
    ],

    // Нижний порог уверенности; у правила может быть свой min_score.
    'min_score' => (float) (getenv('PRX451_MIN_SCORE') ?: 0.4),

    // Встроенные сущности Presidio → тип и категория модуля.
    // Запрашиваются только перечисленные; остальное контейнер не ищет.
    'presidio_entities' => [
        'PERSON'         => ['type' => 'person',        'category' => 'personal_data'],
        'EMAIL_ADDRESS'  => ['type' => 'email',         'category' => 'personal_data'],
        'PHONE_NUMBER'   => ['type' => 'phone',         'category' => 'personal_data'],
        'US_PASSPORT'    => ['type' => 'passport',      'category' => 'personal_data'],
        'US_SSN'         => ['type' => 'ssn',           'category' => 'personal_data'],
        'DATE_TIME'      => ['type' => 'date',          'category' => 'personal_data'],
        'CREDIT_CARD'    => ['type' => 'credit_card',   'category' => 'financial'],
        'IBAN_CODE'      => ['type' => 'iban',          'category' => 'financial'],
        'US_BANK_NUMBER' => ['type' => 'bank_account',  'category' => 'financial'],
        'CRYPTO'         => ['type' => 'crypto_wallet', 'category' => 'financial'],
        'IP_ADDRESS'     => ['type' => 'ip_address',    'category' => 'network'],
        'URL'            => ['type' => 'url',           'category' => 'network'],
        'MAC_ADDRESS'    => ['type' => 'mac_address',   'category' => 'network'],
    ],

    // Находка типа-ключа гасит вложенные в неё находки перечисленных типов
    // (email поглощает «домен» внутри адреса, строка подключения — свой URL).
    // Вложенные находки одной категории разрешаются по score автоматически.
    'suppress' => [
        'email'             => ['url', 'domain'],
        'connection_string' => ['url', 'domain', 'email', 'password_pattern'],
        'port'              => ['url', 'domain'],
        'api_key'           => ['secret_key', 'bearer_token', 'access_token', 'password_pattern'],
        'jwt'               => ['bearer_token'],
        'birth_date'        => ['date'],
        'private_key'       => ['secret_key', 'api_key', 'access_token'],
    ],

    'categories' => ['credentials', 'tokens', 'api_keys', 'personal_data', 'financial', 'network'],

    // Расширение загруженного файла → тип содержимого (иначе — по содержимому).
    'extensions' => [
        'code' => ['php', 'phtml', 'py', 'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'java', 'kt', 'kts', 'go', 'rb',
            'rs', 'c', 'h', 'cc', 'cpp', 'hpp', 'cs', 'swift', 'scala', 'sh', 'bash', 'zsh', 'ps1', 'bat',
            'sql', 'yml', 'yaml', 'ini', 'env', 'conf', 'cfg', 'toml', 'properties', 'tf', 'tfvars', 'gradle',
            'dockerfile', 'pl', 'lua', 'r', 'vue', 'svelte'],
        'json' => ['json', 'jsonl', 'ndjson', 'har', 'ipynb'],
        'xml' => ['xml', 'xsd', 'xsl', 'wsdl', 'plist', 'csproj', 'config', 'svg'],
        'html' => ['html', 'htm', 'xhtml'],
        'markdown' => ['md', 'markdown', 'mdx'],
        'text' => ['txt', 'log', 'csv', 'tsv', 'eml', 'text'],
    ],
];
