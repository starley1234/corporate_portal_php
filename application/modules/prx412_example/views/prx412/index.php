<?php defined('SYSPATH') or die('No direct script access.');

/**
 * /prx412_example — «Пример модуля».
 *
 * Страница делает две вещи одновременно:
 *   1) объясняет устройство модуля и правила программирования платформы;
 *   2) показывает их в работе: форма, POST + CSRF, сервис, политика, запись
 *      в свою таблицу, событие — всё это здесь же, без демонстрационных заглушек.
 *
 * Данные приходят из контроллера переменными: view не обращается ко `$this`.
 * Разметка — page-kit и компоненты `.prx-*` (docs/DESIGN-SYSTEM.md).
 */
$ex_files = [
    ['AGENTS.md', 'памятка модуля: назначение, контракты, проверки', 'Читается перед правкой, обновляется вместе с контрактом'],
    ['config/prx_module.php', 'манифест: id, slug, права, href, api', 'Модуль объявляет себя сам; схему проверяет manifest_check'],
    ['init.php', 'два общих маршрута `/prx412_example…`', 'Без отдельного маршрута на каждое действие; внешний API — на `/api/v1/…`'],
    ['classes/Controller/Prx412/Page.php', 'тонкий контроллер: require → Service → View', 'Ни SQL, ни правил доступа в контроллере'],
    ['classes/Controller/Prx412/Api.php', 'внутренний JSON, тот же actor, 401 гостю', 'Страница и API не расходятся в правах'],
    ['classes/Service/Prx412/Example.php', 'валидация, права, владение, транзакция, событие', 'Один сценарий на файл; простая проверка «автор или админ» — прямо здесь'],
    ['classes/Model/Prx412/Example.php', 'по одному запросу на метод, только `:param`', 'SQL не смешивается с логикой (Д8); фильтр автора — в SQL'],
    ['classes/Prx412/Error.php', 'ошибка модуля на базе `Prx_DomainError`', 'Стабильный код + HTTP-статус + детали (Д4)'],
    ['migrations_pg/pgMigration_Prx_412_001_Example.php', 'таблица `prx_412_examples`', 'Своя схема, идемпотентно, после релиза не меняется'],
    ['views/prx412/index.php', 'страница из page-kit', 'Один дизайн-язык: `.prx-*`, dark mode, мобильные'],
    ['tests/Contracts/prx412_example.php', 'контракт сервиса без БД', 'Проверка в `make test-contracts`'],
    ['tests/Unit/Prx412ExampleTest.php', 'подключение, маршруты, сервис', 'Каждое правило доступа имеет тест'],
];

$ex_flow = [
    ['Браузер', 'Форма с полем `csrf` отправляет `POST /prx412_example`.'],
    ['Prx_PostGuard', 'База контроллера проверяет токен до действия. Без него — отказ, а не тихая запись.'],
    ['Контроллер', '`$this->actor()->require(\'prx412.view\')` — RBAC страницы.'],
    ['Сервис', '`Service_Prx412_Example::add()` проверяет `prx412.manage`, UTF-8, пустоту и длину.'],
    ['Модель', '`Model_Prx412_Example::insert_one()` — один INSERT через `Prx_Db` с `:param` в транзакции.'],
    ['Событие', 'После коммита: `Event::publish(\'prx412.example.created\', [\'example_id\' => $id], $actor->id())`.'],
    ['Ответ', '`303` на `GET` и `View::factory(\'prx412/index\')` — PRG, без дубля при обновлении.'],
];

$ex_rules = [
    ['fa-fingerprint', 'Один префикс', 'Папка `prx412_example`, классы `Service_Prx412_*`, таблицы `prx_412_*`, права `prx412.*`, переменные `PRX412_*`, URL `/prx412_example`. ID модуля не переиспользуется.'],
    ['fa-database', 'Своя схема', 'Миграции только в `migrations_pg/` и только для своих таблиц. Чужие таблицы не читаются — только публичный сервис владельца, событие или очередь.'],
    ['fa-lock', 'Один путь доступа', 'RBAC — `$this->actor()->require(\'prx412.view\')` / `prx412.manage`. В маленьком модуле простая проверка «автор или админ» живёт прямо в сервисе; когда правил много (организация, подразделение, ключи `prx150`) — выносите их в `classes/Policy/` на базе `Prx_Policy`.'],
    ['fa-layer-group', 'Слои не смешиваются', 'SQL — в Model (один метод = один запрос, `:param`). Валидация, права, транзакции — в Service. Ошибка модуля наследует `Prx_DomainError` (Д4), текст для человека мапит контроллер.'],
    ['fa-shield-halved', 'Изменение — только POST + CSRF', '`Prx_PostGuard` проверяет токен глобально: дублировать проверку в контроллере не нужно. Вежливые GET-ссылки ничего не меняют.'],
    ['fa-bolt', 'Интеграции — через фасады', 'Файлы — `Storage::`, события — `Event::publish()`, уведомления — `prx597`. Прямой вызов чужого сервиса и чужая ORM-модель запрещены.'],
    ['fa-hourglass-half', 'Долго — в очередь', 'LLM, OCR и всё, что дольше запроса, уходит в `prx120_jobs`; канал объявляется в манифесте, обработчик — в `workers/prx_workers/handlers/`.'],
    ['fa-file-signature', 'Манифест — контракт', '`config/prx_module.php` описывает карточку, права, каналы, расписания и очистку. Набор секций закрыт: новая секция — решение, а не «по ходу».'],
    ['fa-palette', 'Одна дизайн-система', '`partials/page_header` и остальной page-kit, компоненты `.prx-*`, поведение `PRX.*` и `data-prx-*`. Без CDN, своих инлайн-стилей и `window.confirm`; dark mode сразу.'],
    ['fa-list-check', 'Проверки — часть работы', '`make check` (манифесты, ACL, маршруты, ссылки), `make test-contracts`, `python3 .tools/php_parse_lint.py application`. Непроверенное не объявляется готовым.'],
];

/**
 * Текст правил содержит `код` в обратных кавычках. Экранируем целиком, затем
 * превращаем безопасные пары в <code> — так разметка не может прийти из данных.
 */
$ex_text = static function (string $text): string {
    return preg_replace('/`([^`]+)`/', '<code>$1</code>', HTML::chars($text));
};

$ex_more = [
    ['Долгая задача с воркером', 'prx452_helpdesk_classify', '/prx452_helpdesk_classify', 'канал `helpdesk.classify`, лимиты, идемпотентность'],
    ['Файлы и Drive-хранилище', 'prx395_document_extract', '/prx395_document_extract', '`Storage::`, TTL, уборка сирот'],
    ['Внешний API по ключам', 'prx450_document_ocr', '/prx450_document_ocr', 'ключ prx150 + scope, `/api/v1/…`'],
    ['Очередь, воркеры, бюджеты', 'prx120_jobs', '/prx120_jobs/monitor', 'статусы, повторы, расход моделей'],
    ['Самопроверка после обновления', 'prx413_selfcheck', '/prx413_selfcheck', 'одна кнопка и галочки «что проверять»'],
];
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-16 sm:px-6 lg:px-8">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Платформа', '/'], ['Пример модуля']],
        'title'  => 'Пример модуля',
        'pill'   => ['учебный модуль · prx412', 'fa-book-open-reader'],
        'lead'   => 'Этот модуль — эталон устройства модуля на платформе и памятка по правилам программирования. Всё, что здесь описано, работает на этой же странице: форма, права, запись в свою таблицу и событие.',
        'actions' => [
            ['label' => 'Самопроверка модулей', 'href' => '/prx413_selfcheck', 'icon' => 'fa-vial-circle-check', 'role' => 'secondary', 'acl' => 'prx413.view'],
            ['label' => 'Памятка архитектуры', 'href' => '/prx101_architecture/guide', 'icon' => 'fa-compass', 'role' => 'secondary'],
        ],
    ]); ?>

    <?php if ($notice !== ''): ?>
        <?php echo View::factory('partials/flash', ['flash' => ['type' => 'ok', 'text' => $notice]]); ?>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <?php echo View::factory('partials/flash', ['flash' => ['type' => 'err', 'text' => $error]]); ?>
    <?php endif; ?>
    <?php if ( ! empty($storage_error)): ?>
        <?php echo View::factory('partials/flash', ['flash' => ['type' => 'err', 'text' => $storage_error]]); ?>
    <?php endif; ?>

    <section class="mt-6" aria-labelledby="ex-idea">
        <h2 id="ex-idea" class="text-sm font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Четыре идеи, из которых следует всё остальное</h2>
        <div class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-4">
            <div class="prx-card">
                <p class="flex items-center gap-2 text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400"><i class="fas fa-cubes text-blue-600 dark:text-blue-400" aria-hidden="true"></i>Модуль</p>
                <h3 class="prx-h3 mt-2">Владелец данных</h3>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Схема, миграции, логика, представления и канал воркера живут в одной папке <code>application/modules/prxNNN_slug/</code>.</p>
            </div>
            <div class="prx-card">
                <p class="flex items-center gap-2 text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400"><i class="fas fa-lock text-blue-600 dark:text-blue-400" aria-hidden="true"></i>Доступ</p>
                <h3 class="prx-h3 mt-2">Запрещено по умолчанию</h3>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Кто действует — <code>$this->actor()</code>. Доступ к записи — в сервисе (или в <code>Prx_Policy</code>, когда правил много). POST без токена не проходит глобально.</p>
            </div>
            <div class="prx-card">
                <p class="flex items-center gap-2 text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400"><i class="fas fa-arrows-split-up-and-left text-blue-600 dark:text-blue-400" aria-hidden="true"></i>Связи</p>
                <h3 class="prx-h3 mt-2">Только контракты</h3>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Публичный сервис владельца, <code>Event::publish()</code>, HMVC-виджет или очередь. Чужих таблиц и чужих моделей нет.</p>
            </div>
            <div class="prx-card">
                <p class="flex items-center gap-2 text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400"><i class="fas fa-glasses text-blue-600 dark:text-blue-400" aria-hidden="true"></i>Читаемость</p>
                <h3 class="prx-h3 mt-2">Человеку и агенту</h3>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Лаконично, без лишних сущностей. Манифест — контракт, <code>AGENTS.md</code> модуля — его состояние и долги.</p>
            </div>
        </div>
    </section>

    <section class="mt-8" aria-labelledby="ex-map">
        <h2 id="ex-map" class="text-sm font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Карта этого модуля: один файл — одна обязанность</h2>
        <div class="prx-panel mt-3 overflow-x-auto">
            <table class="prx-table w-full text-sm">
                <thead>
                    <tr><th scope="col">Файл</th><th scope="col">Роль</th><th scope="col">Правило</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($ex_files as $file): ?>
                    <tr>
                        <td class="whitespace-nowrap font-mono text-xs text-gray-800 dark:text-gray-100"><?php echo HTML::chars($file[0]); ?></td>
                        <td class="text-gray-700 dark:text-gray-200"><?php echo $ex_text($file[1]); ?></td>
                        <td class="text-gray-500 dark:text-gray-400"><?php echo $ex_text($file[2]); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="prx-hint mt-2"><i class="fas fa-circle-info mr-1" aria-hidden="true"></i>Каталог <code>views/prx412/</code> назван по ID модуля — это проверяет линтер, а не соглашение на словах.</p>
    </section>

    <div class="mt-8 grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="min-w-0 space-y-6">
            <section aria-labelledby="ex-flow">
                <h2 id="ex-flow" class="text-sm font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Что происходит при нажатии «Добавить»</h2>
                <ol class="mt-3 space-y-2">
                    <?php foreach ($ex_flow as $i => $step): ?>
                    <li class="flex gap-3 rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                        <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-bold text-gray-600 dark:bg-gray-700 dark:text-gray-200"><?php echo (int) $i + 1; ?></span>
                        <p class="text-sm text-gray-700 dark:text-gray-200"><span class="font-semibold text-gray-900 dark:text-white"><?php echo HTML::chars($step[0]); ?>.</span> <?php echo $ex_text($step[1]); ?></p>
                    </li>
                    <?php endforeach; ?>
                </ol>
            </section>

            <section aria-labelledby="ex-demo">
                <h2 id="ex-demo" class="text-sm font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Живой пример</h2>
                <div class="prx-card mt-3">
                    <p class="text-sm text-gray-700 dark:text-gray-200">Заметка пишется в таблицу <code>prx_412_examples</code> от вашего имени. Вы видите свои записи, администратор — все. Удаление доступно автору и администратору, чужая запись отвечает 404.</p>
                    <?php if ($can_manage): ?>
                    <form method="post" action="/prx412_example" class="mt-4">
                        <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                        <label class="prx-label" for="ex-note">Заметка</label>
                        <div class="mt-1 flex flex-col gap-2 sm:flex-row sm:items-center">
                            <input class="prx-input min-w-0 flex-1" id="ex-note" name="note" type="text" maxlength="<?php echo (int) $max_note; ?>" value="<?php echo HTML::chars($note); ?>" placeholder="Например: проверил модуль после обновления">
                            <button class="prx-btn-cta" type="submit"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Добавить</button>
                        </div>
                    </form>
                    <p class="prx-hint mt-2">До <?php echo (int) $max_note; ?> символов. Пустая заметка — ошибка 400, а не «тихо ничего не произошло».</p>
                    <?php else: ?>
                    <p class="prx-hint mt-2">Для записи нужно право <code>prx412.manage</code>.</p>
                    <?php endif; ?>
                </div>

                <?php if (empty($rows)): ?>
                    <?php echo View::factory('partials/empty_state', [
                        'icon'  => 'fas fa-feather-pointed',
                        'title' => 'Журнал пуст',
                        'text'  => 'Добавьте первую заметку — она появится здесь и в ответе /prx412_example/api.',
                    ]); ?>
                <?php else: ?>
                <div class="prx-panel mt-3 overflow-x-auto">
                    <table class="prx-table w-full text-sm">
                        <thead>
                            <tr><th scope="col">#</th><th scope="col">Заметка</th><th scope="col">Автор</th><th scope="col">Когда</th><th scope="col"><span class="sr-only">Действия</span></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                            <tr>
                                <td class="tabular-nums text-gray-500 dark:text-gray-400"><?php echo (int) $row['id']; ?></td>
                                <td class="text-gray-800 dark:text-gray-100"><?php echo HTML::chars((string) $row['note']); ?></td>
                                <td class="tabular-nums text-gray-500 dark:text-gray-400">#<?php echo (int) $row['created_by']; ?></td>
                                <?php $ex_ts = strtotime((string) $row['created_at']); ?>
                                <td class="whitespace-nowrap text-gray-500 dark:text-gray-400"><?php echo $ex_ts !== FALSE ? HTML::chars(date('d.m.Y H:i', $ex_ts)) : '—'; ?></td>
                                <td class="text-right">
                                    <?php if ($can_manage): ?>
                                    <form method="post" action="/prx412_example/delete/<?php echo (int) $row['id']; ?>">
                                        <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                                        <button class="prx-btn-icon-danger" type="submit" data-prx-arm="Удалить?" aria-label="Удалить запись №<?php echo (int) $row['id']; ?>" title="Удалить (двойной клик)"><i class="fas fa-trash-can" aria-hidden="true"></i></button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>

            <section aria-labelledby="ex-rules">
                <h2 id="ex-rules" class="text-sm font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">Правила программирования на платформе</h2>
                <ul class="mt-3 space-y-2">
                    <?php foreach ($ex_rules as $rule): ?>
                    <li class="prx-card">
                        <p class="flex items-center gap-2 text-sm font-bold text-gray-900 dark:text-white"><i class="fas <?php echo HTML::chars($rule[0]); ?> text-blue-600 dark:text-blue-400" aria-hidden="true"></i><?php echo HTML::chars($rule[1]); ?></p>
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300"><?php echo $ex_text($rule[2]); ?></p>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        </div>

        <aside class="min-w-0 space-y-6" aria-label="Реквизиты и следующие шаги">
            <section class="prx-card" aria-labelledby="ex-requisites">
                <h2 id="ex-requisites" class="prx-h3"><i class="fas fa-id-card mr-2 text-blue-500" aria-hidden="true"></i>Реквизиты модуля</h2>
                <dl class="mt-3 space-y-2 text-sm">
                    <div class="flex justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">ID / slug</dt><dd class="text-right font-mono text-xs text-gray-800 dark:text-gray-100">412 · prx412_example</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">Таблица</dt><dd class="text-right font-mono text-xs text-gray-800 dark:text-gray-100">prx_412_examples</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">Права</dt><dd class="text-right font-mono text-xs text-gray-800 dark:text-gray-100">prx412.view<br>prx412.manage</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">События</dt><dd class="text-right font-mono text-xs text-gray-800 dark:text-gray-100">prx412.example.created<br>prx412.example.deleted</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">Страница и API</dt><dd class="text-right font-mono text-xs text-gray-800 dark:text-gray-100">/prx412_example<br>/prx412_example/api</dd></div>
                </dl>
                <p class="prx-hint mt-3">Событие попадает в журнал <a class="prx-link" href="/prx208_events">prx208</a>, если шина подключена. Не подключена — событие пропускается с предупреждением, страница не падает.</p>
            </section>

            <section class="prx-card" aria-labelledby="ex-next">
                <h2 id="ex-next" class="prx-h3"><i class="fas fa-forward mr-2 text-blue-500" aria-hidden="true"></i>Чего здесь намеренно нет</h2>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Учебный модуль не должен превращаться в комбайн. Очередь, файлы и внешний API разобраны в рабочих модулях:</p>
                <ul class="mt-3 space-y-2 text-sm">
                    <?php foreach ($ex_more as $item): ?>
                    <li>
                        <a class="prx-link" href="<?php echo HTML::chars($item[2]); ?>"><?php echo HTML::chars($item[0]); ?></a>
                        <span class="block text-xs text-gray-500 dark:text-gray-400"><code><?php echo HTML::chars($item[1]); ?></code> · <?php echo $ex_text($item[3]); ?></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <section class="prx-card" aria-labelledby="ex-start">
                <h2 id="ex-start" class="prx-h3"><i class="fas fa-seedling mr-2 text-blue-500" aria-hidden="true"></i>Свой модуль за пять шагов</h2>
                <ol class="mt-2 list-decimal space-y-1.5 pl-5 text-sm text-gray-700 dark:text-gray-200">
                    <li>Свободный ID и слаг: <code>make new-module id=… slug=… name="…"</code>.</li>
                    <li>Своя таблица в <code>migrations_pg/</code>, затем <code>make migrate</code>.</li>
                    <li>Model — запросы, Service — сценарий и доступ к записи (при сложных правилах — Policy).</li>
                    <li>Подключить в <code>application/config/modules.php</code>, права — в <code>config/acl.php</code>.</li>
                    <li><code>make check</code> и <code>make test-contracts</code>; затем добавить модуль в самопроверку.</li>
                </ol>
                <p class="prx-hint mt-3">Полные правила — <code>AGENTS.md</code>, <code>docs/MODULE_GUIDE.md</code>, <code>docs/FOUNDATION.md</code>. Памятка модуля — <code>application/modules/prx412_example/AGENTS.md</code>.</p>
            </section>
        </aside>
    </div>
</div>
