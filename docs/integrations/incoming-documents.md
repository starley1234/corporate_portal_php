# PRX391: read-only API реестра входящих

API предназначен для интеграций, которым нужен allowlist карточки входящего
документа. Он **только читает**; изменение карточек, вложений, истории и исходных
писем через machine API не выполняется. Требуются ключ prx150 и базовый scope
`prx391.read`.

## Запросы

```bash
# список
curl --fail-with-body -H "Authorization: Bearer $PRX_API_KEY" \
  'https://portal.example/api/v1/incoming-documents?status=in_work&page=1&per_page=40'

# одна карточка
curl --fail-with-body -H "Authorization: Bearer $PRX_API_KEY" \
  https://portal.example/api/v1/incoming-documents/347
```

Оба маршрута принимают только GET. Список принимает `q` (до 100 символов),
`status`, `type` (код типа), `page` (1–100000) и `per_page` (1–100, по умолчанию
40). Поиск параметризован; неизвестный фильтр возвращает `400 invalid_filter`.
Архив (`status=archived`) в API не выдаётся.

Базовая проекция содержит `id`, `reg_no`, `subject`, `type_code`, `type_title`,
`correspondent_name`, `received_at`, `deadline_at`, `deadline_source`, `status`,
`priority`, `sensitivity`, `risk_level`, `updated_at`. Она не содержит исходный
текст, `file_id`, вложения, историю, события полей, `deadline_quote`, email/ИНН
отправителя, сводку или сумму.

```json
{
  "items": [{
    "id": 347,
    "reg_no": "ВХ-2026-00123",
    "subject": "Поставка запасных частей",
    "type_code": "letter",
    "type_title": "Письмо / обращение",
    "correspondent_name": "ООО Пример",
    "received_at": "2026-12-16T10:00:00+00:00",
    "deadline_at": null,
    "deadline_source": null,
    "status": "in_work",
    "priority": "normal",
    "sensitivity": "internal",
    "risk_level": null,
    "updated_at": "2026-12-16 10:15:00"
  }],
  "page": 1,
  "per_page": 40,
  "total": 1,
  "pages": 1
}
```

Карточка по ID возвращает тот же allowlist-представленный объект. Чужая
организация, архивный/неизвестный ID одинаково выглядят как `404 not_found`.

## Scopes, организация и гриф

Scopes выдаются отдельно администратором в prx150; `prx391.read` обязателен.

| Scope | Что разрешает |
|---|---|
| `prx391.read` | базовая проекция `public|internal` в организации ключа |
| `prx391.read_all` | без `organization_id` у ключа — чтение всех организаций и legacy-записей без tenant |
| `prx391.read_sensitive` | дополнительно грифы `personal|commercial` и поля ниже |

`read_all` и `read_sensitive` независимы. Глобальный доступ без организации
требует одновременно `prx391.read` и `prx391.read_all`; ключ без организации и
без `read_all` получает `403 organization_required`. Ключ, привязанный к
организации, остаётся в ней даже при случайно выданном `read_all`. Глобальный
ключ без `read_sensitive` видит только `public|internal`. Неизвестное значение
грифа закрыто fail-closed.

`read_sensitive` добавляет: `correspondent_inn`, `correspondent_email`,
`sender_name`, `sender_email`, `sender_inn`, `outbound_no`, `outbound_date`,
`contract_no`, `amount` (строка decimal), `currency`, `deadline_hint_days`,
`deadline_hint_unit`, `summary`, `assignee_id`, `assignee_role`, `department`.
Даже с этим scope API не отдаёт текст письма, file IDs, вложения, историю или
`deadline_quote`.

Machine API не использует роли/ACL сотрудника; он требует только prx150 scopes
и организацию ключа. Сотрудники остаются под `Policy_Prx391_Document` и actor
ACL; юрист/руководитель могут видеть защищённые грифы через свою UI-политику,
не получая автоматически права внешнего ключа.

## Откуда берётся `organization_id`

`prx_390_messages` теперь имеет nullable `organization_id`; `register_from_message()`
копирует его в `prx_391_documents.organization_id` только из доверенного intake
конверта. Tenant не выводится из email/ИНН внешнего отправителя.

- Folder scan получает явную активную организацию из `PRX390_ORGANIZATION_ID`.
- Ручная UI-загрузка берёт организацию authenticated actor; если её нет, может
  использовать явный `PRX390_ORGANIZATION_ID`.
- Без привязки запись остаётся `NULL`: обычный org-key её не видит. Старые
  документы не backfill-ятся предположениями.

Дедупликация PDF также scoped: один и тот же SHA-256 в двух организациях
создаёт два конверта; старые NULL-записи используют отдельную группу. Migration
`pgMigration_Prx_390_002_MessageOrganization` добавляет поле и индексы.

## Ошибки и лимиты

| HTTP | Код |
|---|---|
| 400 | `invalid_filter` |
| 401 | `unauthorized` |
| 403 | `forbidden`, `organization_required`, `key_revoked`, `key_expired` |
| 404 | `not_found` |
| 405 | `method_not_allowed` (`Allow: GET`) |
| 429 | `rate_limited` |
| 503 | `service_unavailable` |

Ответы не включают внутренние SQL, чужие значения и исходный текст. Полный
контракт: `openapi/prx391.yaml`.
