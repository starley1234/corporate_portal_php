# Чтение чертежей: запуск и контракт API v1

`prx410_drawing_reader` превращает сборочный или электрический чертёж в
`drawing-result.v1`: листы, сущности (позиции, выноски, обозначения), связи
(цепи и соединения), предупреждения и статистика. Потребители — внешняя СЭД и
LLM-агенты. Интерфейс сотрудника (`/prx410_drawing_reader`) — для проверки
вручную, интеграция идёт через API.

Схема результата: `workers/prx_workers/drawing/schema/drawing-result.v1.schema.json`
(пример: `drawing-result.v1.example.json` рядом).

## 1. Развёртывание

1. PHP: `bin/console db:migrate` (миграции `prx_410_*`, нужны `prx_150_*` и `prx_212_*`).
2. Ключ API: в `/prx150_api_hub` создайте ключ с правом `prx410.read` и сразу
   скопируйте: повторно он не показывается. Лимит запросов задаёт сам ключ
   (`rate_limit_per_min`).
3. Загрузка: `upload_max_filesize` и `post_max_size` в `php.ini` не меньше 150 МБ,
   иначе большой файл отвечает `file_too_large` до проверки модуля.
4. `WORKER_API_TOKEN` должен совпадать на PHP и Python.
5. Python: `python3 -m pip install -r workers/requirements.txt`. Если в
   `WORKER_CHANNELS` задан список, добавьте `drawing.read`: иначе воркер не
   возьмёт задачи. Пустой список включает все зарегистрированные каналы.
6. Для **DXF** дополнительных ключей не нужно. Для **PDF** (растровый лист) воркер
   читает модель из окружения: `LOCAL_API_URL`, `LOCAL_API_KEY`,
   `DEFAULT_LLM_MODEL` (см. [`docs/DESIGN-DRAWING-VLM.md`](../DESIGN-DRAWING-VLM.md)).
   Без них PDF получает ошибку `vision_config`. Рендер PDF работает без poppler (PDFium).
7. Адрес воркера к PHP: `PRX410_DRAWING_READER_API_BASE`, если он не совпадает с
   общим адресом сайта (`APP_URL` + `/prx410_drawing_reader/worker`).

Пределы (окружение PHP, значения по умолчанию в скобках):
`PRX410_MAX_FILE_BYTES` (150 МБ, не больше 150 МБ), `PRX410_RESULT_TTL_HOURS`
(24 ч), `PRX410_TASK_TIMEOUT_SEC` (900 с), `PRX410_MAX_ATTEMPTS` (2).
Результат ограничен 10 МБ: больший результат не сохраняется, задача завершается ошибкой.

## 2. Запрос: постановка

```
POST /api/v1/drawing-reads
Authorization: Bearer prx_<64 hex>
Idempotency-Key: <ваш уникальный ключ задания: до 128 символов из A-Z, a-z, 0-9, точки, _, : и ->
Content-Type: multipart/form-data

file=@assembly.dxf           (обязательно: DXF или PDF, распознаётся по содержимому)
kind=assembly                (обязательно: assembly | electrical)
profile={"snap_mm": 0.5}     (необязательно: JSON-объект; пусто — профиль по умолчанию)
```

Ответ `202 Accepted`:

```json
{"id": 42, "status": "queued", "status_url": "/api/v1/drawing-reads/42"}
```

Идемпотентность: повтор с тем же `Idempotency-Key` и **тем же телом** возвращает
тот же `id` без второго задания. Тот же ключ с другим файлом, видом или профилем
даёт `409 idempotency_conflict`. Ключ хранится `PRX_IDEMPOTENCY_TTL_HOURS` часов
(по умолчанию 24). Ключ нужен для каждого задания: без заголовка — `400`.

## 3. Статус

```
GET /api/v1/drawing-reads/42
Authorization: Bearer prx_<64 hex>
```

```json
{"id": 42, "status": "running", "kind": "assembly", "source": "dxf", "attempt": 1,
 "expires_at": "2026-12-26T10:00:00+00:00"}
```

`status`:

| Значение | Что значит |
|---|---|
| `queued` | задача в очереди |
| `running` | воркер считает |
| `succeeded` | результат готов, есть `result_url` |
| `failed` | задача завершилась ошибкой, в `error.code` причина |
| `canceled` | задачу отменил оператор очереди |

Опрашивайте статус с паузой (например, 5–10 с). Для PDF задача длится дольше:
по тайлам идёт VLM.

Коды `error.code` (`failed`):

| Код | Смысл |
|---|---|
| `invalid_dxf`, `invalid_pdf` | файл не читается |
| `empty_geometry` | в DXF нет геометрии для разбора |
| `vision_config`, `vision_unavailable`, `vision_tiles_failed` | VLM не настроен, недоступен или не разобрал тайлы |
| `pdftoppm_unavailable` | внутренняя ошибка рендера PDF |
| `profile_invalid` | профиль не прошёл проверку воркером |
| `file_unavailable` | файл недоступен к моменту обработки (истёк срок) |
| `lease_lost` | задача перехвачена другой попыткой |
| `result_unavailable` | задача завершилась, но результат не сохранён |
| `worker_lost`, `worker_crash_loop` | воркер остановлен обслуживанием очереди |
| `job_timeout` | не уложились в `PRX410_TASK_TIMEOUT_SEC` |
| `job_failed` | прочая ошибка задачи |

Ошибки ответа API: `{"error": {"code": "..."}}`. Частые: `401 unauthorized`,
`403 forbidden` (нет scope), `404 not_found` (нет задания или чужое; срок истёк),
`413 file_too_large`, `415 format_unsupported`, `415 format_not_allowed` (формат
запрещён ключом), `409 not_ready`, `503 service_unavailable`.

## 4. Результат

```
GET /api/v1/drawing-reads/42/result
Authorization: Bearer prx_<64 hex>
```

Тело — `drawing-result.v1` как есть (`Content-Type: application/json`). До
готовности — `409 not_ready`. Срок хранения: `PRX410_RESULT_TTL_HOURS`; после него
задание и результат удаляются (`bin/console prx410:purge`, каждые 10 минут),
а запросы отвечают `404`.

Владелец задания — ключ, которым оно создано. Чужой ключ видит `404`, даже зная `id`.

## 5. Что важно знать потребителю

- **Координаты** — в миллиметрах листа. Источник отмечен в `source.format`.
- **Уверенность и статусы.** Порог `auto` ≥ 0.85, отказ < 0.50, между ними —
  `review`. Значения выбраны по умолчанию и **не откалиброваны** на размеченной
  выборке. До калибровки проверяйте `review`, а не только `auto`.
- **DXF** разбирается детерминированно (геометрия, текст, выноски LEADER и
  MULTILEADER, цепи по геометрии). **PDF** (растровый лист) разбирается через VLM
  по тайлам: качество зависит от модели, на боевой модели не замерено.
- **Связи** строит код, не модель. Пересечение проводов без точки соединения
  не считается соединением.
- **Профиль** (`profile`) задаёт допуски, паттерны обозначений и пороги. Поле
  `vlm.model` пока не применяется: модель берётся из `DEFAULT_LLM_MODEL` воркера
  (в результате это предупреждение `vlm_model_override_ignored`).
- **XLSX** для СЭД в API не выдаётся. Выгрузка — CLI:
  `python -m prx_workers.drawing xlsx result.json --out result.xlsx`.
- Имя исходного файла не хранится, в результате его нет.

## 6. Проверка вручную

```bash
curl -sS -H "Authorization: Bearer $KEY" -H "Idempotency-Key: test-1" \
  -F file=@sheet.dxf -F kind=assembly https://portal.example/api/v1/drawing-reads
curl -sS -H "Authorization: Bearer $KEY" https://portal.example/api/v1/drawing-reads/42
curl -sS -H "Authorization: Bearer $KEY" https://portal.example/api/v1/drawing-reads/42/result
```

Для ИС-интеграции проверяйте результат схемой `drawing-result.v1` перед
использованием: `python3 -m prx_workers.drawing validate result.json`.
