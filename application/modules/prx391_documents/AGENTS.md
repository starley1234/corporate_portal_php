# prx391_documents — реестр входящих и карточка

> Тестовый контур: подключение — явный общий блок в `application/bootstrap.php`; UI только для администратора. См. `docs/QUICK-CHECK.md`.

<!-- context-index:begin -->
<!-- Индекс разделов. Генерируется: python3 .tools/context_pack.py index application/modules/prx391_documents/AGENTS.md --write. Руками не править. -->
| Раздел | Строка | Размер |
|---|---|---|
|   Состояние | 21 | 0,6 КБ |
|   Границы | 29 | 0,4 КБ |
|   Маршруты | 36 | 1,2 КБ |
|   Права | 51 | 1,1 КБ |
|   Структура сервиса | 65 | 0,6 КБ |
|   Публичные методы | 75 | 1,8 КБ |
|   Правила данных | 97 | 0,5 КБ |
|   Machine read API | 105 | 1,5 КБ |
|   Проверки | 123 | 1,2 КБ |
|   Batch-заголовки для анализа | 139 | 1,0 КБ |
|   Автоматизация (25.11.2026): `bin/console documents:auto` | 150 | 1,2 КБ |
<!-- context-index:end -->
## Состояние

MVP: регистрация из конверта prx390, карточка с реквизитами, типы,
корреспонденты, провенанс полей и журнал. Применение предложений prx392 и
снимок срока от prx393 — через публичные методы, не чтением чужих таблиц.
Добавлен внешний read-only API `/api/v1/incoming-documents`; machine scopes
сопоставлены с `Policy_Prx391_Document` и отделены от actor ACL.

## Границы

Владеет `prx_391_types`, `prx_391_correspondents`, `prx_391_documents`,
`prx_391_field_events`, `prx_391_history`. `deadline_at` — денормализованный
снимок для списков; источник истины — prx393. Карточка никогда не пишется
из воркера напрямую.

## Маршруты

- `/prx391_documents` — реестр с фильтрами и лентой.
- `/prx391_documents/<id>` — карточка, вложения, текст, предложение ИИ, сроки, ответы.
  Письмо с несколькими файлами — одна карточка; текст показан у каждого файла.
- `POST /prx391_documents/save/<id>`, `/prx391_documents/close/<id>`, `/prx391_documents/reopen/<id>`.
- `/prx391_documents/file/<file_id>` — скачивание вложения после проверки доступа.
- `/prx391_documents/api/health` (worker-only legacy probe).
- `GET /api/v1/incoming-documents` и `GET /api/v1/incoming-documents/<id>` —
  внешний read-only API через ключ prx150; `prx391.read` обязателен.
  Ключ с `organization_id` видит только свою организацию; ключ без неё
  получает 403, если администратор отдельно не выдал `prx391.read_all`.
  `prx391.read_sensitive` отдельно разрешает грифы `personal|commercial` и
  allowlist полей отправителя/сводки. Архив всегда исключён.

## Права

Текущий `acl.php` — admin-only; внешний API не меняет ACL UI. Для actor
`Policy_Prx391_Document` сохраняет прежнюю матрицу: обычный читатель видит
`public|internal`, docflow lawyer/manager/admin — также `personal|commercial`.
Machine principal не получает actor-роли: `machineAccess()` требует
`prx391.read`, организацию ключа (либо отдельный `prx391.read_all` при NULL),
а `prx391.read_sensitive` — независимый гриф/field gate. Org-bound ключ не
становится глобальным даже при `read_all`. Неизвестные значения sensitivity
в machine API закрыты; SQL-list, count и карточка используют тот же allowlist.
Пользовательские методы принимают `Prx_Actor`; NULL — гость, массивы не принимаются.
Без права чтения `document()` возвращает NULL, `visible_ids/history` — пусто,
`list_documents/stats` требуют право до чтения БД.

## Структура сервиса

`Service_Prx391_Documents` — публичный фасад. Внутри:
- `Service_Prx391_Registry` — чтение: реестр, карточка, справочники, сводка;
- `Service_Prx391_Card` — запись: ручные правки, закрытие, применение ИИ;
- `Documents` — регистрация из prx390 и фасад; права делегирует `Policy_Prx391_Document`.

Вьюха карточки собрана из `views/prx391/partials/*` (`card`, `analysis`,
`attachments`, `field_events` и блоки правой колонки).

## Публичные методы

- `register_from_message($message_id)` — идемпотентная регистрация.
- `document($id, $actor)` / `list_documents($filters, $actor)` / `stats($actor)`.
- `visible_ids($ids, $actor)` — пакетная проверка доступа к предложенным ID;
  `recent_history($limit, $actor)` не показывает историю скрытых карточек.
  Без актора оба метода не дают доступ к пользовательским данным.
- `save_card($id, $input, $actor)` — ручная правка, событие
  `prx391.document.updated` с `recalc`.
- `apply_analysis($id, $payload, $suggestion_id, $actor, $overwrite)` — только
  после «Применить»; каждое поле пишется в `prx_391_field_events` с `source=llm`.
- `set_sla_snapshot($id, $data)` — вызывает prx393, обратного чтения нет.
- `open_ids_for_processing($limit=200)` — доверенный пакетный контракт для
  пересчёта prx393. Только ID незакрытых/неархивных карточек, порядок
  `received_at DESC, id DESC`, не более limit; limit <= 0 даёт []. Не UI-выдача.
- `document_for_processing($id)` — доверенное чтение worker/маршрутизации,
  не пользовательский API. Вызывают только серверные сервисы prx392/393;
  контроллеры его не используют. Это явный контракт вместо системного actor.
- `upsert_correspondent($name, $inn, $email)`.

События: `prx391.document.registered`, `prx391.document.updated`.

## Правила данных

- Рег. № `ВХ-<год>-<5 цифр>` из последовательности, неизменяем.
- `source_message_id` уникален: повторный текст не создаёт вторую карточку.
- Пустые значения не затирают заполненные без `overwrite`; пропуски
  перечисляются в результате применения.
- Секретов и полных текстов писем в `prx_391_history` нет.

## Machine read API

`Controller_Prx391_Api` наследует `Controller_Prx150_Machine`: ключ, scope,
rate limit, usage log и request id проверяются централизованно. `Service_Prx391_Api`
нормализует фильтры и вызывает allowlist-only `Model_Prx391_Api`; модель
применяет org/sensitivity/archived predicates к list, count и detail, отдаёт
только базовые поля без текста письма, истории и `file_id`. `read_sensitive`
добавляет отправителя, ИНН/email, summary, сумму, договор и assignee. Пагинация
ограничена 100 записями, ID и query параметры проверяются строго.

`prx390_messages` изначально не имел org. Новая миграция 390_002 добавляет
nullable organization_id и tenant-aware SHA dedupe. Внешний отправитель не
является источником tenant; папка получает `PRX390_ORGANIZATION_ID`, а UI upload
— organization проверенного actor. `register_from_message()` копирует только
проверенную организацию конверта в `prx_391_documents`. Старые строки без
достоверного tenant не backfill-ятся догадкой: org-bound API их не выдаёт,
а глобальный ключ требует отдельного `prx391.read_all`.

## Проверки

`php tests/Contracts/prx391_read_api.php` удерживает policy/scopes, отсутствие
межорганизационного доступа, чувствительность и SQL-фильтры. `php tests/Contracts/docflow_org_scope.php`
проверяет tenant-перенос из конверта и tenant-aware дедупликацию.
`python3 .tools/portal_check.py`, `bash .tools/php_check_all.sh`,
`python3 -m pytest workers/tests/handlers/prx390_intake/test_docflow.py`.

`tests/Contracts/docflow_access.php` — guest/system-flags/type-регрессии.
`DocflowAccessTest` на PostgreSQL проверяет ролевую матрицу, одинаковую
видимость списков/карточек/истории/статистики, гриф и атрибуцию изменений.
Матрица docflow-ролей включается только в fixture теста, ACL production не меняется.

`WorkflowBoundariesTest` проверяет выбор ID/лимит/равные даты, исключение
closed/archived и пересчёт только выбранной порции через публичный фасад.

## Batch-заголовки для анализа

`headers_for_processing(array $ids)` — доверенное межсервисное чтение только
id/reg_no/subject, результат по ID. Пустые/невалидные ID отбрасываются до БД,
положительные целые/цифровые строки нормализуются и дедуплицируются; один SELECT
на непустой batch. Пропавшие ID отсутствуют; порядок выдачи не является контрактом.
Используется фасадом и `Service_Prx392_Runs`, не контроллерами/views/Task.
Не применяет пользовательский ACL: для пользовательских списков остаются
actor-aware методы. `AnalysisHeadersIntegrationTest` и `analysis_headers.php`
удерживают проекцию и нормализацию ID; snapshot-кэша нет.

## Автоматизация (25.11.2026): `bin/console documents:auto`

Раз в минуту по манифесту (`schedule.documents_auto`), исполняет
`bin/console portal:maintain` (prx103) — отдельная строка cron больше не нужна.

Шаги включаются флагами `.env` (по умолчанию ВЫКЛ — включение = решение владельца):

- `PRX390_AUTO_SCAN=1` — скан папки входящих prx390 без кнопки
  (`Service_Prx390_Intake::scan_folder_automatically()`, ACL не проверяется
  намеренно: действует планировщик, не пользователь);
- `PRX391_AUTO_AI=1` — разбор ИИ для документов реестра **без прогонов**
  (`Service_Prx392_Analysis::queue_automatically()`, идемпотентно:
  advisory-лок + input_hash; документ без текста ждёт doc.normalize —
  берётся на следующем проходе). Ручная кнопка «разбор ИИ» остаётся.

`limit=N` — сколько документов ставить в очередь за проход (по умолчанию 10).
