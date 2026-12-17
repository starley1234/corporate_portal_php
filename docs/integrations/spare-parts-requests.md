# PRX406: разбор входящих в организацию писем на составные сущности

`prx406_spare_parts` принимает текст входящего в организацию письма, ставит
задачу в очередь `spare-parts.parse` и возвращает составные сущности в виде
структурированного JSON, проверенного по активной JSON Schema. Разбор —
подсказка для сотрудника: он **не создаёт документы** и не меняет внешние
реестры автоматически. Исторические идентификаторы (`prx406_spare_parts`,
`/api/v1/spare-parts-requests`, канал `spare-parts.parse`) и базовая seed-схема
v1 (`SparePartsLetter`) сохранены для совместимости; рабочий промпт и схему
администратор настраивает на `/prx406_spare_parts/settings`.

Внешнему клиенту нужен ключ prx150 со scope `prx406.parse`. Задания и результаты
видит только создавший ключ; в UI сотрудник видит только свои задания.

## Запросить разбор

```bash
curl --fail-with-body -X POST https://portal.example/api/v1/spare-parts-requests \
  -H "Authorization: Bearer $PRX_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: spare-part-mail-2026-001" \
  -d '{"text":"Добрый день. Просим поставить 2 подшипника 6205 для насоса НЦ-50. Срок — до 15 января."}'
```

Успех: `202 Accepted`.

```json
{"job_id": 347, "status": "queued", "status_url": "/api/v1/spare-parts-requests/347"}
```

- `text` — строка UTF-8, после удаления управляющих символов и trim —
  `PRX406_MAX_CONTENT_CHARS` (100 000) символов; пустой текст отвергается.
- Тело запроса — не более `PRX406_MAX_REQUEST_BYTES` (512 КиБ).
- `Idempotency-Key` обязателен: 1–128 символов из `[A-Za-z0-9._:-]`.
  Повтор с тем же нормализованным текстом и той же версией профиля возвращает
  исходный `job_id`; другое тело/версия — `409 idempotency_conflict`.
- Задание закрепляет неизменяемую версию промпта и схемы, активную на момент
  создания. Изменение профиля не меняет уже поставленные задачи.

## Проверить результат

```bash
curl --fail-with-body -H "Authorization: Bearer $PRX_API_KEY" \
  https://portal.example/api/v1/spare-parts-requests/347
```

Пока задача выполняется:

```json
{"job_id":347,"status":"running","attempt":1,"profile_version":1,"result":null,"expires_at":"2026-12-17T12:00:00+00:00"}
```

Завершённый ответ имеет форму:

```json
{
  "job_id": 347,
  "status": "succeeded",
  "attempt": 1,
  "profile_version": 1,
  "result": {
    "requester": {"organization": null, "contact_person": null, "email": null, "phone": null},
    "subject": null,
    "items": [{
      "part_name": "Подшипник",
      "part_number": "6205",
      "manufacturer": null,
      "equipment": "насос НЦ-50",
      "quantity": 2,
      "unit": null,
      "details": null,
      "source_quote": "2 подшипника 6205 для насоса НЦ-50"
    }],
    "requested_delivery_date": "до 15 января",
    "clarifications": []
  },
  "expires_at": "2026-12-17T12:00:00+00:00"
}
```

`status`: `queued` → `running` → `succeeded` | `failed` | `canceled`.
При `failed` или `canceled` `result` равен `null`, а `error.code` содержит
стабильный код. Полный список ошибок и схемы — `openapi/prx406.yaml`.
Чужой, неизвестный или истёкший job ID возвращает одинаковый `404 not_found`.

По умолчанию письмо и результат хранятся 24 часа (`PRX406_TTL_HOURS`, диапазон
1–168). После TTL `prx406:purge` удаляет приватный объект из prx212 и запись
задания; активные queue jobs purge не удаляет.

## Seed-контракт

Начальный prompt просит извлекать только явно указанные факты, не додумывать
номера/единицы/количество и возвращать `null` для неизвестных значений.
Каждая позиция включает `source_quote` — короткое основание из письма.
Пустой `items` допустим; неоднозначности перечисляются в `clarifications`.

Корневой JSON object `SparePartsLetter` закрыт (`additionalProperties:false`):

| Поле | Тип |
|---|---|
| `requester` | объект с `organization`, `contact_person`, `email`, `phone`, все `string|null` |
| `subject` | `string|null` |
| `items` | массив до 100 позиций |
| `items[].part_name` | строка |
| `items[].part_number`, `manufacturer`, `equipment`, `unit`, `details`, `source_quote` | `string|null` |
| `items[].quantity` | `number|null`, минимум 0 |
| `requested_delivery_date` | `string|null`, без нормализации/догадки |
| `clarifications` | массив строк до 30 |

Полная версия схемы находится в `application/modules/prx406_spare_parts/config/prx406_profile.php`.

## Администрирование профиля

Страница `/prx406_spare_parts/settings` доступна только admin (`prx406.admin`):
можно править prompt и JSON Schema, смотреть историю и открыть старый snapshot
для сравнения/повторного сохранения. POST защищён CSRF. Перед сохранением
проверяются размер, UTF-8, глубина, число узлов/свойств и типы ключевых слов.
Разрешён только встроенный поднабор JSON Schema: `type`, `properties`,
`required`, `items`, `additionalProperties`, скалярные `enum` и `const`, числовые и
ограничения длины/массива, `uniqueItems`. `$ref`, сетевые ресурсы, regex,
форматы и композиционные ключевые слова запрещены. PHP повторно валидирует
каждый результат до его записи и выдачи.

Сохранение добавляет новую append-only строку `prx_406_profiles`: версия,
prompt, JSON Schema, SHA-256, `actor_id`, timestamp. PostgreSQL trigger
запрещает изменение/удаление строки; SHA-256 проверяется при чтении. Даже
возврат к старому prompt/schema создаёт новую версию и запись аудита.
Обычные логи содержат только ID задания/версии, длину текста, стадию и тип
ошибки — не письмо, prompt или JSON-ответ.

## Worker и установка

1. Модуль PRX406 зарегистрирован как ID 406 в манифесте, `application/config/modules.php`,
   ACL, каталоге плана портала и реестре worker handlers.
2. Примените PostgreSQL-миграцию `pgMigration_Prx_406_001_SpareParts`.
3. Настройте PHP `WORKER_API_TOKEN`, а worker — тот же токен, адрес сайта
   (`APP_URL`/`PRX120_API_BASE`) и общую LLM-конфигурацию платформы
   (`LOCAL_API_URL`, `LOCAL_API_KEY`, `DEFAULT_LLM_MODEL`). При необходимости
   можно задать `PRX406_SPARE_PARTS_API_BASE`.
4. Включите канал `spare-parts.parse` в worker deployment и регулярно запускайте
   `bin/console prx406:purge` (манифест: каждые 10 минут).
5. Доступные лимиты описаны в `.env.example`; prompt/schema версии редактируются
   только через страницу настроек, не через env.

Проверки без внешнего LLM: `php tests/Contracts/prx406_spare_parts.php`,
`PYTHONPATH=workers python3 -m pytest workers/tests/handlers/prx406_spare_parts -q`,
`python3 .tools/manifest_check.py`, `python3 .tools/portal_check.py`,
`python3 .tools/route_registry.py`.
