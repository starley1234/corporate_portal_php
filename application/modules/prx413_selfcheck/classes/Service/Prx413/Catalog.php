<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Список модулей для страницы: что вообще можно проверить и что отмечено.
 *
 * Источник — манифесты подключённых модулей (Manifest::all()), поэтому новый
 * модуль появляется в списке сам, без правки этого файла. `default` из реестра
 * задаёт начальное состояние галочки; сохранённый выбор администратора
 * (`prx_413_selections`) важнее.
 */
class Service_Prx413_Catalog
{
    /** Глубокие проверки из config/prx413_registry.php: модуль => описание. */
    public static function registry(): array
    {
        $config = Kohana::$config->load('prx413_registry');
        $modules = $config ? $config->get('modules') : [];

        return is_array($modules) ? $modules : [];
    }

    /**
     * Модули платформы и состояние их галочек.
     *
     * @return array{modules: array<int, array>, selections_ready: bool}
     */
    public static function snapshot(): array
    {
        $selections_ready = TRUE;
        try
        {
            $selected = Model_Prx413_Selfcheck::selections();
        }
        catch (Throwable $e)
        {
            // Таблиц ещё нет (миграция не применена) — страница должна открыться.
            $selected = [];
            $selections_ready = FALSE;
        }

        $registry = self::registry();
        $modules = [];

        foreach (Manifest::all() as $name => $manifest)
        {
            // Библиотеки (llm, cookie_consent) карточки не имеют и не проверяются постранично.
            if (($manifest['kind'] ?? 'module') === 'library' OR ! isset($manifest['id']))
            {
                continue;
            }

            $deep = (array) ($registry[$name]['checks'] ?? []);
            $generic = Service_Prx413_Probe::generic_checks($name, (array) $manifest);

            $modules[] = [
                'name'    => $name,
                'id'      => (int) $manifest['id'],
                'title'   => (string) ($manifest['title'] ?? $name),
                'short'   => (string) ($manifest['short'] ?? ''),
                'status'  => (string) ($manifest['status'] ?? ''),
                'deep'    => $deep !== [],
                'checks'  => count($generic) + count($deep),
                'enabled' => array_key_exists($name, $selected)
                    ? (bool) $selected[$name]
                    : (bool) ($registry[$name]['default'] ?? FALSE),
            ];
        }

        usort($modules, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return ['modules' => $modules, 'selections_ready' => $selections_ready];
    }
}
