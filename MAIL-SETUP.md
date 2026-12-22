# Настройка чтения и обработки почты (IMAP)

Короткая инструкция для администратора. Подробности и ограничения —
[`docs/IMAP-1C.md`](docs/IMAP-1C.md), пилот двух стеков — [`docs/IMAP-PILOT.md`](docs/IMAP-PILOT.md).

## Как это работает

1. Cron запускает Python-воркер `workers/exchange` командой `python -m exchange poll`.
2. Воркер читает новые письма по IMAP (TLS 993, `BODY.PEEK`, флаг «прочитано» не меняется)
   и передаёт их в портал задачей `prx390:mail`.
3. Портал (`prx390_intake`) сохраняет оригинал и PDF в `prx212`, считает SHA-256,
   помечает проблемные письма как `review`.
4. Сервис `prx-worker` (`python -m prx_workers`) извлекает текст (`doc.normalize`),
   после чего `prx391_documents` создаёт карточку документа.
5. Опционально `python -m exchange auto` готовит подтверждённые снимки для 1С (PULL).

Письма читаются **по хрону**, а не по событию. Постоянного демона для IMAP нет.

## 1. Подготовка портала

- Примените миграции: `bin/console db:migrate`.
- Проверьте корневой `.env` портала (его читает PHP):
  - `DB_DEFAULT_HOST`, `DB_DEFAULT_PORT`, `DB_DEFAULT_NAME`, `DB_DEFAULT_USER`,
    `DB_DEFAULT_PASS`, `DB_DEFAULT_SCHEMA` — рабочая БД портала;
  - `PRX390_ORGANIZATION_ID` — ID активной организации, к которой привязываются входящие;
  - `PRX_1C_ORG` — тот же ID организации для страницы `/prx394_exchange` и команд 1С;
  - `WORKER_API_TOKEN` — токен обратных вызовов воркера (`doc.normalize` → `/prx390/api/...`);
  - при антивирусе: `PRX_CLAMAV_MODE` и `PRX_CLAMAV_ADDRESS` (для приёма файлов в `prx212`).
- Запустите сервис `prx-worker` и cron `portal:maintain` раз в минуту — без них письма
  не пройдут распознавание и не появятся в реестре.

## 2. Окружение воркера `workers/exchange`

Python-воркер **не читает `.env` сам** — переменные должны быть в окружении cron/systemd.
Создайте отдельный файл, например `/etc/prx-exchange.env` (права `600`):

```sh
PYTHONPATH=/opt/portal.toolforge.ru/workers
PRX_EXCHANGE_DSN=postgresql://prx:ПАРОЛЬ@127.0.0.1:5432/prx
PRX_MAILBOXES=[{"host":"imap.example.org","user":"office@example.org","password_env":"MAIL_PASSWORD","folder":"INBOX","org":7,"since":"01-Dec-2026"}]
MAIL_PASSWORD=секрет_почтового_ящика
```

- `PRX_EXCHANGE_DSN` — **та же БД и схема**, что в корневом `.env` портала
  (`DB_DEFAULT_*`). Можно указать libpq-сервис: `service=prx_exchange`.
  Нужна прямая сессия (не пул в transaction mode): воркер берёт advisory-lock.
  Роли нужны SELECT/INSERT/UPDATE на `prx_390_inbox`, `prx_394_outbox`, `prx_394_attempts`.
- `PRX_MAILBOXES` — JSON-массив ящиков. Поля: `host`, `user`, `org` (ID активной
  организации), `since` в формате `DD-Mon-YYYY`, опционально `port` (993) и `folder`.
  Пароль задаётся именем переменной в `password_env`. Для Exchange с OAuth вместо
  `password_env` укажите `"token_env":"MAIL_ACCESS_TOKEN"` и положите действующий токен в env.
- `PRX_1C_AUTO_INN` и `PRX_1C_AUTO_LIMIT` — только для `exchange auto`.
- `PRX_1C_URL` и `PRX_1C_TOKEN` — только для устаревшего PUSH; в режиме PULL не задавайте.

Установите зависимости: `python -m pip install -r workers/exchange/requirements.txt`.
PHP CLI и Python должны работать на одном хосте и видеть общий временный каталог.

## 3. Cron

От пользователя веб-сервера/портала, из корня проекта:

```cron
* * * * * cd /opt/portal.toolforge.ru && set -a && . /etc/prx-exchange.env && set +a && workers/.venv/bin/python -m exchange poll
* * * * * cd /opt/portal.toolforge.ru && /usr/bin/php bin/console portal:maintain >/dev/null 2>&1
```

При необходимости автопередачи в 1С добавьте строку с `python -m exchange auto`
(сначала пройдите ручную приёмку по `docs/IMAP-1C.md`).

## 4. Проверка

```sh
cd /opt/portal.toolforge.ru
set -a && . /etc/prx-exchange.env && set +a
workers/.venv/bin/python -m exchange status
workers/.venv/bin/python -m exchange poll
```

- Воркер печатает `ok`/`review` и число файлов по каждому письму.
- В интерфейсе: **`/prx390_intake`** — журнал входящих (источник `imap`, статусы
  «принят» → «текст готов» → «в реестре»); **`/prx394_exchange`** — очередь 1С и
  блок «IMAP · письма с отметкой проверки».
- `Exchange worker busy` — уже запущен другой процесс воркера, это не ошибка.
- Если `/prx390_intake` пуст, проверьте cron, логи и `exchange status`: отдельной
  страницы статуса IMAP-опроса в портале нет.
- Письма больше 20 МиБ остаются на сервере с отметкой проверки. Оригиналы EML/PDF
  хранятся в `prx212`; не удаляйте их до подтверждения выгрузки.
