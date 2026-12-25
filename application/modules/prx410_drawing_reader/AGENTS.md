# prx410_drawing_reader — чтение сложных чертежей

<!-- context-index:begin -->
<!-- Индекс разделов. Генерируется: python3 .tools/context_pack.py index application/modules/prx410_drawing_reader/AGENTS.md --write. Руками не править. -->
| Раздел | Строка | Размер |
|---|---|---|
|   Назначение | 15 | 0,9 КБ |
|   Состояние | 27 | 1,4 КБ |
|   Контракты | 43 | 2,4 КБ |
|   Карта | 68 | 1,2 КБ |
|   Проверки | 89 | 0,4 КБ |
|   Не трогать без причины | 98 | 0,5 КБ |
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

Не сделано: машинный API `/api/v1/…` с ключом `prx150` (scope не объявлен в манифесте);
XLSX в интерфейсе (CLI `python -m prx_workers.drawing xlsx`); идемпотентность
отправки (повторный POST создаёт второе задание); потоковая выдача файла воркеру
(`Storage::read_owned` читает целиком, потолок 150 МБ упирается в `memory_limit`).
Развёртывание: `upload_max_filesize` и `post_max_size` в `php.ini` не меньше 150 МБ, иначе большой
файл отвечает `file_too_large` до проверки модуля. Результат ограничен 10 МБ (лимит prx212 для `put`).

Проверено статически: `php -l`, контракт `tests/Contracts/prx410_drawing_reader.php`,
воркер в CI. В браузере, с PostgreSQL и реальным PHP-сервером не запускалось.

## Контракты

- Маршруты (`init.php`): воркер `prx410_drawing_reader/worker/<id>/<file|result>`
  (первым), страница `prx410_drawing_reader(/<action>(/<id>))`: `index`, `view/<id>`, `result/<id>`.
- Воркер: `GET .../file` отдаёт байты файла; `POST .../result` принимает `{"result": …}`.
  Заголовки: `X-Worker-Token` (`Prx_Gate::worker_request`), `X-PRX-Worker-Attempt`.
  Аренда: задача `processing` и номер попытки совпадают, иначе `409 lease_lost`.
- Полезная нагрузка задачи: `{read_id, kind, source, profile?}` — тот же протокол,
  что у `prx396` (обработчик `handler.py`). Адрес `base` в обработчике = `/prx410_drawing_reader/worker`.
- Таблица: `prx_410_reads` (одна строка на задание; `job_id`, `created_by`, `kind`,
  `source`, `file_id`, `file_sha256`, `result_file_id`, `summary`, `expires_at`).
  Имя исходного файла не хранится.
- Права: `prx410.ui` (роль `login`). Владелец и администратор видят задание;
  чужой ID — 404. Гость — 401/403 из `require`.
- Изменение состояния только POST + CSRF (`Prx_PostGuard`), после записи — 303 (PRG).
- Формат распознаётся по содержимому: `%PDF-` или DXF (ASCII «0/SECTION», бинарный).
  В prx212 DXF хранится как `application/octet-stream` (тип из allowlist).
- Ошибки: `Prx410_Error extends Prx_DomainError`. Коды воркера (`FAILED_CODES`) — те же
  строки, что `handler.py` (`PERMANENT_CODES` и временные). Текст для человека — в контроллере и view.
- Пределы (`config/prx410_drawing_reader.php`, из окружения с диапазонами):
  `PRX410_MAX_FILE_BYTES` (по умолчанию 150 МБ, как у воркера), `PRX410_MAX_RESULT_BYTES` (потолок 10 МБ — лимит prx212 для put),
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
| воркер | `classes/Controller/Prx410/Worker.php` |
| сценарий, аренда, результат, очистка | `classes/Service/Prx410/Drawing.php` |
| распознавание формата, пределы | `classes/Service/Prx410/Format.php`, `Limits.php` |
| доступ к заданию | `classes/Policy/Prx410/Read.php` |
| запросы (SQL) | `classes/Model/Prx410/Read.php` |
| ошибка модуля | `classes/Prx410/Error.php` |
| очистка (`bin/console prx410:purge`) | `classes/Task/Prx410/Purge.php` |
| таблица | `migrations_pg/pgMigration_Prx_410_001_Reads.php` |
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

- Имя таблицы и миграцию после релиза: добавлять следующую миграцию.
- Коды ошибок воркера: менять одновременно в `handler.py` и `FAILED_CODES`.
- Адрес `/prx410_drawing_reader/worker` и заголовки: он зашит в обработчик.
- `Storage::save` с `max_file_bytes`: лимит должен совпадать с `MAX_FILE_BYTES` воркера.
