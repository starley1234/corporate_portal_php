# prx304_learning — обучение и генерация тестов

Модуль даёт сотруднику рабочую страницу `/prx304_learning` и машинный API для
создания черновиков тестов из исходного текста, PDF (включая сканы) и DOCX.
Это не LMS: публикация, назначение тестов и прохождение сотрудниками остаются
за интегрирующей системой.

<!-- context-index:begin -->
<!-- Индекс разделов. Генерируется: python3 .tools/context_pack.py index application/modules/prx304_learning/AGENTS.md --write. Руками не править. -->
| Раздел | Строка | Размер |
|---|---|---|
|   Контракт | 15 | 1,4 КБ |
|   Карта | 24 | 0,4 КБ |
<!-- context-index:end -->
## Контракт

- `POST /api/v1/learning-question-sets` с `application/json` `{source_text, question_count?, difficulty?}` или `multipart/form-data` (`file`, `question_count`, `difficulty`) возвращает `202 {job_id,status,status_url}`.
- `GET /api/v1/learning-question-sets/{job_id}` возвращает статус и по завершении результат `{questions:[{question,options,correct_option,answer,explanation}]}`.
- Машинный ключ prx150 со scope `prx304.generate`. Один ключ видит только свои jobs.
- Сырой документ хранится приватно в prx212, не в очереди, таблице и логах; после успешной обработки удаляется. Источники/результаты истекают через 24 часа.
- Канал `learning.questions.generate` исполняется в Python-воркере. PDF пользуется общим OCR prx395; текстовый DOCX разбирается локально. `OCR_PROVIDER` и его параметры задаются на стороне worker.
- LLM формирует draft, который нужно проверить человеком до публикации. Валидатор отклоняет неполные/некорректные вопросы и недопустимые индексы ответов.

## Карта

`Service_Prx304_QuestionSet` — постановка/статус/worker callback; Model — запросы к `prx_304_question_sets`; `Controller_Prx304_Api` — внешний API; `Controller_Prx304_Worker` — закрытый callback; обработчик находится в `workers/prx_workers/handlers/prx304_learning/handler.py`.
