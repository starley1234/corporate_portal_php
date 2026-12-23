# AGENTS.md — prx407_project_plan

> Памятка агенту. Правила платформы — в корневом AGENTS.md; здесь — только
> специфика модуля. Устройство и модель данных — [README.md](README.md).

## Назначение
Документы проекта → план по формам «ЭП, ТП, РКД» и «Испытания»: страница, JSON
`plan/v1`, XLSX. Участие человека минимальное: конвейер идёт до черновика сам.

## Состояние работ
- Готовность: пилот (`beta`). Все этапы, UI, API и экспорт работают.
- Проверено только на имитации модели. Качество на реальной Qwen и реальных
  документах не измерено: нужны golden-документы заказчика и прогон на стенде.

## Файлы
| Файл | Роль |
|---|---|
| `classes/Service/Prx407/Pipeline.php` | этапы, приём результатов воркера, повтор, уборка |
| `classes/Service/Prx407/Answers.php` | проверка ответа модели по строке |
| `classes/Service/Prx407/{Facts,Dossier,Search}.php` | факты и конфликты, досье, подбор фрагментов |
| `classes/Service/Prx407/{Plan,Calculator}.php` | `plan/v1`, правки, версии; итоги |
| `classes/Prx407/{Decimal,Units,Text,Workbook}.php` | арифметика, единицы, цитаты и чанки, XLSX |
| `workers/prx_workers/handlers/prx407_project_plan/` | чтение документов, промпты, вызов модели |
| `seed/rules.json` | решения по дефектам шаблона; менять только здесь |
| `seed/build_template.py`, `seed/build_export.py` | собирают `template.json` и `export.json`; `--check` сверяет |
| `schema/plan-v1.schema.json` | контракт JSON |

## Правила, которые нельзя нарушать
1. Рантайм не читает `initial_data/plan_project_template.xlsx`: только таблицы и `export.json`.
2. Нет данных — `null` и причина, не ноль.
3. Модель извлекает и сопоставляет. Единицы, суммы, применимость и цитаты проверяет код.
4. Строка адресуется `key`, а не номером: номера 5.1.x повторяются.
5. Содержимое документов не попадает в журнал, очередь и RAG `prx560`.
6. Модель — только `LOCAL_API_URL`. `LlmClient.chat_with_usage` не использовать: он
   может переключиться на внешнего провайдера.
7. Меняете промпт или схему ответа — поднимите `PROMPT_VERSION` в `prompts.py` и
   `Service_Prx407_Pipeline`: иначе кэш отдаст старые ответы. Тест сверяет их.
8. Ручные решения (`source = manual`) воркер и пересборка не перезаписывают.
9. Меняете `rules.json` — пересоберите оба файла seed. Применённую миграцию не правьте:
   новая версия шаблона — новый `template_id` и новая миграция.

## Грабли
- `Location` в ответе API Kohana превращает 202 в 302: адрес отдаётся в `status_url`.
- `max_tokens` передаётся через `extra_body`: LangChain переименовывает его в
  `max_completion_tokens`, а локальные серверы понимают не все.
- Живой воркер на той же БД забирает задачи дымового теста: остановите его.
- Чужое число рядом с нашим («90 тыс. руб.» абзацем выше) — не шапка таблицы:
  см. `Prx407_Units::labels()`.

## Как тестировать
- `php tests/Contracts/prx407_calculator.php`, `php tests/Contracts/prx407_evidence.php` — без БД.
- `bash bin/test` — `Prx407ProjectPlanTest`: конвейер на PostgreSQL по кейсам
  `tests/Golden/prx407/*.json` (абзацы документа + ответы модели → ожидаемый план).
- `PYTHONPATH=workers python3 -m pytest workers/tests/handlers/prx407_project_plan -q`
- `python3 application/modules/prx407_project_plan/seed/build_template.py --check`, то же для `build_export.py`.
