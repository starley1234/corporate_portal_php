<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Досье из фактов. Отдельного запроса к LLM нет: значения выбирает код по числу
 * упоминаний и сохраняет цитату. Человек правит досье, если оно неверно; конвейер его не ждёт.
 */
final class Service_Prx407_Dossier
{
    public const MAX_PRODUCTS = 9;
    private const PLATFORMS = [
        'military' => '/военн|гособоронзаказ|\bмо рф\b|минобороны|гост рв|\bвп мо\b/u',
        'civil' => '/граждан|\bап-?2[0-9]\b|кт-160|do-160|кт-178|do-178|росавиац/u',
        'ground' => '/наземн|бронетехник|автомобильн/u',
        'sea' => '/морск|корабел|корабл|судостро|подводн/u',
    ];
    private const STAGES = [
        'pre_contract' => '/предконтракт|техническ\w* предложени|техпредложени/u',
        'ep' => '/эскизн|\bэп\b|\bэтп\b/u',
        'tp' => '/техническ\w* проект|\bтп\b|\bэтп\b|эскизно-техническ/u',
        'rkd' => '/рабоч\w* (конструкторск|проект|документац)|\bркд\b|\bрп\b/u',
        'lit_o1' => '/лит\w*\.? ?"?[оo]1/u',
        'lit_o' => '/лит\w*\.? ?"?[оo](?![\w1])/u',
        'tests' => '/испытан/u',
    ];

    public static function build(array $facts, string $title = ''): array
    {
        $dossier = ['name' => self::best($facts, 'project_name'), 'customer' => self::best($facts, 'customer'), 'aircraft_type' => self::best($facts, 'aircraft_type')];
        if ($title !== '') $dossier['name'] = ['value' => $title, 'evidence' => [], 'alternatives' => []];
        $dossier['platforms'] = self::tags($facts, 'platform', self::PLATFORMS);
        $dossier['stages'] = self::tags($facts, 'stage', self::STAGES);
        $dossier['products'] = self::products($facts);
        $dossier['conversion'] = Prx407_Units::DEFAULTS + ['source' => 'default'];
        return $dossier;
    }

    /** Чаще упомянутое, при равенстве — раньше встреченное. */
    private static function best(array $facts, string $type): array
    {
        $groups = [];
        foreach ($facts as $fact)
        {
            if ($fact['type'] !== $type) continue;
            $key = Prx407_Text::normalize((string) $fact['value']);
            $groups[$key] ??= ['value' => $fact['value'], 'mentions' => 0, 'evidence' => []];
            $groups[$key]['mentions'] += (int) $fact['mentions'];
            if (count($groups[$key]['evidence']) < 3) $groups[$key]['evidence'][] = self::evidence($fact);
        }
        if ($groups === []) return ['value' => NULL, 'evidence' => [], 'alternatives' => []];
        $groups = array_values($groups);
        usort($groups, static fn ($a, $b) => $b['mentions'] <=> $a['mentions']); // PHP 8: сортировка устойчива
        return ['value' => $groups[0]['value'], 'evidence' => $groups[0]['evidence'], 'alternatives' => array_slice(array_column($groups, 'value'), 1, 5)];
    }

    private static function tags(array $facts, string $type, array $patterns): array
    {
        $found = [];
        foreach ($facts as $fact)
        {
            if ($fact['type'] !== $type) continue;
            $text = Prx407_Text::normalize($fact['value'].' '.$fact['quote']);
            foreach ($patterns as $tag => $pattern) if (preg_match($pattern, $text)) $found[$tag] = TRUE;
        }
        return array_values(array_filter(array_keys($patterns), static fn (string $tag): bool => isset($found[$tag])));
    }

    private static function products(array $facts): array
    {
        $out = [];
        foreach ($facts as $fact)
        {
            if ($fact['type'] !== 'product') continue;
            $key = Prx407_Text::normalize((string) $fact['value']);
            $designation = preg_match('/\p{Lu}{4}\.\d{6}\.\d{3}(?:-\d{2,3})?/u', $fact['value'].' '.$fact['quote'], $m) ? $m[0] : NULL;
            $out[$key] ??= ['title' => (string) $fact['value'], 'designation' => $designation, 'evidence' => [self::evidence($fact)]];
        }
        return array_values($out);
    }

    public static function evidence(array $fact): array
    {
        return ['document' => 'd'.$fact['file_no'], 'page' => isset($fact['page']) ? (int) $fact['page'] : NULL, 'paragraph' => (int) $fact['paragraph'], 'locator' => $fact['locator'] ?? NULL,
             'quote' => mb_substr((string) $fact['quote'], 0, 1000, 'UTF-8'), 'verified' => TRUE];
    }

    /** @return array<int, array{key:string, kind:string, title:string, designation:?string}> */
    public static function columns(array $dossier): array
    {
        $columns = [['key' => 'system', 'kind' => 'system', 'title' => 'Система', 'designation' => NULL]];
        foreach (array_slice($dossier['products'] ?? [], 0, self::MAX_PRODUCTS) as $i => $product)
            $columns[] = ['key' => 'p'.($i + 1), 'kind' => 'product', 'title' => mb_substr((string) $product['title'], 0, 300, 'UTF-8'), 'designation' => $product['designation'] ?? NULL];
        return $columns;
    }

    /**
     * Неприменимость, которую решает код: чужой вид техники или этап, которого нет в проекте.
     * Пустой список в досье ничего не исключает.
     */
    public static function excludes(array $dossier, array $row): bool
    {
        $platforms = $dossier['platforms'] ?? [];
        if ($platforms !== [] && $row['platforms'] !== [] && array_intersect($platforms, $row['platforms']) === []) return TRUE;
        $design = array_intersect($dossier['stages'] ?? [], ['ep', 'tp', 'rkd', 'lit_o', 'lit_o1']);
        return $design !== [] && in_array($row['stage'], ['ep', 'tp', 'rkd', 'lit_o', 'lit_o1'], TRUE) && ! in_array($row['stage'], $design, TRUE);
    }

    /** Досье из формы или API: проверка и приведение. */
    public static function edited(array $current, array $input): array
    {
        $out = $current;
        foreach (['name', 'customer', 'aircraft_type'] as $field)
        {
            if ( ! array_key_exists($field, $input)) continue;
            $value = Service_Prx407_Facts::text($input[$field], 1000);
            if ($value !== ($current[$field]['value'] ?? NULL)) $out[$field] = ['value' => $value, 'evidence' => [], 'alternatives' => []];
        }
        foreach (['platforms' => array_keys(Service_Prx407_Template::PLATFORMS), 'stages' => array_keys(Service_Prx407_Template::STAGES)] as $field => $allowed)
        {
            if ( ! array_key_exists($field, $input)) continue;
            if ( ! is_array($input[$field]) || array_diff($input[$field], $allowed) !== []) throw new Prx407_Error('invalid_dossier', 400, ['field' => $field]);
            $out[$field] = array_values(array_intersect($allowed, $input[$field]));
        }
        if (array_key_exists('products', $input))
        {
            if ( ! is_array($input['products']) || count($input['products']) > self::MAX_PRODUCTS) throw new Prx407_Error('invalid_dossier', 400, ['field' => 'products']);
            $known = array_column($current['products'] ?? [], NULL, 'title');
            $out['products'] = [];
            foreach ($input['products'] as $title)
            {
                $title = Service_Prx407_Facts::text($title, 300);
                if ($title !== NULL) $out['products'][] = $known[$title] ?? ['title' => $title, 'designation' => NULL, 'evidence' => []];
            }
        }
        foreach (['hours_per_day' => 24, 'norm_hours_per_person_hour' => 100] as $field => $max)
        {
            if ( ! array_key_exists($field, $input)) continue;
            $value = Prx407_Decimal::parse($input[$field]);
            if ( ! $value || $value > $max * Prx407_Decimal::SCALE) throw new Prx407_Error('invalid_dossier', 400, ['field' => $field]);
            if (Prx407_Decimal::text($value) !== ($current['conversion'][$field] ?? NULL)) $out['conversion']['source'] = 'dossier';
            $out['conversion'][$field] = Prx407_Decimal::text($value);
        }
        return $out;
    }
}
