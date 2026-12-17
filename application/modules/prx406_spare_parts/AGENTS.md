# prx406_spare_parts — разбор входящих в организацию писем на составные сущности

## Состояние

- Готовность: **бета** (`status => 'beta'`), требуется миграция
  `pgMigration_Prx_406_001_SpareParts` (`bin/console db:migrate`) и настроенный
  воркер канала `spare-parts.parse`.
- 17.12.2026: уточнено описание сервиса; улучшена обработка и диагностика сбоев
  сохранения/загрузки профиля (отдельный код `migrations_required` при отсутствии
  `prx_406_profiles`, изоляция post-commit `Event::publish`/логирования, вынос
  `HTTP::redirect` из `try/catch`, валидация `\u0000` и `INF`/`NAN` в JSON Schema,
  удалена дублирующая проверка `Security::check`, добавлен `Controller_Prx406_Worker`
  в `controller_base_allowlist.php`, заменены отсутствующие в сборке Tailwind-классы).

## Назначение

Отдельный модуль (не расширение prx397/prx452): входящее в организацию письмо →
асинхронный разбор в worker `spare-parts.parse` → составные сущности в формате
JSON, прошедшем серверную проверку по JSON Schema. Не создаёт документы и не
меняет внешние реестры автоматически. Исторические идентификаторы (slug
`prx406_spare_parts`, URL `/api/v1/spare-parts-requests`, канал
`spare-parts.parse`, базовая seed-схема v1 `SparePartsLetter`) сохранены для
совместимости.

## Контракт

- Машинный API: `POST /api/v1/spare-parts-requests` с `{"text":"…"}` и
  `Idempotency-Key` → `202 {job_id,status,status_url}`; `GET …/{job_id}` — статус
  и результат. Scope `prx406.parse`; задания принадлежат создавшему ключу.
- UI: `/prx406_spare_parts`, сессионный владелец видит только свои задания.
  Администратор меняет промпт/схему на `/prx406_spare_parts/settings`.
- Worker API: `GET /prx406_spare_parts/worker/{id}/input` и
  `POST …/{id}/result`, только `X-Worker-Token` + `X-PRX-Worker-Attempt`.
- Письмо хранится в приватном prx212; в очереди payload пустой. Текст и
  результат удаляются по TTL. Логи содержат только job/profile IDs, стадию,
  длину текста, тип исключения, классифицированную причину (`reason`), код и
  `файл:строка` — не SQL, письмо, prompt или JSON-ответ.
- Профиль неизменяемый: каждая версия хранит prompt, schema, SHA-256,
  actor_id и время. PostgreSQL trigger запрещает UPDATE/DELETE. Задание
  ссылается на снимок, активный во время submit.

## Канонический prompt и JSON Schema

Базовая версия 1 определена в `config/prx406_profile.php` и засевается
миграцией. Prompt (администратор может редактировать его через UI):

> Извлеки из входящего письма только явно указанные сведения о запросе запасных частей. Для каждой позиции сохрани наименование, артикул/номер, изготовителя, оборудование, количество, единицу измерения и существенные характеристики. Если поле не указано или его нельзя определить однозначно — верни null; не исправляй и не угадывай номера, даты, единицы или количество. В source_quote приведи короткий фрагмент письма, подтверждающий именно эту позицию. Если позиций нет или письмо неоднозначно, верни пустой items и перечисли конкретные вопросы в clarifications. Не создавай заказ, не выбирай поставщика и не делай выводов о наличии/цене.

Корневой объект `SparePartsLetter` закрыт (`additionalProperties: false`) и
содержит обязательные поля:

| Поле | Форма | Значение |
|---|---|---|
| `requester` | object | `organization`, `contact_person`, `email`, `phone`; каждое `string|null` |
| `subject` | `string|null` | тема/краткое название запроса |
| `items` | array, максимум 100 | позиции запасных частей |
| `items[].part_name` | string | наименование |
| `items[].part_number` | `string|null` | артикул/каталожный номер без исправлений |
| `items[].manufacturer` | `string|null` | изготовитель |
| `items[].equipment` | `string|null` | модель/узел оборудования |
| `items[].quantity` | `number|null`, минимум 0 | количество, без конвертации единиц |
| `items[].unit` | `string|null` | единица как в письме |
| `items[].details` | `string|null` | существенные характеристики |
| `items[].source_quote` | `string|null` | короткая цитата-основание |
| `requested_delivery_date` | `string|null` | срок как указан, без догадки |
| `clarifications` | array of string, максимум 30 | вопросы для уточнения |

Точные ключи, обязательность и типы смотрите в полном JSON в
`config/prx406_profile.php`. UI принимает безопасный поднабор JSON Schema:
`type`, `properties`, `required`, `items`, `additionalProperties`, скалярные
`enum` и `const`, числовые ограничения, длины/размеры массивов и `uniqueItems`. Не разрешены `$ref`, внешние ресурсы, `pattern`/regex и композиционные
ключевые слова. Есть пределы размера, глубины, узлов и свойств. Сохранение
проверяет схему; PHP повторно валидирует каждый результат перед выдачей.

## Карта

| Что | Где |
|---|---|
| маршруты и ACL entry points | `init.php`, `config/prx_module.php`, `application/config/acl.php` |
| базовый prompt/schema | `config/prx406_profile.php` |
| request/profile/schema | `classes/Service/Prx406/{Request,Profile,Schema,Limits}.php` |
| submit/status/lease/TTL | `classes/Service/Prx406/Extraction.php` |
| модели | `classes/Model/Prx406/{Extraction,Profile}.php` |
| UI/API/worker | `classes/Controller/Prx406/{Page,Api,Worker}.php`, `views/prx406/` |
| миграция и профили | `migrations_pg/pgMigration_Prx_406_001_SpareParts.php` |
| Python handler | `workers/prx_workers/handlers/prx406_spare_parts/handler.py` |
| внешний контракт | `docs/integrations/spare-parts-requests.md`, `openapi/prx406.yaml` |

## Проверки

- `php tests/Contracts/prx406_spare_parts.php` — schema/request/access без БД.
- `PYTHONPATH=workers .venv/bin/python -m pytest workers/tests/handlers/prx406_spare_parts -q`.
- `python3 .tools/manifest_check.py`, `python3 .tools/portal_check.py`,
  `python3 .tools/route_registry.py`.
- Runtime: применить миграцию, настроить `WORKER_API_TOKEN`, `LOCAL_API_URL`,
  `DEFAULT_LLM_MODEL`; тестировать на mock LLM и не включать реальный email в логи.
