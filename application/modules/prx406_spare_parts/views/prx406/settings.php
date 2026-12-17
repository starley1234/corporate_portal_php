<?php defined('SYSPATH') or die('No direct script access.');
$messages = [
    'prompt_required' => 'Промпт не может быть пустым.',
    'prompt_too_large' => 'Промпт длиннее установленного лимита.',
    'invalid_prompt' => 'Промпт содержит некорректный текст.',
    'invalid_schema' => 'JSON Schema не прошла проверку безопасного поднабора.',
    'schema_too_large' => 'Схема превышает максимальный размер.',
    'invalid_filter' => 'Некорректный номер версии профиля.',
    'profile_unavailable' => 'Версия профиля недоступна.',
    'migrations_required' => 'Таблица профилей модуля (prx_406_profiles) ещё не создана. Примените миграцию: bin/console db:migrate (pgMigration_Prx_406_001_SpareParts).',
    'service_unavailable' => 'Хранилище профилей временно недоступно или не удалось выполнить операцию в базе данных. Подробности без текста профиля записаны в журнал ошибок (prx406 admin settings).',
];
?>
<div class="prx-ds w-full px-3.5 pt-4 pb-20 sm:px-6 lg:px-8">
    <?php echo View::factory('partials/page_header', [
        'crumbs' => [['Главная', '/'], ['Разбор входящих в организацию писем на составные сущности', '/prx406_spare_parts'], ['Промпт и схема', '/prx406_spare_parts/settings']],
        'title' => 'Промпт и JSON-схема',
        'pill' => ['Администрирование · prx406', 'fa-sliders'],
        'lead' => 'Сохранение создаёт неизменяемую версию. Уже поставленные задания продолжают использовать снимок, с которым были отправлены.',
        'actions' => [['label' => 'К разбору писем', 'href' => '/prx406_spare_parts', 'icon' => 'fa-arrow-left', 'role' => 'secondary']],
    ]); ?>

    <?php if ($saved): ?>
    <div class="prx-card mt-5 border-emerald-300 dark:border-emerald-700" role="status">
        Настройки сохранены новой версией. Действующие задания не изменены.
    </div>
    <?php elseif ( ! empty($unchanged)): ?>
    <div class="prx-card mt-5 border-blue-200 dark:border-blue-900" role="status">
        Изменений нет — текущая версия профиля уже актуальна.
    </div>
    <?php endif; ?>
    <?php if ($error): ?>
    <section class="prx-card mt-5 border-rose-200 dark:border-rose-900" role="alert">
        <h2 class="prx-h3 text-rose-700 dark:text-rose-300"><?php echo ! empty($is_post) ? 'Не удалось сохранить профиль' : 'Не удалось загрузить профиль'; ?></h2>
        <p class="mt-2 text-sm text-gray-700 dark:text-gray-200"><?php echo HTML::chars($messages[$error] ?? 'Проверьте поля и повторите.'); ?></p>
        <p class="prx-hint mt-2">Код: <code><?php echo HTML::chars($error); ?></code><?php if ( ! empty($error_details['field'])): ?> · поле <code><?php echo HTML::chars((string) $error_details['field']); ?></code><?php endif; ?><?php if ( ! empty($error_details['reason'])): ?> · <code><?php echo HTML::chars((string) $error_details['reason']); ?></code><?php endif; ?></p>
    </section>
    <?php endif; ?>

    <div class="mt-5 grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <section class="prx-card" aria-labelledby="prx406-profile-title">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="prx406-profile-title" class="prx-h3">Профиль извлечения</h2>
                    <?php if ($profile): ?><p class="prx-hint mt-1">Открыта версия <?php echo (int) $profile['version']; ?> · хэш <code><?php echo HTML::chars(substr($profile['config_sha256'], 0, 16)); ?>…</code></p><?php endif; ?>
                </div>
            </div>
            <form method="post" action="/prx406_spare_parts/settings" class="mt-4 space-y-5">
                <input type="hidden" name="csrf" value="<?php echo HTML::chars($csrf); ?>">
                <div>
                    <label class="prx-label" for="prx406-prompt">Промпт</label>
                    <textarea class="prx-textarea mt-1 w-full font-mono text-sm" id="prx406-prompt" name="prompt" rows="10" required maxlength="<?php echo (int) $limits['max_prompt_chars']; ?>"><?php echo HTML::chars($prompt); ?></textarea>
                    <p class="prx-hint mt-1">До <?php echo (int) $limits['max_prompt_chars']; ?> символов. Не добавляйте в промпт секреты, токены или персональные данные.</p>
                </div>
                <div>
                    <label class="prx-label" for="prx406-schema">JSON Schema</label>
                    <textarea class="prx-textarea mt-1 w-full font-mono text-xs leading-5" id="prx406-schema" name="schema_json" rows="28" required><?php echo HTML::chars($schema_json); ?></textarea>
                    <p class="prx-hint mt-1">До <?php echo number_format((int) $limits['max_schema_bytes'], 0, ',', ' '); ?> байт. Поддерживается ограниченный безопасный поднабор; неизвестные ключевые слова, <code>$ref</code>, сетевые ссылки, regex и композиционные схемы запрещены.</p>
                </div>
                <div class="flex flex-wrap gap-3">
                    <button class="prx-btn-process" type="submit"><i class="fas fa-floppy-disk mr-1" aria-hidden="true"></i>Проверить и сохранить новую версию</button>
                    <a class="prx-btn-secondary" href="/prx406_spare_parts/settings">Загрузить активную версию</a>
                </div>
            </form>
        </section>

        <aside class="min-w-0 space-y-5">
            <section class="prx-card">
                <h2 class="prx-h3">Валидация и аудит</h2>
                <ul class="mt-3 list-disc space-y-2 pl-5 text-sm text-gray-700 dark:text-gray-200">
                    <li>Проверяются корневой тип object, типы/union, properties, required, items, скалярные enum/const и ограниченные числовые/длинные лимиты.</li>
                    <li>Схема ограничена по байтам, глубине, числу узлов и свойств. Никаких загрузок внешних схем или regex.</li>
                    <li>Новая версия содержит промпт, JSON Schema, SHA-256, ID администратора и время. Строки append-only защищены триггером PostgreSQL.</li>
                    <li>Лог аудита содержит только номер версии, хэш и actor_id — содержимое профиля не попадает в обычные логи.</li>
                    <li>Воркер валидирует ответ снова по схеме версии задания; невалидный JSON не выдаётся клиенту.</li>
                </ul>
            </section>
            <section class="prx-card" aria-labelledby="prx406-history-title">
                <h2 id="prx406-history-title" class="prx-h3">История версий</h2>
                <?php if ($history === []): ?>
                    <p class="prx-hint mt-2">Пока нет сохранённых версий.</p>
                <?php else: ?>
                <div class="mt-3 overflow-x-auto">
                    <table class="prx-table w-full text-sm">
                        <thead><tr><th scope="col">Версия</th><th scope="col">Администратор</th><th scope="col">Дата</th><th scope="col">Хэш</th></tr></thead>
                        <tbody>
                        <?php foreach ($history as $row): ?>
                            <tr>
                                <td><a class="prx-link" href="/prx406_spare_parts/settings?version=<?php echo (int) $row['version']; ?>">v<?php echo (int) $row['version']; ?></a></td>
                                <td class="tabular-nums"><?php echo $row['created_by'] === NULL ? 'seed' : '#'.(int) $row['created_by']; ?></td>
                                <td class="whitespace-nowrap"><?php echo HTML::chars(date('d.m.Y H:i', strtotime($row['created_at']))); ?></td>
                                <td><code><?php echo HTML::chars(substr($row['config_sha256'], 0, 12)); ?>…</code></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
                <p class="prx-hint mt-3">Выбор старой версии загружает её в редактор для сравнения/повторного сохранения. Текущая запись не переписывается.</p>
            </section>
        </aside>
    </div>
</div>
