# prx101_architecture — документация архитектуры

`/prx101_architecture/guide` — памятка программиста (view `101/guide.php`): философия, путь запроса,
анатомия модуля, правила именования, проверки перед коммитом, «что дальше». Меняется
вместе с AGENTS.md / MODULE_GUIDE / DESIGN-SYSTEM: страница — карта, не источник истины.

<!-- context-index:begin -->
<!-- Индекс разделов. Генерируется: python3 .tools/context_pack.py index application/modules/prx101_architecture/AGENTS.md --write. Руками не править. -->
| Раздел | Строка | Размер |
|---|---|---|
|   Правила | 23 | 1,1 КБ |
|   Проверки | 35 | 0,1 КБ |
|   Состояние | 42 | 0,9 КБ |
<!-- context-index:end -->
Модуль не хранит данные и не имеет миграций. Он отдаёт собранную страницу:

- `docs/architecture/model/**/*.yaml` — источник истины;
- `make architecture` — проверка модели и сборка;
- `docs/architecture/dist/architecture.html` и `.json` — результат, коммитится;
- `/architecture` — HTML после входа (`prx101.view`);
- `/architecture/data.json` — JSON для агентов и скриптов.

## Правила

1. Не править `docs/architecture/dist/*` руками — перезапишется сборкой.
2. После изменения YAML: `make architecture` (это же делает `check --strict`).
3. Новый узел схемы должен иметь `id` и, если это компонент, запись в
   `docs/architecture/model/entities.yaml`; описание по клику — в `components.yaml`.
4. Страница доступна только авторизованным: не добавлять её в публичные маршруты.
5. Если сборки нет, страница показывает команду `make architecture`, а не 500.
6. Документные вкладки 07–09 описывают одну цепочку: распознавание текста →
   структура → проверка человеком. Меняете контракт `prx395`–`prx407`,
   `prx447` или `prx450` — обновите соответствующую вкладку и `components.yaml`.

## Проверки

```bash
make architecture
node .tools/architecture/scripts/arch.mjs check --dir docs/architecture --strict
```

## Состояние

- Готово: модель `docs/architecture/model`, сборка `make architecture`, страница
  `/prx101_architecture`, JSON `/architecture/data.json`, право `prx101.view`.
- 25.12.2026 актуализированы документные вкладки: `07` — распознавание
  (`prx395`, `prx396`, `prx450`), `08` — оцифровка спецификаций (`prx400`,
  стенд `prx447`), `09` — структурный разбор (`prx397`, `prx398`, `prx399`,
  `prx406`, `prx407`, `prx451`, `prx304`). Обновлены карта модулей, реестр
  сущностей, описания компонентов, эксплуатация и ADR-004.
- Собранные `docs/architecture/dist/*` коммитятся; Node на production не нужен.
- Открытых пунктов нет. При изменении YAML проверить `make architecture`.
