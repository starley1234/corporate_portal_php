# Классификация заявок хелпдеска: API

`prx452_helpdesk_classify` определяет для заявки хелпдеска ровно одну категорию
в каждом срезе. Работа асинхронная: клиент ставит задание, затем опрашивает
статус. Потребителю нужен ключ `prx150` со scope `prx452.classify` (выдаёт
администратор в `/prx150_api_hub`). Сотрудники проверяют заявки вручную на
странице `/prx452_helpdesk_classify`.

**Только варианты из входа.** Модель возвращает номер варианта, название
категории подставляет портал из присланного списка. Если модель не может
выбрать допустимый вариант для какого-то среза (после двух уточняющих
проходов), задание завершается `failed` с кодом `classification_incomplete`.
Частичного результата и «пустых» категорий не бывает.

## 1. Поставить заявку

```bash
curl --fail-with-body -X POST https://portal.example/api/v1/helpdesk-classifications \
  -H "Authorization: Bearer $PRX_API_KEY" -H "Content-Type: application/json" \
  -H "Idempotency-Key: ticket-1001-v1" \
  -d '{"ticket_data":{"ticket_id":1001,"content":"Не запускается 1С ERP на складе, ошибка лицензии с утра."},
       "category_slices":[
         {"id":6,"name":"Тип запроса по смыслу","categories":["Настройка ПО","Конфигурация системы","Поддержка"]},
         {"id":30,"name":"Тип ПО/системы","categories":["1C ERP","CRM-система","Helpdesk"]}]}'
# 202 {"job_id":347,"status":"queued","status_url":"/api/v1/helpdesk-classifications/347"}
```

| Поле | Значение |
|---|---|
| `ticket_data.ticket_id` | целое ≥ 0 или строка из цифр без ведущих нулей (`"1002"`) |
| `ticket_data.content` | текст заявки до `PRX452_MAX_CONTENT_CHARS` (20 000) символов; длиннее — 413, без усечения |
| `category_slices` | необязательно; нет или `null` — 41 срез по умолчанию (`GET …/default-slices`) |
| `category_slices[].id` | целое ≥ 0, уникально в запросе |
| `category_slices[].categories` | 1–50 уникальных непустых строк до 200 символов; срез из одного варианта заполняется без модели |

`Idempotency-Key` обязателен: тот же ключ и то же содержание — тот же
`job_id`; тот же ключ с другим содержанием — 409 `idempotency_conflict`.

## 2. Получить результат

```bash
curl --fail-with-body -H "Authorization: Bearer $PRX_API_KEY" \
  https://portal.example/api/v1/helpdesk-classifications/347
```

Ответ (реальный, локальный стенд с mock-LLM):

```json
{"job_id":347,"status":"succeeded","attempt":1,"ticket_id":1001,"slices_count":3,
 "result":{"ticket_id":1001,"assigned_categories":[
   {"slice_id":6,"slice_name":"Тип запроса по смыслу","selected_category":"Настройка ПО"},
   {"slice_id":30,"slice_name":"Тип ПО/системы","selected_category":"1C ERP"},
   {"slice_id":99,"slice_name":"Один вариант","selected_category":"Единственный"}]},
 "expires_at":"2026-12-08T07:20:22+00:00"}
```

- `status`: `queued` → `running` → `succeeded` | `failed` | `canceled`.
  Опрашивайте раз в 1–2 с.
- `result` — ровно контракт `{ticket_id, assigned_categories[]}`, одна запись
  на срез, в порядке входа; до `succeeded` — `null`.
- При `failed` есть `error.code`: `classification_incomplete`, `llm_unavailable`
  (повторы исчерпаны), `llm_config`, `worker_lost`, `job_timeout`, `job_failed` и др.
- Задание и текст заявки хранятся `PRX452_TTL_HOURS` (24 ч), затем удаляются;
  после этого — 404. Чужое задание (другой ключ) — тоже 404.

## 3. Ошибки запроса

| HTTP | `error.code` |
|---|---|
| 400 | `invalid_json`, `invalid_idempotency_key`, `ticket_data_required`, `invalid_ticket_id`, `content_required`, `invalid_encoding`, `invalid_category_slices` (`details.field` вида `category_slices[2].categories[1]`, `details.reason`), `too_many_slices`, `too_many_categories` |
| 401 / 403 | `unauthorized`; `forbidden` (`details.required_scope`), `key_revoked`, `key_expired` |
| 405 | `method_not_allowed` (заголовок `Allow`) |
| 409 | `idempotency_conflict`, `idempotency_key_expired` |
| 413 | `content_too_large` (`details.max_chars`), `request_too_large` |
| 415 | `json_required` |
| 429 | `rate_limited` (`Retry-After`), `budget_exceeded` |
| 503 | `worker_not_configured`, `storage_unavailable` |

Полный контракт — `openapi/prx452.yaml`.

## 4. Подключение

1. Миграция: `bin/console db:migrate` (таблица `prx_452_classifications`).
2. Воркер prx120 с каналом `helpdesk.classify` и общей моделью платформы
   (`LOCAL_API_URL`, `LOCAL_API_KEY`, `DEFAULT_LLM_MODEL`); сайт — `WORKER_API_TOKEN`.
3. Расписание: `bin/console prx452:purge` раз в 10 минут (манифест модуля).
4. Лимиты — `PRX452_*` в `.env` (см. `.env.example`).

Текст заявки и выбранные категории не пишутся ни в лог сайта, ни в лог
воркера, ни в журнал `prx150`: только id задания, число срезов и стадия.
