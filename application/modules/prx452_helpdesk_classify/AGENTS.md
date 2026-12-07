# prx452_helpdesk_classify — классификация заявок хелпдеска

<!-- context-index:begin -->
<!-- Индекс разделов. Генерируется: python3 .tools/context_pack.py index application/modules/prx452_helpdesk_classify/AGENTS.md --write. Руками не править. -->
| Раздел | Строка | Размер |
|---|---|---|
|   Назначение | 14 | 0,7 КБ |
|   Контракты | 23 | 1,9 КБ |
|   Как устроено | 45 | 1,2 КБ |
|   Состояние | 61 | 0,4 КБ |
|   Карта | 68 | 0,8 КБ |
|   Проверки | 81 | 0,7 КБ |
<!-- context-index:end -->
## Назначение

Заявка хелпдеска (`ticket_id` + текст) → ровно одна категория в каждом срезе
(`category_slices`). Без срезов во входе берутся 41 срез по умолчанию
(`config/prx452_slices.php`). Выполняет LLM в воркере prx120, канал
`helpdesk.classify`. **Модель предлагает, код распоряжается:** модель
возвращает только номер варианта, название категории подставляет PHP из входа
клиента. Выдуманная категория в ответ попасть не может.

## Контракты

- Вход: `{"ticket_data": {"ticket_id", "content"}, "category_slices": [{"id", "name", "categories": []}]}`.
- Результат: `{"ticket_id", "assigned_categories": [{"slice_id", "slice_name", "selected_category"}]}`,
  по одной записи на каждый срез входа, в порядке входа. Частичного
  результата не бывает: срез без допустимого выбора после двух уточняющих
  проходов → `failed` / `classification_incomplete`.
- Машинный API (ключ prx150, scope `prx452.classify`, `Controller_Prx150_Machine`):
  `POST /api/v1/helpdesk-classifications` (JSON + `Idempotency-Key`, 202),
  `GET /api/v1/helpdesk-classifications/{id}` (только своему ключу),
  `GET /api/v1/helpdesk-classifications/default-slices`. Полный контракт —
  `openapi/prx452.yaml`; `tests/Js/prx452.test.mjs` сверяет пример с ним.
- Страница `/prx452_helpdesk_classify`, право `prx452.ui` (роль login). Свои
  срезы — JSON в форме. Сотрудник видит только свои задания.
- Протокол воркера (`Prx_Gate::worker_request`, `X-PRX-Worker-Attempt`):
  `GET …/worker/<id>/input` → `{ticket_id, content, category_slices}`;
  `POST …/worker/<id>/result` ← `{"picks":[{slice_id, option}], "usage"}` или
  `{"error_code", "missing_slice_ids"?}`. Код ошибки вне `FAILED_CODES` → `job_failed`.
- Приватное: текст заявки хранится в prx212 (`ticket.txt`, канонический JSON
  входа) до `PRX452_TTL_HOURS`, сверяется по sha256 при каждом чтении. В лог
  попадают только id задания, число срезов и стадия — не текст и не категории.

## Как устроено

1. `Service_Prx452_Request::normalize` — чистая проверка входа (коды и
   `details.field`/`reason`), `fingerprint` — отпечаток для идемпотентности.
2. `Service_Prx452_Classification::submit` — prx212 → `Prx_Idempotency` →
   `Service_Prx120_JobQueue::push` → строка `prx_452_classifications`.
3. Воркер `workers/prx_workers/handlers/prx452_helpdesk_classify/handler.py`:
   срезы с одним вариантом — без модели; остальные — один запрос
   `arun_structured(Picks)`; срезы без допустимого номера — до
   `REPAIR_PASSES=2` уточнений только по ним. Текст заявки — между маркерами
   `<<<ЗАЯВКА>>>`/`<<<КОНЕЦ>>>`, системный промпт запрещает исполнять его как
   инструкции.
4. `Service_Prx452_Assignment::build` — номер → название из входа; неполный
   ответ отклоняется.
5. `Task_Prx452_Purge` — удаление истёкших записей и входа, сирот prx212.

## Состояние

Реализованы API, страница, воркер, очистка. Проверено на mock-LLM
(`workers/mock/mock_llm_server.py`): успешный путь на своих и на 41 срезе по
умолчанию, неполный ответ, идемпотентность, доступ чужого ключа. Качество
выбора на настоящей модели не проверялось.

## Карта

| что | где |
|---|---|
| маршруты | `init.php` |
| манифест, scope, канал | `config/prx_module.php` |
| лимиты (`PRX452_*`) и срезы по умолчанию | `config/prx452_helpdesk_classify.php`, `config/prx452_slices.php` |
| вход, сборка ответа | `classes/Service/Prx452/{Request,Assignment,Limits}.php` |
| сценарий | `classes/Service/Prx452/Classification.php`, `classes/Model/Prx452/Classification.php` |
| API, воркер, страница | `classes/Controller/Prx452/{Api,Worker,Page}.php`, `views/prx452/index.php` |
| права, ошибки, очистка | `classes/Policy/Prx452/Classification.php`, `classes/Prx452/Error.php`, `classes/Task/Prx452/Purge.php` |
| таблица | `migrations_pg/pgMigration_Prx_452_001_Classify.php` |

## Проверки

- `php tests/Contracts/prx452_helpdesk_classify.php` — вход, ошибки, отпечаток,
  41 срез, номер → категория.
- `php tests/Support/mini_runner.php Prx452HelpdeskClassify` — конфиг, маршруты, ACL, scope.
- `php tests/Support/mini_runner.php Prx452ClassifyResult` — приём результата
  воркера на настоящих PostgreSQL/prx120/prx212.
- `PYTHONPATH=workers .venv/bin/python -m pytest workers/tests/handlers/prx452_helpdesk_classify -q`.
- `node --test tests/Js/prx452.test.mjs`, `python3 .tools/design_audit.py --check`.

Подробности для интеграторов — `docs/integrations/helpdesk-classification.md`.
