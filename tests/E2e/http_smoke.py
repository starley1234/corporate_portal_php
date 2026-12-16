#!/usr/bin/env python3
"""HTTP smoke только для изолированного dev/staging с тестовыми данными.

Использует секреты из окружения, создаёт/удаляет подписки и публикует тестовые
события, которые остаются в журнале. Не запускать против production-данных.
"""
import http.cookiejar
import html as html_module
import json
import os
import re
import secrets
import urllib.error
import urllib.parse
import urllib.request

BASE = os.environ.get('SMOKE_URL', 'http://localhost:8080').rstrip('/')

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

jar = http.cookiejar.CookieJar()
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect())
count = 0

def request(path, expected, data=None, headers=None, method=None):
    global count
    payload = urllib.parse.urlencode(data).encode() if data is not None and not isinstance(data, bytes) else data
    req = urllib.request.Request(BASE + path, data=payload, headers=headers or {}, method=method)
    try:
        response = client.open(req, timeout=30)
    except urllib.error.HTTPError as error:
        response = error
    body = response.read().decode('utf-8', 'replace')
    if response.code != expected:
        raise AssertionError(f'{path}: wanted {expected}, got {response.code}')
    count += 1
    print(f'OK {response.code} {path}')
    return body

request('/', 302)
# Legacy UI-адреса постоянно уходят на канонический (301); страница без
# входа дальше сама отдаёт 302 на /auth/login.
request('/portal-plan', 301)
request('/prx112_portal_plan', 302)
request('/prx112_portal_plan/approve', 405)
request('/portal-plan/approve', 301)
login = request('/auth/login', 200)
request('/auth/register', 404)
request('/prx100_auth/register', 404)
for path in ['/search/api?q=test', '/prx110/api/catalog', '/prx110/api/favorites', '/prx597/api/unread', '/employee/api/me', '/employee/api/directory']:
    json.loads(request(path, 401))
# POST без CSRF отсекает глобальный PostGuard (до проверки входа) — 403, но JSON, а не HTML.
assert json.loads(request('/prx110/api/favorites', 403, {'href': '/employee', 'pinned': '1'}))['error'] == 'forbidden'
request('/prx120/api/stats', 403)
# Мониторинг: /health открыт и честен, /health/metrics без токена/входа закрыт.
assert json.loads(request('/health', 200))['db'] is True
request('/health/metrics', 403)
request('/prx120_jobs/channels', 403)
request('/prx120/channels', 301)
assert json.loads(request('/prx395/worker/health', 401)) == {'error': {'code': 'unauthorized'}}
# prx399: отказ без токена — честный 401 JSON (раньше exit отдавал 200 с пустым телом).
for path, body in [('/prx399/api/file/1', None), ('/prx399/api/audit_result/1', {'summary': 'x'})]:
    assert json.loads(request(path, 401, body)) == {'ok': False, 'error': 'unauthorized'}
# Короткий адрес — 301 на канонический /prx395_document_extract (маршрут legacy).
request('/document-extract', 301)
request('/prx395_document_extract', 403)
assert json.loads(request('/api/v1/document-extractions/1', 401)) == {'error': {'code': 'unauthorized'}}
request('/prx110_catalog', 403)
request('/services', 301)
request('/prx300_employee', 403)
request('/employee', 301)
request('/prx208_events', 403)
request('/prx208_events/list_subscribers', 403)
request('/prx103_platform/logs', 403)
request('/prx100/logs', 301)
request('/prx103_platform/audit', 403)
request('/prx100/audit', 301)
# prx212: временные ссылки — только после входа (раньше аноним читал токены и выпускал ссылки на любой файл).
request('/prx212_link/list?file_id=1', 403)
request('/prx212_link/create', 403, {'file_id': '1'})
request('/prx101_architecture/guide', 403)
request('/architecture/guide', 301)
request('/prx212_file_storage/settings', 403)
request('/prx218_module_manager/scanner', 403)
for path in ['/prx208_events/api/subscribe', '/prx208_events/api/unsubscribe', '/prx208_events/api/publish_event']:
    request(path, 403, {})
request('/prx300_employee/admin', 403)
request('/prx300/admin', 301)
request('/prx595_useradmin/admin', 403)
request('/prx595/admin', 301)
request('/about', 200)
request('/privacy', 200)
request('/terms', 200)
request('/vat', 404)
request('/graph3d', 404)
request('/auth/login', 403, {'username': 'admin', 'password': 'invalid'})
login = request('/auth/login', 200)
token = re.search(r'name="csrf" value="([^"]+)"', login)
assert token, 'Login form has no CSRF token'
# No publication permission, even with a valid token (the role itself is covered by the PHP contract).
request('/portal-plan/approve', 403, {
    'module': 'prx395_document_extract', 'state': 'archived', 'csrf': html_module.unescape(token[1]),
})
# Optional existing login-only account; does not provision users or change permissions.
staff_username = os.environ.get('SMOKE_STAFF_USERNAME')
staff_password = os.environ.get('SMOKE_STAFF_PASSWORD')
if staff_username and staff_password:
    admin_client = client
    client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NoRedirect())
    try:
        staff_login = request('/auth/login', 200)
        staff_token = html_module.unescape(re.search(r'name="csrf" value="([^"]+)"', staff_login)[1])
        request('/auth/login?return_url=%2F', 302, {
            'username': staff_username, 'password': staff_password, 'csrf': staff_token,
        })
        staff_plan = request('/prx112_portal_plan?state=approved', 200)
        assert 'action="/prx112_portal_plan/approve"' not in staff_plan
        staff_sidebar = re.search(r'<[^>]+data-nav-csrf="([^"]+)"', staff_plan)
        assert staff_sidebar, 'Staff session has no CSRF token'
        request('/portal-plan/approve', 403, {
            'module': 'prx395_document_extract', 'state': 'archived', 'csrf': html_module.unescape(staff_sidebar[1]),
        })
    finally:
        client = admin_client
username = os.environ.get('ADMIN_USERNAME', 'admin')
password = os.environ.get('ADMIN_PASSWORD', '')
if not password:
    raise RuntimeError('ADMIN_PASSWORD is required for authenticated smoke; load local .env')
request('/auth/login?return_url=%2F', 302, {'username': username, 'password': password, 'csrf': token[1]})
pages = {}
# Канонические адреса страниц (legacy-пути проверяются отдельно как 301).
for path in ['/', '/prx110_catalog', '/prx103_platform/dashboard', '/prx103_platform',
             '/prx595_useradmin/admin', '/prx599_account', '/prx597_notifications',
             '/prx597_notifications/admin', '/prx560_knowledge', '/prx115_semantic',
             '/prx120_jobs/tasks', '/prx120_jobs/monitor', '/prx395_document_extract',
             '/prx120_jobs/workers', '/prx400_specflow/quality', '/prx400_specflow/quality?days=7',
             '/prx120_jobs/channels', '/prx120_jobs/usage', '/health/metrics',
             '/prx111_migrations', '/llm_admin', '/prx218_module_manager',
             '/prx103_platform/errors', '/prx103_platform/logs', '/prx103_platform/audit',
             '/prx101_architecture', '/prx101_architecture/guide', '/prx208_events',
             '/prx208_events/list_events', '/prx300_employee', '/prx300_employee/directory',
             '/prx300_employee/admin', '/prx300_employee/admin/employees',
             '/prx300_employee/admin/employee/0', '/prx300_employee/admin/import',
             '/prx300_employee/admin/import_template',
             '/prx412_example', '/prx413_selfcheck']:
    pages[path] = request(path, 200)
assert 'href="/prx112_portal_plan"' in pages['/prx110_catalog']
# Старые короткие адреса отвечают постоянным редиректом, а не рендером.
for legacy_path in ['/prx212', '/prx218']:
    request(legacy_path, 301)
files_page = request('/prx212_file_storage', 200)
assert 'href="/prx212_file_storage/upload"' in files_page
assert 'href="/prx212_file_storage/settings"' in files_page
settings_page = request('/prx212_file_storage/settings', 200)
assert 'По умолчанию' in settings_page and 'Ограничения загрузки' in settings_page
upload_page = request('/prx212_file_storage/upload', 200)
csrf_upload = html_module.unescape(re.search(r'name="csrf" value="([^"]+)"', upload_page)[1])
filename = 'prx212-smoke-' + secrets.token_hex(6) + '.txt'
boundary = 'prx212-' + secrets.token_hex(12)
multipart = (
    f'--{boundary}\r\nContent-Disposition: form-data; name="csrf"\r\n\r\n{csrf_upload}\r\n'
    f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{filename}"\r\n'
    f'Content-Type: text/plain\r\n\r\nPRX test file.\r\n--{boundary}--\r\n'
).encode()
upload = json.loads(request('/prx212_api/upload', 200, multipart,
                            {'Content-Type': 'multipart/form-data; boundary=' + boundary}))
assert upload['success'] and int(upload['data']) > 0
try:
    assert filename in request('/prx212_file_storage?q=' + filename, 200)
finally:
    deleted = json.loads(request('/prx212_api/delete/' + str(upload['data']), 200,
                                 headers={'X-CSRF-Token': csrf_upload}, method='DELETE'))
    assert deleted['success']
assert 'Пример модуля' in pages['/prx412_example']
assert 'Правила программирования на платформе' in pages['/prx412_example']
assert 'Проверить выбранные модули' in pages['/prx413_selfcheck']
assert 'Какие модули проверять' in pages['/prx413_selfcheck']
request('/prx413_selfcheck/run', 405)
request('/prx413_selfcheck/run/999999999', 404)
assert 'href="/prx218_module_manager/scanner"' in pages['/prx218_module_manager']
assert 'id="runScannerBtn"' in request('/prx218_module_manager/scanner', 200)
request('/prx218_module_manager/scanner/run', 405)
request('/prx218_module_manager/scanner/run', 403, {})

home = pages['/']
assert 'Рабочий стол' in home and 'href="/prx112_portal_plan"' in home
assert 'Отработка рекламаций' not in home
archive = request('/prx112_portal_plan', 200)
assert 'План и архив' in archive and 'План производственных пайплайнов' not in archive
assert 'В каталог (/prx110_catalog) попадают только одобренные.' in archive
assert re.search(r'>Глобальный поиск</span>\s*<span class="prx-badge [^"]+">Не опубликован</span>', archive)
for module in ['prx100_search', 'prx110_catalog', 'prx112_portal_plan']:
    assert f'name="module" value="{module}"' not in archive
assert 'action="/prx112_portal_plan/approve"' in archive
for state in ['approved', 'wip', 'unpublished', 'archived', 'planned']:
    filtered = request(f'/prx112_portal_plan?state={state}', 200)
    assert re.search(rf'href="/prx112_portal_plan\?state={state}"\s+class="[^"]*is-active" aria-current="page"', filtered)
    if state == 'wip':
        assert re.search(r'<a class="prx-link [^"]*" href="/prx395_document_extract"', filtered)
        assert 'id="portal-plan-search"' in filtered
request('/prx112_portal_plan/approve', 405)
request('/portal-plan/approve', 301)
request('/prx112_portal_plan/approve', 403, {'module': 'prx395_document_extract', 'state': 'archived'})
plan_csrf = html_module.unescape(re.search(r'action="/prx112_portal_plan/approve"[^>]*>\s*<input type="hidden" name="csrf" value="([^"]+)"', archive)[1])
request('/portal-plan/approve', 400, {'module': 'prx395_document_extract', 'state': 'unknown', 'csrf': plan_csrf})
# Mutates publication audit/history: opt in only on a disposable smoke database.
if os.environ.get('SMOKE_PUBLICATION_WRITE') == '1':
    module = 'prx395_document_extract'
    marker = 'data-nav-pin-card="/prx395_document_extract"'
    assert marker not in pages['/prx110_catalog'], 'Publication fixture must start in wip'
    try:
        for state, visible in [('approved', True), ('archived', False), ('wip', False)]:
            # POST уходит на legacy-адрес и там обрабатывается прежним обработчиком.
            request('/portal-plan/approve', 303, {
                'module': module, 'state': state, 'csrf': plan_csrf, 'return_state': state,
            })
            request(f'/prx112_portal_plan?state={state}', 200)
            assert (marker in request('/prx110_catalog', 200)) is visible, state
    finally:
        request('/portal-plan/approve', 303, {'module': module, 'state': 'wip', 'csrf': plan_csrf})

for heading in ['Ведение проектов', 'Разработка конструкций', 'Разработка РЭА',
                'Производство и сборка', 'Отработка рекламаций']:
    assert heading in archive, heading
assert 'Лента новостей' in archive and 'Ответы на письма' in archive
assert 'Мой профиль сотрудника' in archive and 'Не опубликован' in archive
assert 'href="/employee"' not in archive and 'href="/prx300_employee"' not in archive
assert 'value="probe"' in pages['/prx120_jobs/monitor'], 'Worker probe button is missing'
assert 'href="/prx120_jobs/channels"' in pages['/prx120_jobs/monitor'], 'Channels link is missing'
assert 'name="max_concurrent"' in pages['/prx120_jobs/channels'], 'Channel limits form is missing'
assert 'prx_queue_channel_pending{' in pages['/health/metrics'] and 'prx_db_up 1' in pages['/health/metrics']
assert 'Стоимость LLM' in pages['/prx120_jobs/usage']
assert 'Распознать пробный PDF' in pages['/prx395_document_extract']
assert 'href="/prx395_document_extract"' in home
request('/prx395_document_extract', 403, {'sample': '1'})
legacy = os.environ.get('SMOKE_EXPECT_DOCFLOW') == '1'
worker_token = os.environ.get('WORKER_API_TOKEN')
if worker_token:
    health = json.loads(request('/prx395/worker/health', 200, headers={'X-Worker-Token': worker_token}))
    assert health.get('ok') is True and health.get('module') == 'prx395'
    assert health.get('docflow_enabled') is legacy, 'Worker health disagrees with the module block'
legacy_paths = {'/inbox', '/prx391_documents', '/analysis', '/sla'}
archived_paths = {'/replies', '/vlm-demo'} | (set() if legacy else legacy_paths)
if legacy:
    # Канонические страницы модулей рендерятся, короткие адреса уходят
    # постоянным редиректом — и не 404, и не рендером.
    request('/prx391_documents', 200)
    for path, canonical in {'/inbox': '/prx390_intake', '/analysis': '/prx392_analysis',
                            '/sla': '/prx393_workflow'}.items():
        request(path, 301)
        request(canonical, 200)
else:
    for path in sorted(legacy_paths):
        request(path, 404)
if legacy:
    # Старый короткий адрес остаётся 301-редиректом, а не 404.
    request('/documents', 301)
for module in [390, 392, 393]:
    request(f'/prx{module}/api/health', 403 if legacy else 404)
if legacy:
    assert 'Стенд и диагностика' in pages['/']
    request('/prx390_intake/scan', 405)
    request('/inbox/scan', 301)
    request('/inbox/upload', 403, {'sample': '1'})
else:
    request('/inbox/scan', 404)
for path in ['/replies', '/vlm-demo', '/vlm-demo/analyze',
             '/assets/js/prx398_vlm_demo.js', '/assets/vendor/pdfjs/pdf.min.mjs',
             '/docs/design/index.html', '/archive/docflow/README.md', '/prx394/api/health']:
    request(path, 404)

# Администратор может безопасно управлять DB-подписками; тест использует
# случайное имя события и удаляет свою запись, не меняя штатные подписки.
# Сам факт сохранения НЕ означает, что загрузка из БД включена в настройках.
subscription_path = '/prx208_events/manage_subscription'
form = request(subscription_path, 200)
subscription_csrf = html_module.unescape(re.search(r'name="csrf" value="([^"]+)"', form)[1])

def is_checked(page, name):
    tag = re.search(r'<input\b[^>]*\bname="' + re.escape(name) + r'"[^>]*>', page, re.S)
    assert tag, f'Checkbox {name} not found'
    return 'checked' in tag[0]

assert is_checked(form, 'is_active') and not is_checked(form, 'is_notification')
request(subscription_path, 403, {'event_name': 'prx208.test.csrf'})
request(subscription_path, 403, {'csrf[]': subscription_csrf, 'event_name': 'prx208.test.csrf'})
invalid = request(subscription_path, 200, {'csrf': subscription_csrf, 'event_name': '', 'is_notification': '1'})
assert 'aria-invalid="true"' in invalid
assert not is_checked(invalid, 'is_active') and is_checked(invalid, 'is_notification')

test_event = 'prx208.test.ui.' + secrets.token_hex(8)
subscriber_id = None
try:
    request(subscription_path, 302, {
        'csrf': subscription_csrf, 'event_name': test_event, 'module_id': 'integration-test',
        'callback_method': '', 'is_active': '1', 'is_notification': '1',
    })
    listing = request('/prx208_events/list_subscribers?search=' + test_event, 200)
    row = re.search(r'<tr>(?:(?!</tr>).)*' + re.escape(test_event) + r'(?:(?!</tr>).)*</tr>', listing, re.S)
    assert row, 'Created subscription was not listed'
    match = re.search(r'manage_subscription/(\d+)', row[0])
    assert match, 'Created subscription has no edit link'
    subscriber_id = match[1]
    assert 'prx-badge-ok' in row[0] and 'prx-badge-info' in row[0]
    edit = subscription_path + '/' + subscriber_id
    saved = request(edit, 200)
    assert is_checked(saved, 'is_active') and is_checked(saved, 'is_notification')
    request(edit, 302, {'csrf': subscription_csrf, 'event_name': test_event, 'module_id': 'integration-test'})
    unchecked = request(edit, 200)
    assert not is_checked(unchecked, 'is_active') and not is_checked(unchecked, 'is_notification')
    listing = request('/prx208_events/list_subscribers?search=' + test_event, 200)
    row = re.search(r'<tr>(?:(?!</tr>).)*' + re.escape(test_event) + r'(?:(?!</tr>).)*</tr>', listing, re.S)
    assert row and row[0].count('prx-badge-wait') >= 2
    delete = '/prx208_events/delete_subscription/' + subscriber_id
    request(delete, 405)
    request(delete, 403, {})
finally:
    if subscriber_id:
        request('/prx208_events/delete_subscription/' + subscriber_id, 302, {'csrf': subscription_csrf})

# API подписок использует ту же сессию и требует CSRF, а не только право роли.
api_subscribe = '/prx208_events/api/subscribe'
api_unsubscribe = '/prx208_events/api/unsubscribe'
api_publish = '/prx208_events/api/publish_event'
for path in [api_subscribe, api_unsubscribe, api_publish]:
    json.loads(request(path, 405))
    json.loads(request(path, 403, {}))
    json.loads(request(path, 403, {'csrf[]': subscription_csrf}))
api_event = 'prx208.test.api.' + secrets.token_hex(8)
base_api_data = {'csrf': subscription_csrf, 'event_name': api_event,
                 'module_id': 'integration-test', 'callback_method': 'Prx208TestSubscriber::receive'}
json.loads(request(api_subscribe, 400, {**base_api_data, 'is_active': 'invalid'}))
json.loads(request(api_subscribe, 400, {**base_api_data, 'is_active[]': '1'}))
json.loads(request(api_unsubscribe, 400, {'csrf': subscription_csrf, 'subscriber_id[]': '1'}))
json.loads(request(api_unsubscribe, 400, {'csrf': subscription_csrf, 'subscriber_id': '1', 'deactivate_only': 'invalid'}))
api_id = None
try:
    created = json.loads(request(api_subscribe, 201, {
        'csrf': subscription_csrf, 'event_name': api_event, 'module_id': 'integration-test',
        'callback_method': 'Prx208TestSubscriber::receive', 'is_active': 'false',
    }))
    api_id = str(created['subscriber_id'])
    assert not is_checked(request(subscription_path + '/' + api_id, 200), 'is_active')
    json.loads(request(api_unsubscribe, 200, {'csrf': subscription_csrf, 'subscriber_id': api_id, 'deactivate_only': '1'}))
    assert not is_checked(request(subscription_path + '/' + api_id, 200), 'is_active')
    json.loads(request(api_unsubscribe, 200, {'csrf': subscription_csrf, 'subscriber_id': api_id, 'deactivate_only': 'false'}))
    request(subscription_path + '/' + api_id, 404)
    api_id = None
finally:
    if api_id:
        request('/prx208_events/delete_subscription/' + api_id, 302, {'csrf': subscription_csrf})
json.loads(request(api_publish, 400, {'csrf': subscription_csrf, 'event_name': api_event, 'payload': 'null'}))
published = json.loads(request(api_publish, 200, {'csrf': subscription_csrf, 'event_name': api_event, 'payload': '{"value":1}'}))
assert published['status'] == 'success' and published['event_id'] is None

# Избранное приходит с первым HTML, без браузерного запроса и плейсхолдера.
favorites = json.loads(request('/prx110/api/favorites', 200))
assert isinstance(favorites['user_id'], int) and isinstance(favorites['items'], list)
favorite_hrefs = [item['href'] for item in favorites['items']]
for path in ['/', '/prx110_catalog', '/prx300_employee']:
    html = pages[path]
    assert re.search(r'<html[^>]+data-company-accent="(?:orange|blue|yellow)"', html), path
    assert 'data-nav-status="ready"' in html, path
    assert 'Загрузка Избранного' not in html, path
    nav = re.search(r'<nav id="sidebar-nav"[^>]*>(.*?)</nav>', html, re.S)
    assert nav, path
    assert [html_module.unescape(href) for href in re.findall(r'<a\s+href="([^"]+)"', nav[1])] == favorite_hrefs + ['/prx110_catalog', '/prx113_favorites'], path
    group = re.search(r'<div class="sidebar-group" data-nav-group="pinned">(.*?)</ul>', nav[1], re.S)
    assert group, path
    assert [html_module.unescape(href) for href in re.findall(r'<a\s+href="([^"]+)"', group[1])] == favorite_hrefs, path

# POST не принимает чужой account_id, неверный сервис и запрос без CSRF.
sidebar_tag = re.search(r'<aside id="sidebar"(.*?)>', pages['/prx110_catalog'], re.S)
assert sidebar_tag
nav_csrf = html_module.unescape(re.search(r'data-nav-csrf="([^"]+)"', sidebar_tag[1])[1])
account_id = favorites['user_id']
json.loads(request('/prx110/api/favorites', 403, {'account_id': account_id, 'href': '/employee', 'pinned': '1'}))
json.loads(request('/prx110/api/favorites', 403, {'csrf[]': nav_csrf, 'account_id': account_id, 'href': '/employee', 'pinned': '1'}))
json.loads(request('/prx110/api/favorites', 409, {'csrf': nav_csrf, 'account_id': account_id + 1, 'href': '/employee', 'pinned': '1'}))
json.loads(request('/prx110/api/favorites', 409, {'csrf': nav_csrf, 'account_id[]': account_id, 'href': '/employee', 'pinned': '1'}))
json.loads(request('/prx110/api/favorites', 422, {'csrf': nav_csrf, 'account_id': account_id, 'href': '//evil.test', 'pinned': '1'}))
json.loads(request('/prx110/api/favorites', 422, {'csrf': nav_csrf, 'account_id': account_id, 'href': '/employee', 'pinned': 'invalid'}))
json.loads(request('/prx110/api/favorites', 422, {'csrf': nav_csrf, 'account_id': account_id, 'href': '/employee', 'pinned[]': '1'}))
assert json.loads(request('/prx110/api/favorites?user_id=' + str(account_id + 1), 200)) == favorites

# Реальное сохранение и первый HTML без JS. Если записи не было, удаляем её
# в finally; остальные закладки и порядок сохраняются, повторное pin идемпотентно.
was_pinned = '/prx597_notifications' in favorite_hrefs
try:
    saved = json.loads(request('/prx110/api/favorites', 200, {'csrf': nav_csrf, 'account_id': account_id, 'href': '/prx597_notifications', 'pinned': '1'}))
    assert [item['href'] for item in saved['items']].count('/prx597_notifications') == 1
    saved_again = json.loads(request('/prx110/api/favorites', 200, {'csrf': nav_csrf, 'account_id': account_id, 'href': '/prx597_notifications', 'pinned': '1'}))
    assert saved_again == saved
    services_pinned = request('/prx110_catalog', 200)
    card = re.search(r'<button\s+type="button"\s+data-nav-pin-card="/prx597_notifications"[^>]*>', services_pinned, re.S)
    assert card and 'aria-pressed="true"' in card[0], 'Card state must be present in HTML'
    notifications_pinned = request('/prx597_notifications', 200)
    link = re.search(r'<a href="/prx597_notifications"[^>]*>', notifications_pinned, re.S)
    assert link and 'aria-current="page"' in link[0], 'Favorite must be active in HTML'
finally:
    if not was_pinned:
        json.loads(request('/prx110/api/favorites', 200, {'csrf': nav_csrf, 'account_id': account_id, 'href': '/prx597_notifications', 'pinned': '0'}))
assert json.loads(request('/prx110/api/favorites', 200)) == favorites
# Мобильный ряд содержит контекстные ссылки, в том числе те, которых нет
# в каталоге; он отдельный от короткого sidebar и без повторяющихся href.
for path, expected in {
    '/prx595_useradmin/admin': {'/prx595_useradmin/admin', '/prx595_useradmin/admin/roles', '/prx595_useradmin/admin/activity'},
}.items():
    mobile = re.search(r'<nav id="mobile-section-nav"[^>]*>(.*?)</nav>', pages[path], re.S)
    assert mobile, path
    hrefs = re.findall(r'<a href="([^"]+)"', mobile[1])
    assert expected <= set(hrefs), path
    assert len(hrefs) == len(set(hrefs)), path

request('/llm_admin/load', 405)
request('/llm_admin/unload', 403, {'model': 'test'})
json.loads(request('/search/api?q=test', 200))
catalog = json.loads(request('/prx110/api/catalog', 200))
assert catalog['user_id'] == account_id, 'Catalog must identify the session account for stale tabs'
catalog_hrefs = {item['href'] for item in catalog['items']}
assert {'/prx112_portal_plan', '/prx560_knowledge', '/prx597_notifications', '/prx599_account'} <= catalog_hrefs
preview_hrefs = {item['href'] for item in json.loads(request('/prx110/api/catalog?agent_preview=1', 200))['items']}
# Каталог отдаёт канонические адреса модулей (префикс+слаг), короткие — алиасы.
legacy_catalog = {'/prx390_intake', '/prx391_documents', '/prx392_analysis', '/prx393_workflow'}
assert {'/prx101_architecture', '/prx395_document_extract'} <= preview_hrefs
assert not legacy or legacy_catalog <= preview_hrefs
assert {'/prx101_architecture', '/prx395_document_extract'}.isdisjoint(catalog_hrefs)
assert legacy_catalog.isdisjoint(catalog_hrefs)
assert archived_paths.isdisjoint(catalog_hrefs)
assert '/employee' not in catalog_hrefs and '/employee' not in favorite_hrefs
assert '/' not in catalog_hrefs and '/' not in preview_hrefs
assert archived_paths.isdisjoint(favorite_hrefs)

# «Страница открылась ⇒ её можно закрепить»: звезда в шапке есть на каждой
# странице, поэтому любой открывшийся сервис (одобренный и «в работе») обязан
# приниматься Избранным. Регресс 27.11: wip-сервис открывался, а POST давал 422.
for href in sorted(preview_hrefs - set(favorite_hrefs)):
    page = request(href, 200)
    if 'data-nav-pin-card="' + href + '"' not in page:
        continue
    json.loads(request('/prx110/api/favorites', 200, {'csrf': nav_csrf, 'account_id': account_id, 'href': href, 'pinned': '1'}))
    json.loads(request('/prx110/api/favorites', 200, {'csrf': nav_csrf, 'account_id': account_id, 'href': href, 'pinned': '0'}))
assert json.loads(request('/prx110/api/favorites', 200)) == favorites
json.loads(request('/employee/api/me', 404))  # seed-администратор намеренно не сопоставлен с сотрудником
json.loads(request('/employee/api/directory', 200))
json.loads(request('/employee/api/colleague/2147483647', 404))
print(f'HTTP smoke passed: {count} requests')
