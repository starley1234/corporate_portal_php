# prx410_drawing_reader — чтение сложных чертежей

<!-- context-index:begin -->
<!-- Индекс разделов. Генерируется: python3 .tools/context_pack.py index application/modules/prx410_drawing_reader/AGENTS.md --write. Руками не править. -->
| Раздел | Строка | Размер |
|---|---|---|
|   Назначение | 15 | 0,9 КБ |
|   Состояние | 27 | 1,6 КБ |
|   Контракты | 45 | 4,9 КБ |
|   Карта | 88 | 1,3 КБ |
|   Проверки | 110 | 0,4 КБ |
|   Не трогать без причины | 119 | 0,7 КБ |
<!-- context-index:end -->

## Назначение

Сборочные и электрические чертежи (DXF и PDF-листы) → `drawing-result.v1`:
листы, сущности (позиции, выноски, обозначения), связи (цепи, соединения),
предупреждения и статистика. Результат для информационных систем и LLM.

Разделение ролей (ADR-004, «модель извлекает, код решает»):
- **PHP** владеет интерфейсом, загрузкой, очередью `prx120`, хранением (`prx212`),
  правами и выдачей результата;
- **воркер** (`workers/prx_workers/drawing`, канал `drawing.read`) считает:
  DXF — детерминированно, PDF — через VLM по тайлам с проверками кодом.

## Состояние

Работает от загрузки до JSON: форма (файл, вид, профиль), постановка в очередь,
воркер забирает файл `/file`, отдаёт `/result`, страница статуса обновляется сама,
JSON скачивается. Очистка истёкших заданий — `bin/console prx410:purge`.

Машинный API через `prx150`: `POST /api/v1/drawing-reads` (202), `GET …/<id>`, `GET …/<id>/result`.
Scope `prx410.read`, владелец задания — ID ключа. Отправка идемпотентна (`Idempotency-Key`).

Не сделано: XLSX в интерфейсе (CLI `python -m prx_workers.drawing xlsx`); потоковая выдача
файла воркеру (`Storage::read_owned` читает целиком, потолок 150 МБ упирается в `memory_limit`).
Развёртывание: `upload_max_filesize` и `post_max_size` в `php.ini` не меньше 150 МБ, иначе большой
файл отвечает `file_too_large` до проверки модуля. Результат ограничен 10 МБ (лимит prx212 для `put`).

Проверено: `php -l`, контракт `tests/Contracts/prx410_drawing_reader.php` (статика и связки),
миграции 001–002 на настоящем PostgreSQL (CHECK владельца, откат, повторный накат), воркер в CI.
Не запускалось: Kohana-запрос к маршрутам, права и API на живом сервере с prx150.

## Контракты

- Маршруты (`init.php`): воркер `prx410_drawing_reader/worker/<id>/<file|result>`
  (первым), страница `prx410_drawing_reader(/<action>(/<id>))`: `index`, `view/<id>`, `result/<id>`.
- Воркер: `GET .../file` отдаёт байты файла; `POST .../result` принимает `{"result": …}`.
  Заголовки: `X-Worker-Token` (`Prx_Gate::worker_request`), `X-PRX-Worker-Attempt`.
  Аренда: задача `processing` и номер попытки совпадают, иначе `409 lease_lost`.
- Полезная нагрузка задачи: `{read_id, kind, source, profile?}` — тот же протокол,
  что у `prx396` (обработчик `handler.py`). Адрес `base` в обработчике = `/prx410_drawing_reader/worker`.
- Таблица: `prx_410_reads` (одна строка на задание; `job_id`, `created_by`, `api_client_id`,
  `kind`, `source`, `file_id`, `file_sha256`, `result_file_id`, `summary`, `expires_at`).
  Ровно один владелец: `created_by` (сотрудник) или `api_client_id` (ключ prx150).
  Имя исходного файла не хранится.
- Владелец во внутреннем виде (`Policy_Prx410_Read::ownerId`): ключ prx150 → `+ID`,
  сотрудник → `-ID`. Пространства не пересекаются; `Idempotency` и очередь получают этот ключ.
- Файлы модуля сохраняются **системными** (`user_id NULL`): `read_owned`/`delete_owned` prx212
  работают только с такими. Владелец задан строкой таблицы, не полем файла.
- Права сотрудника: `prx410.ui` (роль `login`). Владелец и администратор видят задание;
  чужой ID — 404. Гость — 401/403 из `require`.
- Права API: scope `prx410.read` (`api_scopes` в манифесте). Реальный лимит запросов задаёт ключ
  (`rate_limit_per_min` у prx150); `rate_limit` в scope — справочное значение для админки. Владелец-ключ
  видит только свои задания. Лимиты ключа (`max_file_bytes`, `allowed_formats`) применяются при приёме
  и не поднимают глобальный лимит модуля.
- API (`Controller_Prx410_Api`, наследует `Controller_Prx150_Machine`): ключ, scope, лимит
  и журнал — в базе. CSRF не применяется (`machine_request`), вместо него Bearer.
  Ошибки — `{error:{code}}` через `Prx_DomainError`. Результат — drawing-result.v1 как есть.
  Статус `succeeded` без результата — `failed/result_unavailable`, не успех.
- Идемпотентность (`Prx_Idempotency`, scope `prx410.read`): `begin` открывает транзакцию,
  `finish` (строка, задача и ключ) — коммит, сбой — `abort`. Хеш запроса покрывает файл,
  `kind` и профиль: повтор с другим телом — `409 idempotency_conflict`. Форма страницы
  получает ключ при открытии (`idem_key`): повторная отправка той же формы возвращает тот же `read_id`, новое открытие страницы даёт новый ключ. Вложенный `Prx_Db::transaction` запрещён.
- Изменение состояния в интерфейсе: POST + CSRF (`Prx_PostGuard` в базе `Controller_Base`),
  после записи — 303 (PRG). API и воркер идут по своим путям без сессии.
- Формат распознаётся по содержимому: `%PDF-` или DXF (ASCII «0/SECTION», бинарный).
  В prx212 DXF хранится как `application/octet-stream` (тип из allowlist).
- Ошибки: `Prx410_Error extends Prx_DomainError`. Коды воркера (`FAILED_CODES`) — те же
  строки, что `handler.py` (`PERMANENT_CODES` и временные). Текст для человека — в контроллере и view.
- Пределы (`config/prx410_drawing_reader.php`, из окружения с диапазонами):
  `PRX410_MAX_FILE_BYTES` (по умолчанию 150 МБ, как у воркера), результат фиксирован 10 МБ (лимит prx212 для `put`),
  `PRX410_RESULT_TTL_HOURS`, `PRX410_TASK_TIMEOUT_SEC` (900 с), `PRX410_MAX_ATTEMPTS`.
- Профиль: `config/profile.template.json` — шаблон из `profile-template` воркера.
  Здесь проверяется только JSON-объект и размер (32 КБ); схему проверяет воркер.

## Карта

| что | где |
|---|---|
| манифест | `config/prx_module.php` |
| пределы | `config/prx410_drawing_reader.php` |
| шаблон профиля | `config/profile.template.json` |
| маршруты | `init.php` |
| страница, JSON | `classes/Controller/Prx410/Page.php` |
| машинный API через prx150 | `classes/Controller/Prx410/Api.php` |
| воркер | `classes/Controller/Prx410/Worker.php` |
| сценарий, аренда, результат, очистка | `classes/Service/Prx410/Drawing.php` |
| распознавание формата, пределы | `classes/Service/Prx410/Format.php`, `Limits.php` |
| доступ к заданию, владелец | `classes/Policy/Prx410/Read.php` |
| запросы (SQL) | `classes/Model/Prx410/Read.php` |
| ошибка модуля | `classes/Prx410/Error.php` |
| очистка (`bin/console prx410:purge`) | `classes/Task/Prx410/Purge.php` |
| таблица | `migrations_pg/pgMigration_Prx_410_001_Reads.php`, `…_002_ApiOwner.php` |
| страницы | `views/prx410/index.php`, `view.php` |
| обработчик воркера | `workers/prx_workers/handlers/prx410_drawing_reader/handler.py` |
| алгоритм и схема результата | `workers/prx_workers/drawing/`, `docs/DESIGN-DRAWING-VLM.md` |

## Проверки

```bash
php tests/Contracts/prx410_drawing_reader.php        # манифест, ACL, маршруты, формат, валидация
bash .tools/php_check_all.sh application             # PHP-линты платформы
python3 .tools/manifest_check.py                     # схема манифеста
PYTHONPATH=workers python -m pytest workers/tests/drawing -q   # алгоритм, обработчик, CLI
```

## Не трогать без причины

- Имя таблицы и миграции после релиза: добавлять следующую миграцию; 001 и 002 не редактировать.
- Владельца не хранить в `file_id` и не делать системные файлы владельческими: prx212 не даст их прочитать.
- Коды ошибок воркера: менять одновременно в `handler.py` и `FAILED_CODES`.
- Адрес `/prx410_drawing_reader/worker` и заголовки: он зашит в обработчик.
- `Storage::save` с `max_file_bytes`: лимит должен совпадать с `MAX_FILE_BYTES` воркера.
