<?php defined('SYSPATH') or die('No direct script access.');

/** Персональные закладки. Метаданные и видимость всегда берутся из каталога. */
class Service_Prx110_Favorites
{
    /** Текущие видимые закладки пользователя в порядке закрепления. */
    public static function items($user_id, $ctx = NULL)
    {
        $user_id = (int) $user_id;
        if ($user_id <= 0) return [];

        try
        {
            $rows = DB::select('href', 'title', 'icon', 'sort', 'category', 'note')
                ->from('prx_110_favorites')
                ->where('user_id', '=', $user_id)
                ->order_by('sort', 'ASC')->order_by('id', 'ASC')->execute()->as_array();
        }
        catch (Exception $e)
        {
            // Колонки появились миграциями 010 (метаданные) и 012 (порядок);
            // до их применения список работает по-старому, без настроек.
            Kohana::$log->add(Log::WARNING, 'prx110: favorites без колонок 010/012 (миграции не применены?)');
            $rows = DB::select('href')->from('prx_110_favorites')
                ->where('user_id', '=', $user_id)->order_by('id', 'ASC')->execute()->as_array();
            foreach ($rows as $i => $row)
            {
                $rows[$i] += ['title' => NULL, 'icon' => NULL, 'sort' => NULL, 'category' => NULL, 'note' => NULL];
            }
        }
        if ( ! $rows) return [];

        $catalog = self::catalog_map($ctx);
        $items = [];
        $seen = [];
        foreach ($rows as $row)
        {
            // Старые записи могли сохранить короткий маршрут до миграции
            // каталога. Показываем их уже по каноническому адресу.
            $href = Prx_Route::canonical_ui_href((string) $row['href']);
            if (isset($seen[$href])) continue;
            $seen[$href] = TRUE;

            // Переименование/иконка из prx113 сильнее каталога; остальное
            // (nav_paths, видимость) — только из каталога.
            $own_title = ($row['title'] !== NULL AND $row['title'] !== '') ? (string) $row['title'] : NULL;
            $own_icon = ($row['icon'] !== NULL AND $row['icon'] !== '') ? (string) $row['icon'] : NULL;

            if (isset($catalog[$href]))
            {
                $item = $catalog[$href];
                $item['title'] = $own_title ?? $item['title'];
                $item['icon'] = $own_icon ?? $item['icon'];
                $items[] = $item + ['sort' => $row['sort'], 'category' => $row['category'], 'note' => $row['note']];
                continue;
            }
            // Подстраница (звезда в page_header): метаданные — сохранённые
            // при закреплении; доступ проверит сам маршрут при переходе.
            // Но не страница сервиса, который стал невидим (сняли роль/архив):
            // иначе сохранённое название и ссылка продолжали бы показываться.
            if ( ! self::valid_href($href)) continue;
            $owner = self::owner_module($href);
            if (self::hidden_owner($owner, $catalog, $ctx)) continue;
            // Корень сервиса «в работе» (wip): название и иконка — из манифеста.
            $root = $owner !== NULL && rtrim((string) $owner['href'], '/') === rtrim($href, '/');
            $items[] = [
                'href' => $href,
                'title' => $own_title ?? ($root ? (string) $owner['title'] : $href),
                'icon' => $own_icon ?? ($root && (string) ($owner['icon'] ?? '') !== '' ? (string) $owner['icon'] : 'fas fa-star'),
                'nav_paths' => $root ? array_values(array_filter((array) ($owner['nav_paths'] ?? []), 'is_string')) : [],
                'sort' => $row['sort'],
                'category' => $row['category'],
                'note' => $row['note'],
            ];
        }
        return $items;
    }

    /**
     * Сохранить состояние Избранного из страницы управления (prx113):
     * порядок, переименование, иконка, категория, заметка.
     *
     * @param  int   $user_id
     * @param  array $list    упорядоченный список
     *                        [[href, title, icon, category, note], …]
     * @return string|NULL     NULL — ок, иначе человекочитаемая причина
     */
    public static function reorder(int $user_id, array $list): ?string
    {
        if ($user_id <= 0) return 'Требуется вход';

        try
        {
            foreach (array_values($list) as $i => $entry)
            {
                $entry = (array) $entry;
                $href = is_string($entry['href'] ?? NULL) ? (string) $entry['href'] : '';
                if ( ! self::valid_href($href)) return 'Некорректная ссылка: '.mb_substr($href, 0, 80);

                $title = mb_substr(trim((string) ($entry['title'] ?? '')), 0, 200);
                $icon = mb_substr(trim((string) ($entry['icon'] ?? '')), 0, 64);
                $icon = preg_match('/^[a-z0-9][a-z0-9 -]{0,63}$/i', $icon) ? $icon : NULL;
                $category = mb_substr(trim((string) ($entry['category'] ?? '')), 0, 80);
                $note = mb_substr(trim((string) ($entry['note'] ?? '')), 0, 300);

                DB::query(Database::UPDATE, 'UPDATE prx_110_favorites
                    SET title = :title, icon = :icon, category = :category, note = :note, sort = :sort
                    WHERE user_id = :uid AND href = :href')
                    ->parameters([
                        ':title' => $title !== '' ? $title : NULL,
                        ':icon' => $icon,
                        ':category' => $category !== '' ? $category : NULL,
                        ':note' => $note !== '' ? $note : NULL,
                        ':sort' => ($i + 1) * 10,
                        ':uid' => $user_id,
                        ':href' => $href,
                    ])->execute();
            }
        }
        catch (Exception $e)
        {
            Kohana::$log->add(Log::WARNING, 'prx110: favorites reorder не удался: :e', [':e' => $e->getMessage()]);
            return 'Таблица Избранного ещё без колонок порядка — примените миграцию prx110/012';
        }

        return NULL;
    }

    /** Идемпотентно установить явное состояние, а не переключать его. */
    public static function set($user_id, $href, $pinned, $ctx = NULL, $title = NULL, $icon = NULL)
    {
        $user_id = (int) $user_id;
        $href = is_string($href) ? Prx_Route::canonical_ui_href($href) : '';
        if ($user_id <= 0 OR ! self::valid_href($href)) return FALSE;

        // Метаданные страницы (для пинов вне каталога — подстраницы).
        $title = mb_substr(trim((string) $title), 0, 200);
        $icon = mb_substr(trim((string) $icon), 0, 64);
        $icon = preg_match('/^[a-z0-9][a-z0-9 -]{0,63}$/i', $icon) ? $icon : NULL;
        $title = $title !== '' ? $title : NULL;

        if ($pinned)
        {
            // Сервис каталога — только видимый текущей аудитории; метаданные
            // всегда свежие из каталога. Подстраница (звезда в page_header) —
            // любая внутренняя страница: доступ проверит сам её маршрут.
            $catalog = self::catalog_map($ctx);
            if (isset($catalog[$href]))
            {
                $title = $catalog[$href]['title'];
                $icon = $catalog[$href]['icon'];
            }
            else
            {
                $owner = self::owner_module($href);
                // Страница сервиса, к которому у пользователя нет доступа
                // (аудитория/ACL), неопубликованного или в архиве.
                if (self::hidden_owner($owner, $catalog, $ctx)) return FALSE;
                if ($owner !== NULL AND rtrim((string) $owner['href'], '/') === rtrim($href, '/'))
                {
                    $title = (string) $owner['title'];
                    $icon = (string) ($owner['icon'] ?? '') !== '' ? (string) $owner['icon'] : $icon;
                }
            }

            try
            {
                // Новый пин — в конец списка (шаг 10, как в меню).
                $sort = (int) (Prx_Db::one(
                    'SELECT COALESCE(max(sort), 0) + 10 AS s FROM prx_110_favorites WHERE user_id = :uid',
                    [':uid' => $user_id])['s'] ?? 10);
                DB::query(Database::UPDATE, 'INSERT INTO prx_110_favorites (user_id, href, title, icon, sort)
                    VALUES (:uid, :href, :title, :icon, :sort)
                    ON CONFLICT (user_id, href) DO UPDATE SET title = :title, icon = :icon')
                    ->parameters([':uid' => $user_id, ':href' => $href, ':title' => $title, ':icon' => $icon, ':sort' => $sort])->execute();
            }
            catch (Exception $e)
            {
                // Миграции 010/012 ещё не применены — пин без метаданных.
                Kohana::$log->add(Log::WARNING, 'prx110: favorites set без колонок (миграции 010/012?)');
                DB::query(Database::UPDATE, 'INSERT INTO prx_110_favorites (user_id, href)
                    VALUES (:uid, :href) ON CONFLICT (user_id, href) DO NOTHING')
                    ->parameters([':uid' => $user_id, ':href' => $href])->execute();
            }
        }
        else
        {
            // Можно удалить свою закладку даже после изменения её видимости.
            // Удаляем и сохранённый до миграции alias, который теперь выводится
            // как тот же канонический href.
            $stored_hrefs = DB::select('href')->from('prx_110_favorites')
                ->where('user_id', '=', $user_id)->execute()->as_array();
            foreach ($stored_hrefs as $stored_row)
            {
                $stored_href = (string) ($stored_row['href'] ?? '');
                if (Prx_Route::canonical_ui_href($stored_href) !== $href) continue;

                DB::delete('prx_110_favorites')->where('user_id', '=', $user_id)
                    ->where('href', '=', $stored_href)->execute();
            }
        }
        return TRUE;
    }

    /** Разметка активной закладки учитывает вложенные страницы и nav_paths. */
    public static function mark_active(array $items, $uri)
    {
        $path = rtrim((string) $uri, '/') ?: '/';
        $best = NULL;
        $length = -1;
        foreach ($items as $i => $item)
        {
            foreach (array_merge([(string) $item['href']], (array) ($item['nav_paths'] ?? [])) as $candidate)
            {
                $target = rtrim((string) $candidate, '/') ?: '/';
                if (($path === $target OR ($target !== '/' AND strpos($path, $target.'/') === 0))
                    AND strlen($target) > $length)
                {
                    $best = $i;
                    $length = strlen($target);
                }
            }
        }
        foreach ($items as $i => &$item)
        {
            $item['active'] = ($i === $best);
            $href = rtrim((string) $item['href'], '/') ?: '/';
            $item['aria_current'] = $item['active'] ? ($path === $href ? 'page' : 'location') : '';
        }
        unset($item);
        return $items;
    }

    /** Локальный адрес из манифеста, без протокольного URL и управляющих символов. */
    protected static function valid_href($href)
    {
        return is_string($href) AND $href !== '' AND strlen($href) <= 512
            AND $href !== '/prx110_catalog' AND $href[0] === '/' AND substr($href, 0, 2) !== '//'
            AND strpos($href, '\\') === FALSE AND preg_match('/[\x00-\x20\x7f]/', $href) !== 1;
    }

    /**
     * Сервис каталога, которому принадлежит адрес (см. hidden_owner).
     *
     * Владелец страницы (инвариант единого префикса модуля):
     *   1. первый сегмент /prxNNN, /prxNNN_index, /prxNNN_slug, /prxNNN/...;
     *   2. имя совпавшего маршрута prxNNN_* (короткие адреса /employee, /inbox);
     *   3. самый длинный совпавший href/nav_paths манифеста.
     * Страница без владельца (общий маршрут) — не сервис: доступ проверит маршрут.
     */
    /**
     * Сервис-владелец скрыт для Избранного: нет на витрине И не «в работе»
     * с доступом. Сервис в состоянии wip (ещё не одобрен в каталоге, напр.
     * beta) не показывается на /services, но его страницы уже работают для
     * тех, кого пускают аудитория и ACL, — закрепить их можно. Нет доступа,
     * unpublished (catalog:false / решение) и архив — нельзя.
     */
    protected static function hidden_owner(?array $owner, array $visible, $ctx = NULL): bool
    {
        if ($owner === NULL OR isset($visible[(string) $owner['href']])) return FALSE;

        return ! Service_Prx110_Catalog::open_in_progress($owner, $ctx === NULL ? Service_Prx110_Catalog::user_context() : $ctx);
    }

    protected static function owner_module(string $href): ?array
    {
        $path = rtrim((string) strtok($href, '?#'), '/') ?: '/';
        $modules = Service_Prx110_Catalog::modules();

        $id = preg_match('~^/prx(\d{3})(?:[_/]|$)~', $path, $m) ? (int) $m[1] : NULL;
        if ($id === NULL)
        {
            try
            {
                // new Request (не factory): без побочного Request::$initial.
                $found = Request::process(new Request(ltrim($path, '/')));
                if ($found AND preg_match('~^prx(\d{3})_~', (string) Route::name($found['route']), $m)) $id = (int) $m[1];
            }
            catch (Throwable $e)
            {
                // Неразбираемый адрес — дальше по манифестам.
            }
        }
        if ($id !== NULL)
        {
            foreach ($modules as $module)
            {
                if ((int) ($module['id'] ?? 0) === $id) return $module;
            }
            return NULL;
        }

        $owner = NULL;
        $length = -1;
        foreach ($modules as $module)
        {
            foreach (array_merge([(string) $module['href']], (array) ($module['nav_paths'] ?? [])) as $candidate)
            {
                $target = rtrim((string) $candidate, '/');
                if ($target === '' OR ! ($path === $target OR strpos($path, $target.'/') === 0)) continue;
                if (strlen($target) > $length) { $owner = $module; $length = strlen($target); }
            }
        }

        return $owner;
    }

    /** Только минимальные данные для sidebar, отфильтрованные каталогом. */
    protected static function catalog_map($ctx)
    {
        $map = [];
        foreach (Service_Prx110_Catalog::search_json($ctx)['items'] as $item)
        {
            $href = (string) ($item['href'] ?? '');
            if ( ! self::valid_href($href)) continue;
            $map[$href] = [
                'href' => $href,
                'title' => (string) ($item['title'] ?? ''),
                'icon' => (string) ($item['icon'] ?? ''),
                'nav_paths' => (array) ($item['nav_paths'] ?? []),
            ];
        }
        return $map;
    }
}
