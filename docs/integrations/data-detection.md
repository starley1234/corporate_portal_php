# Поиск чувствительных данных: API и подключение Presidio

`prx451_data_detection` находит в тексте и коде пароли, секреты, токены,
API-ключи, персональные, финансовые и сетевые данные. Модуль работает главным
образом через API: потребитель получает ключ `prx150` со scope
`prx451.analyze` и шлёт текст или файл. На странице `/prx451_data_detection`
любой сотрудник проверяет текст или файл; адрес контейнера и настройки `.env`
там видит только администратор.

**Только поиск, без маскирования.** Модуль ничего не изменяет и не хранит.
Каждая находка возвращается с исходным значением (`original_value`) и
координатами. Текст и найденные значения не попадают ни в лог, ни в события
(`prx451.content.analyzed` содержит только размеры и счётчики), ни в журнал
`prx150`.

## 1. Контракт API

```bash
curl --fail-with-body -X POST https://portal.example/api/v1/data-detection/analyze \
  -H "Authorization: Bearer $PRX_API_KEY" -H "Content-Type: application/json" \
  -d '{"text":"password = '\''admin123'\''\nkey: sk_live_abc123xyz456\nmail: user@example.com","input_type":"code"}'

# файл до 10 МиБ (UTF-8, ASCII или ISO-8859-1)
curl --fail-with-body -X POST https://portal.example/api/v1/data-detection/analyze \
  -H "Authorization: Bearer $PRX_API_KEY" -F "file=@config.php" -F "categories=credentials,api_keys"
```

| Параметр | Где | Значение |
|---|---|---|
| `text` | JSON или форма | текст до 10 МиБ (обязателен, если нет `file`) |
| `file` | multipart | текстовый файл до 10 МиБ |
| `input_type` | оба | `auto` (по умолчанию: расширение, затем содержимое), `text`, `code`, `json`, `xml`, `html`, `markdown` |
| `encoding` | только `file` | `auto` (ASCII → UTF-8 с BOM или без → ISO-8859-1), `utf-8`, `ascii`, `iso-8859-1` |
| `language` | оба | язык модели spaCy в контейнере, по умолчанию первый из `PRX451_LANGUAGES` |
| `categories` | оба | список или строка через запятую; по умолчанию все шесть |
| `min_score` | оба | порог уверенности 0..1, по умолчанию `PRX451_MIN_SCORE` (0.4) |

Ответ (реальный, с локального стенда):

```json
{"status":"success","input_type":"code","input_length":70,"encoding":"ascii","language":"en",
 "found_count":3,"truncated":false,
 "categories":{"credentials":1,"tokens":0,"api_keys":1,"personal_data":1,"financial":0,"network":0},
 "details":[
  {"type":"password_pattern","category":"credentials","start_index":0,"end_index":21,"original_value":"password = 'admin123'","score":0.85,"rule":"password_assignment","line":1},
  {"type":"api_key","category":"api_keys","start_index":27,"end_index":47,"original_value":"sk_live_abc123xyz456","score":0.95,"rule":"stripe_secret_key","line":2},
  {"type":"email","category":"personal_data","start_index":54,"end_index":70,"original_value":"user@example.com","score":1,"rule":"presidio:EMAIL_ADDRESS","line":3}]}
```

- `start_index`/`end_index` — смещения в **символах Unicode** декодированного
  текста (как `str[start:end]` в Python и `mb_substr` в PHP), конец не включён.
  Для ISO-8859-1 один байт = один символ, поэтому смещения совпадают с
  позициями в файле. UTF-8 BOM снимается и в смещения не входит.
- `input_type` для файла получает суффикс `_file` (`code_file`).
- `found_count` и `categories` считают все находки; `details` ограничен
  `PRX451_MAX_FINDINGS` (10 000), тогда `truncated: true`.
- `rule` — id своего правила или `presidio:<ENTITY>`.
- Вложенные дубликаты убираются: домен внутри email, URL внутри строки
  подключения. Перекрытия разных категорий остаются: `password = 'sk_live_…'`
  даст и `password_pattern`, и `api_key`.
- Полный контракт и коды ошибок — `openapi/prx451.yaml`.

## 2. Категории и источники

| Категория | Типы | Источник |
|---|---|---|
| `credentials` | `password_pattern`, `secret_key`, `private_key`, `connection_string`, `basic_auth` | свои правила |
| `tokens` | `jwt` (проверяется декодированием заголовка), `bearer_token`, `access_token`, `oauth_token` (Google, Yandex, Slack) | свои правила |
| `api_keys` | `api_key`: Stripe, AWS, GitHub, GitLab, Google, OpenAI/Anthropic, Telegram, Yandex Cloud, SendGrid, npm, ключи `prx150`, `api_key = …` | свои правила, Presidio-движок |
| `personal_data` | `person`, `email`, `phone`, `passport`, `ssn`, `date` от Presidio; `phone` (РФ), `passport` (РФ), `snils` (контрольная сумма), `birth_date`, `date` (ДД.ММ.ГГГГ) — свои | Presidio + свои |
| `financial` | `credit_card` (Luhn), `iban` (контрольная сумма), `bank_account`, `crypto_wallet` от Presidio; `swift_bic` (BIC/SWIFT, БИК РФ) — свои | Presidio + свои |
| `network` | `ip_address`, `url`, `mac_address`, `domain` от Presidio; `port` (`host:port`) — свои | Presidio + свои |

Свои правила лежат в `application/modules/prx451_data_detection/rules/recognizers.json`
и уходят в Presidio с каждым запросом как `ad_hoc_recognizers`. Образ
контейнера пересобирать не нужно: правила версионируются вместе с модулем.
У каждого правила есть примеры `match`/`no_match`. Их проверяют
`tests/Tooling/test_prx451_rules.py` (Python `regex`, как в Presidio) и
`tests/Contracts/prx451_detection.php` (PCRE).

## 3. Большие тексты

Presidio (spaCy) работает с одним документом не больше ~1 млн символов, а
один запрос на 10 МиБ занял бы весь таймаут. Поэтому текст режется на
фрагменты по `PRX451_CHUNK_BYTES` (100 КБ). Резы приходятся на переводы
строк и не разрывают символы UTF-8. Соседние фрагменты перекрываются на
`PRX451_CHUNK_OVERLAP_BYTES` (4 КБ), чтобы длинная сущность (PEM-ключ, JWT) не
разорвалась. Находку отдаёт тот фрагмент, в собственной части которого она
начинается, поэтому дублей на стыке нет. Фрагменты уходят параллельно
(`curl_multi`, `PRX451_PRESIDIO_CONCURRENCY`, по умолчанию 4). На каждый
запрос действует `PRX451_PRESIDIO_TIMEOUT`, на весь анализ —
`PRX451_PRESIDIO_TOTAL_TIMEOUT`.

## 4. Подключение контейнера

```bash
docker run -d --name presidio-analyzer -p 4000:3000 mcr.microsoft.com/presidio-analyzer:latest
curl http://127.0.0.1:4000/health          # Presidio Analyzer service is up
```

В `.env` портала:

```
PRX451_PRESIDIO_URL=http://172.31.70.22:4000   # origin без /analyze
PRX451_LANGUAGES=en
```

- Стандартный образ содержит модель `en_core_web_lg`. Для `PERSON`/`LOCATION`
  на русском нужен образ с моделью `ru_core_news_*` и `PRX451_LANGUAGES=en,ru`.
  Регулярные правила и встроенные распознаватели email/карт/IBAN/IP/URL от
  языка почти не зависят.
- Presidio сам не проверяет авторизацию. Держите его во внутренней сети. Если
  контейнер стоит за шлюзом с ключом, задайте `PRX451_PRESIDIO_API_KEY`
  (заголовок `PRX451_PRESIDIO_AUTH_HEADER`, схема `PRX451_PRESIDIO_AUTH_SCHEME`).
- Тело запроса: PHP `post_max_size` и nginx `client_max_body_size` должны быть
  не меньше `PRX451_MAX_BODY_BYTES` (60 МиБ, с запасом на `\uXXXX` в JSON). В
  `docker/` уже стоит 64M. `bin/serve` даёт только 12M — этого хватает для
  файла в 10 МиБ, но не для JSON того же объёма с кириллицей.
- Ключ потребителя: `/prx150_api_hub` → «Новый ключ» → scope «Поиск
  чувствительных данных». Лимит по умолчанию — 60 запросов/мин.

## 5. Ошибки

Ошибки возвращаются как JSON `{"error":{"code":"…","details":{…}}}` и не
раскрывают ответ контейнера. При 503/504 выставляется `Retry-After: 5`.

| HTTP | code | Когда |
|---|---|---|
| 400 | `invalid_json`, `text_required` | тело не JSON-объект; нет текста или файла |
| 401/403/429 | `unauthorized`, `forbidden`, `rate_limited` | ключ prx150 |
| 405 | `method_not_allowed` | не POST (ключ не проверяется) |
| 413 | `text_too_large` | больше 10 МиБ текста или лимита тела |
| 415 | `unsupported_encoding`, `unsupported_file` | BOM UTF-16/32; двоичный файл |
| 422 | `invalid_option`, `invalid_encoding`, `invalid_text` | параметр; байты не в заявленной кодировке |
| 502 | `presidio_error`, `presidio_rejected`, `presidio_invalid_response` | контейнер ответил ошибкой или не тем |
| 503 | `presidio_unavailable`, `presidio_auth`, `presidio_config`, `rules_unavailable` | нет связи, 401/403 от шлюза, неверный URL |
| 504 | `presidio_timeout` | таймаут фрагмента или всего анализа |

## 6. Проверка

- Страница `/prx451_data_detection` (любой сотрудник; адрес и ключ — только админу): статус контейнера,
  форма с текстом или файлом, таблица находок, подсветка в тексте, JSON.
- `PRX451_LIVE_URL=http://127.0.0.1:4000 php tests/Support/mini_runner.php Prx451PresidioLive`
  — проверка против настоящего контейнера. С `PRX451_LIVE_BIG=1` добавляется
  файл в 10 МиБ.
