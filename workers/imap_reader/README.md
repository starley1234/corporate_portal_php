# Минимальный модуль чтения IMAP

Самостоятельная библиотека на стандартной библиотеке Python 3.11+: читает новые
письма через TLS, разбирает заголовки, текст и вложения, затем передаёт объект
обработчику программиста. Не зависит от портала, PostgreSQL, очереди, ИИ или
конкретного бизнес-процесса. Рабочий код: `reader.py`; общий адаптер сохранения
в локальные JSON/файлы: `archive.py` (его используют CLI `python -m imap_reader`
и веб-интерфейс `python -m imap_reader.web`). Сравнение с портальным конвейером
`workers/exchange` и чек-лист боевого прогона: [docs/IMAP-PILOT.md](../../docs/IMAP-PILOT.md).

## Быстрый запуск

Из корня репозитория:

```sh
export PYTHONPATH=workers
export IMAP_HOST=imap.example.org
export IMAP_USER=robot@example.org
export IMAP_PASSWORD='секрет'  # предпочтительнее передать из secret manager
python -m imap_reader --output /var/lib/my-import --limit 20
```

Пароль берётся из переменной `IMAP_PASSWORD`; можно указать имя переменной через
`IMAP_PASSWORD_ENV`. Также доступны `IMAP_FOLDER` (INBOX по умолчанию) и
`IMAP_PORT` (993). Не помещайте секрет в репозиторий, конфиг или логи.

## Подключение в коде

```python
from imap_reader import ImapConfig, ImapReader

reader = ImapReader(
    ImapConfig(host="imap.example.org", username="robot@example.org",
               password_env="IMAP_PASSWORD", folder="INBOX"),
    checkpoint_db="/var/lib/my-import/imap-state.sqlite3",
)

def handle(message):
    # Сохранить письмо и вложения в целевую систему.
    # Использовать idempotency_key как уникальный ключ, чтобы безопасно пережить повтор.
    print(message.subject, message.sender_email, len(message.attachments))

reader.poll(handle, limit=50)
```

`EmailMessage` содержит `mailbox`, `uidvalidity`, `uid`, `idempotency_key`,
`message_id`, дату, отправителя, получателей, тему, текст, исходный EML и вложения.
Вложение содержит безопасное имя, MIME-тип, размер, SHA-256 и байты. Тело ограничено
100 000 символами; по умолчанию вложения до 15 MiB (до 30), письмо до 20 MiB.
Параметры меняются в `ImapConfig`.

## Надёжность и границы

- Соединение использует проверку TLS сертификата; папка выбирается в read-only.
  Получение тела — `BODY.PEEK`, поэтому флаг прочтения не меняется.
- SQLite хранит последнюю успешную UID-позицию локально. UIDVALIDITY учитывается
  при сбросе UID сервером. Checkpoint продвигается только после успешного handler.
- Доставка «как минимум один раз»: процесс может упасть после сохранения данных
  обработчиком, но до checkpoint. Поэтому handler обязан быть идемпотентным по
  `idempotency_key`. Не удаляйте письмо и не отмечайте его прочитанным из handler.
- Большое/неполное письмо вызывает ошибку и останавливает запуск, а не молча
  пропускается. Ошибка handler также оставляет UID для следующего запуска.
- `RFC822.SIZE` у части серверов приблизительный: по нему только отсеиваются
  крупные письма, с длиной скачанного тела он не сравнивается.
- Парсер не исполняет HTML, не раскрывает архивы и не сканирует антивирусом. Считайте
  письмо и вложения недоверенными: применяйте антивирус, ограничения доступа,
  срок хранения и правила обработки персональных данных в интеграционном слое.
- Пока модуль намеренно не реализует OAuth, поиск по дате, UI, классификацию,
  конвертацию в PDF, доставку в 1С или бизнес-правила. Их можно добавлять адаптерами.

Тесты без IMAP-сервера:

```sh
PYTHONPATH=workers python -m unittest workers.tests.test_imap_reader
```

## Веб-интерфейс и HTTP API

Запуск встроенного интерфейса и API:

```sh
export PYTHONPATH=workers
export IMAP_HOST=imap.example.org IMAP_USER=robot@example.org
export IMAP_PASSWORD='секрет'
export IMAP_API_TOKEN="$(python -c 'import secrets; print(secrets.token_urlsafe(32))')"
export IMAP_OUTPUT=/var/lib/my-import
python -m imap_reader.web
```

По умолчанию слушает только `127.0.0.1:8765`. За reverse proxy настройте HTTPS
и при необходимости `IMAP_WEB_HOST=0.0.0.0`; не публикуйте встроенный сервер
напрямую в интернет. Токен обязателен (не менее 32 символов) для всех API-запросов.
Веб-страница `/` не содержит писем до ввода токена. Секреты и содержимое писем
не пишутся в HTTP-логи. Доступ к каталогу архива и SQLite также должен быть ограничен.

API v1 (JSON, заголовок `Authorization: Bearer <IMAP_API_TOKEN>`):

- `GET /api/v1/health` — проверка доступности;
- `GET /api/v1/messages` — последние 100 писем и метаданные вложений;
- `GET /api/v1/messages/{key}` — детали письма (вложенное содержимое/raw EML не выдаётся);
- `POST /api/v1/poll` с `{"limit":20}` — синхронный импорт до 100 новых писем;
  параллельный запуск отвечает `409 poll_in_progress`.

Пример:

```sh
curl -H "Authorization: Bearer $IMAP_API_TOKEN" http://127.0.0.1:8765/api/v1/messages
curl -X POST -H "Authorization: Bearer $IMAP_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"limit":10}' http://127.0.0.1:8765/api/v1/poll
```

API пока намеренно внутренний: один токен с общими правами, без управления ящиками,
пользователями и ACL. Для внешнего/многопользовательского применения поставьте
портал или API gateway перед сервисом и добавьте проверку доступа/аудит согласно
модели организации.
