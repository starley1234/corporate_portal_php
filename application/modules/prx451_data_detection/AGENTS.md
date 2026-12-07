# prx451_data_detection — поиск чувствительных данных

<!-- context-index:begin -->
<!-- Индекс разделов. Генерируется: python3 .tools/context_pack.py index application/modules/prx451_data_detection/AGENTS.md --write. Руками не править. -->
| Раздел | Строка | Размер |
|---|---|---|
|   Назначение | 15 | 0,6 КБ |
|   Контракты | 23 | 1,5 КБ |
|   Как устроено | 43 | 1,2 КБ |
|   Правила | 61 | 0,6 КБ |
|   Состояние | 74 | 0,5 КБ |
|   Карта | 82 | 0,7 КБ |
|   Проверки | 96 | 0,9 КБ |
<!-- context-index:end -->
## Назначение

Находит пароли, секреты, токены, API-ключи, персональные, финансовые и
сетевые данные в тексте, коде, JSON, XML, HTML и Markdown (до 10 МиБ,
UTF-8/ASCII/ISO-8859-1). Использует Microsoft Presidio Analyzer v2.x во
внешнем Docker-контейнере и свои правила. **Только поиск:** не маскирует, не
хранит, не логирует. Возвращает исходные значения с координатами.

## Контракты

- Машинный API: `POST /api/v1/data-detection/analyze`. Принимает JSON `{text, …}`,
  форму или multipart `file`. Ответ — `{status, input_type, input_length,
  encoding, language, found_count, truncated, categories, details[]}`. Полный
  контракт — `openapi/prx451.yaml`; `tests/Js/prx451.test.mjs` сверяет с ним
  типы и коды ошибок.
- Доступ: ключ prx150 + scope `prx451.analyze` (`Controller_Prx150_Machine`).
  Не-POST сразу получает 405, без проверки ключа.
- Страница проверки: `/prx451_data_detection`, право `prx451.view` (роль login —
  любой сотрудник). Адрес контейнера, ключ и переменные `.env` видит только admin.
  CSRF проверяет глобальный `Prx_PostGuard`. Ответ отдаётся с `no-store`.
- Смещения считаются в символах Unicode (Presidio использует Python `regex`).
  В PHP — только `mb_*`, не байты.
- Секреты и приватное: в лог и событие `prx451.content.analyzed` попадают
  только размеры и счётчики. Текст, значения и имя файла туда не попадают
  никогда.
- Ошибки: `Prx451_Error` (наследует `Prx_DomainError`) → JSON без
  внутренностей контейнера. На 503/504 ставится `Retry-After`.

## Как устроено

`Detector::analyze` выполняет шаги по порядку:

1. `Input::decode` — кодировка, снятие BOM, отказ для UTF-16 и двоичных файлов.
2. `Input::input_type` — тип по параметру, затем по расширению, затем по
   содержимому.
3. `Chunker::split` — фрагменты по 100 КБ с перекрытием 4 КБ, рез по переводу
   строки.
4. `Presidio::analyze_many` — `curl_multi` с параллелизмом и общим дедлайном.
   В каждый запрос уходят `entities` выбранных категорий и
   `ad_hoc_recognizers` из `rules/recognizers.json`.
5. `Presidio::parse` — строгая проверка ответа.
6. `Normalizer::details` — маппинг типа и категории, валидаторы (jwt, snils,
   swift_bic), `min_score`, глобальные смещения, дедупликация на стыках и
   подавление вложенных находок по `suppress`.
7. `add_lines` — номер строки для каждой находки.

## Правила

`rules/recognizers.json` — единственный источник своих правил: id, entity
`PRX451_*`, type, category, score, context, примеры `match`/`no_match`. При
правке правил:

- `python3 -m unittest tests.Tooling.test_prx451_rules` — Python `regex`, как в
  Presidio;
- `php tests/Contracts/prx451_detection.php` — PCRE.

Регулярное выражение должно компилироваться в обоих движках. Не используйте
`(?i)` внутри: Presidio и так включает IGNORECASE|DOTALL|MULTILINE.

## Состояние

Модуль реализован полностью: API, страница, правила, нарезка 10 МиБ, отказы
контейнера. Проверен на локальном Presidio 2.2.366 (spaCy без NER-модели,
поэтому `PERSON`/`LOCATION` не проверены) и на фейке
`tests/Support/presidio_fake.php`. Боевой контейнер `en_core_web_lg`, русская
модель и прокси/FPM не проверены. Миграции и очередь не нужны.

## Карта

| что | где |
|---|---|
| маршруты | `init.php` |
| манифест и scope | `config/prx_module.php` |
| настройки, маппинг Presidio, suppress | `config/prx451_data_detection.php` |
| свои правила | `rules/recognizers.json`, `classes/Service/Prx451/Rules.php` |
| вход, нарезка, контейнер, нормализация | `classes/Service/Prx451/{Input,Chunker,Presidio,Normalizer}.php` |
| сценарий | `classes/Service/Prx451/Detector.php` |
| API | `classes/Controller/Prx451/Api.php` |
| страница | `classes/Controller/Prx451/Page.php`, `views/prx451/{index,script}.php` |
| ошибки | `classes/Prx451/Error.php` |

## Проверки

- `php tests/Contracts/prx451_detection.php`: правила, кодировки, типы,
  нарезка, нормализация, валидаторы, разбор ответа, тело API, 405. Отдельно —
  настоящий cURL против фейка: полный путь, 10 МиБ, отказы 500/мусор/смещения/
  401/таймаут/нет связи.
- `php tests/Support/mini_runner.php Prx451Detection`: конфиг, маршруты, ACL,
  scope.
- `PRX451_LIVE_URL=http://127.0.0.1:4000 php tests/Support/mini_runner.php Prx451PresidioLive`:
  настоящий контейнер; с `PRX451_LIVE_BIG=1` добавляется 10 МиБ.
- `node --test tests/Js/prx451.test.mjs`, `python3 .tools/design_audit.py --check`.

Подробности для интеграторов — `docs/integrations/data-detection.md`.
