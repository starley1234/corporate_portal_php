<?php defined('SYSPATH') or die('No direct script access.');

/**
 * XML-выгрузка спецификации для внешнего API: ProductSpecification →
 * Header / BillOfMaterials → Section → Item (SubComponents — состав сборки).
 *
 * Одна точка правды для XML и JSON-зеркала: document() строит дерево
 * массивов, render() рендерит его через {@see Prx400_Xml}. JSON-экспорт
 * (Export::json) берёт из него header и sections, поэтому форматы не
 * расходятся по полям.
 *
 * Что важно по данным:
 *  - Header собирается из реквизитов, сохранённых разбором (math.header:
 *    designation/name/document_type/status/mass + подписанты). Чего в
 *    документе нет — остаётся пустым/null, НЕ додумывается из workflow-статуса
 *    спецификации (он отдельный атрибут workflowStatus корня);
 *  - Author/Reviewer — роли основной надписи («Разраб.», «Пров.»), а не
 *    пользователи портала: подписи в тексте OCR не подтверждаются (signed NULL);
 *  - Item несёт catalogMatched — производный признак «позиция найдена в НСИ»
 *    (catalog_id/код), его не надо выводить из статуса проверки;
 *  - раздел, унаследованный с прошлого листа, виден явно: Section@source и
 *    Item@sectionSource = inherited (флаг section_inherited в API строк).
 */
final class Service_Prx400_Xml {

    public const XMLNS = 'urn:prx:spec:1';

    /** Роли основной надписи → Author/Reviewer (регистр и сокращения — в Match::normalize). */
    private const AUTHOR_ROLES = ['разраб', 'разработал', 'составил', 'исполнитель'];
    private const REVIEWER_ROLES = ['пров', 'проверил', 'н контр', 'нормоконтрол', 'утв', 'утвердил', 'согласовал'];

    /**
     * Header документа (+ исходные подписанты). Пустые поля — честные null/'':
     * «в документе не напечатано», а не «не разобрали».
     */
    public static function header(array $spec, array $rows = []): array
    {
        $math = self::math($spec);
        $raw = is_array($math['header'] ?? NULL) ? $math['header'] : [];
        $people = is_array($raw['people'] ?? NULL) ? $raw['people'] : [];
        $author = self::person($people, self::AUTHOR_ROLES);
        $reviewer = self::person($people, self::REVIEWER_ROLES);
        $mass = Service_Prx400_Checks::number($raw['mass'] ?? NULL);
        $mass_unit = strtolower((string) ($raw['mass_unit'] ?? ''));

        return [
            'designation' => self::first_text([$raw['designation'] ?? NULL, $spec['spec_number'] ?? NULL], 64),
            'name' => self::first_text([$raw['name'] ?? NULL], 255),
            'spec_number' => self::first_text([$raw['spec_number'] ?? NULL, $spec['spec_number'] ?? NULL], 64),
            'document_type' => self::first_text([$raw['document_type'] ?? NULL], 64) ?: 'Спецификация',
            'status' => self::first_text([$raw['status'] ?? NULL], 64),
            'workflow_status' => (string) ($spec['status'] ?? ''),
            'mass' => ($mass !== NULL AND $mass >= 0) ? $mass : NULL,
            'mass_unit' => in_array($mass_unit, ['kg', 'g', 't'], TRUE) ? $mass_unit : ($mass !== NULL ? 'kg' : NULL),
            'author' => $author['name'] ?? '',
            'author_role' => $author['role'] ?? '',
            'reviewer' => $reviewer['name'] ?? '',
            'reviewer_role' => $reviewer['role'] ?? '',
            'people' => array_values(array_map(static fn ($p): array => [
                'role' => (string) ($p['role'] ?? ''),
                'name' => (string) ($p['name'] ?? ''),
                'signed' => NULL,
            ], $people)),
        ];
    }

    /**
     * Позиции → разделы → дерево состава.
     *
     * $items — результат Export::position() (row_id/parent_row_id/section/...).
     * Раздел — последовательность строк с одинаковым section: раздел,
     * повторённый на новом листе, остаётся одним разделом; пустой section —
     * Section без имени (name=""). Вложенность — по parent_row_id; ребёнок без
     * родителя в выгрузке (правка/удаление) становится позицией верхнего уровня,
     * чтобы не пропасть из BOM.
     */
    public static function sections(array $items): array
    {
        $by_id = [];
        foreach ($items as $item)
        {
            $id = (int) ($item['row_id'] ?? 0);
            if ($id > 0) $by_id[$id] = $item;
        }
        $children = [];
        $top = [];
        foreach ($items as $item)
        {
            $parent = (int) ($item['parent_row_id'] ?? 0);
            if ($parent > 0 AND isset($by_id[$parent]) AND $parent !== (int) ($item['row_id'] ?? 0))
            {
                $children[$parent][] = $item;
                continue;
            }
            $top[] = $item;
        }

        $sections = [];
        $index = [];
        foreach ($top as $item)
        {
            $name = (string) ($item['section'] ?? '');
            $inherited = (string) ($item['section_source'] ?? 'document') === 'inherited';
            // Новый раздел — только при смене имени; продолжение с прошлого
            // листа того же раздела клеится к нему (one Section per name).
            $key = $name;
            if ( ! isset($index[$key]))
            {
                $index[$key] = count($sections);
                $sections[] = ['name' => $name, 'source' => 'document', 'from_page' => NULL, 'items' => []];
            }
            $target = &$sections[$index[$key]];
            if ($inherited AND $target['source'] === 'document' AND $target['items'] !== [])
            {
                $target['source'] = 'inherited';
                $target['from_page'] = self::first_page($target['items']);
            }
            $target['items'][] = self::with_children($item, $children);
            unset($target);
        }

        return $sections;
    }

    /** Полный документ: заголовок, разделы, служебные блоки JSON-схемы. */
    public static function document(array $spec, array $rows): array
    {
        $json = Service_Prx400_Export::json($spec, $rows);

        return [
            'header' => self::header($spec, $rows),
            'sections' => self::sections($json['positions']),
            'meta' => $json['meta'],
            'document_metadata' => $json['document_metadata'],
            'parse_warnings' => $json['parse_warnings'],
            'audit' => $json['audit'],
        ];
    }

    /** XML документа (ProductSpecification) по контракту /prx400_specflow/api-docs. */
    public static function render(array $spec, array $rows): string
    {
        $doc = self::document($spec, $rows);
        $h = $doc['header'];
        $header = Prx400_Xml::node('Header', [
            'designation' => $h['designation'],
            'name' => $h['name'],
            'documentType' => $h['document_type'],
            'specificationNumber' => $h['spec_number'],
            'status' => $h['status'],
        ], array_values(array_filter([
            $h['author'] !== '' ? Prx400_Xml::node('Author', ['role' => $h['author_role']], [], $h['author']) : NULL,
            $h['reviewer'] !== '' ? Prx400_Xml::node('Reviewer', ['role' => $h['reviewer_role']], [], $h['reviewer']) : NULL,
            $h['mass'] !== NULL ? Prx400_Xml::node('Mass', ['unit' => $h['mass_unit']], [], Prx400_Xml::scalar($h['mass'])) : NULL,
        ])));

        $sections = [];
        foreach ($doc['sections'] as $section)
        {
            $attributes = ['name' => $section['name']];
            if ($section['source'] === 'inherited')
            {
                $attributes['source'] = 'inherited';
                if ($section['from_page'] !== NULL) $attributes['fromPage'] = (string) $section['from_page'];
            }
            $sections[] = Prx400_Xml::node('Section', $attributes,
                array_map([self::class, 'item_node'], $section['items']));
        }

        $root = Prx400_Xml::node('ProductSpecification', [
            'xmlns' => self::XMLNS,
            'specificationId' => Prx400_Xml::scalar($doc['meta']['spec_id']),
            'workflowStatus' => $h['workflow_status'],
            'template' => $doc['meta']['template_id'],
            'generated' => date('c'),
        ], array_merge([
            $header,
            Prx400_Xml::node('BillOfMaterials', [], $sections),
        ], array_map(static fn (string $w): array => Prx400_Xml::node('ParseWarning', ['code' => $w]), $doc['parse_warnings'])));

        return Prx400_Xml::render($root);
    }

    // ------------------------------------------------------------------

    /** Item (+ SubComponents для сборки). */
    public static function item_node(array $item): array
    {
        $code = (string) ($item['catalog_code'] ?? '');
        $attributes = [
            'row' => Prx400_Xml::scalar($item['row_id'] ?? NULL),
            'position' => (string) ($item['position'] ?? ''),
            'line' => $item['line_number'] !== NULL ? (string) (int) $item['line_number'] : '',
            'level' => (string) (int) ($item['level'] ?? 0),
            'parentRow' => $item['parent_row_id'] !== NULL ? (string) (int) $item['parent_row_id'] : '',
            'file' => (string) (int) ($item['file_no'] ?? 1),
            'page' => $item['page'] !== NULL ? (string) (int) $item['page'] : '',
            'quantity' => $item['quantity'] !== NULL ? Prx400_Xml::scalar($item['quantity']) : '',
            'unit' => (string) ($item['unit'] ?? ''),
            'okeiUnitCode' => (string) ($item['okei_unit_code'] ?? ''),
            'unitPrice' => $item['unit_price'] !== NULL ? Prx400_Xml::scalar($item['unit_price']) : '',
            'totalPrice' => $item['total_price'] !== NULL ? Prx400_Xml::scalar($item['total_price']) : '',
            'codeDoc' => (string) ($item['code_doc'] ?? ''),
            // Найдено ли в справочнике НСИ — то, что спрашивают приёмники.
            'catalogMatched' => Prx400_Xml::scalar((bool) ($item['in_catalog'] ?? FALSE)),
            'catalogCode' => $code,
            'catalogName' => (string) ($item['standard_name'] ?? ''),
            'matchScore' => $item['match_score'] !== NULL ? Prx400_Xml::scalar($item['match_score']) : '',
            'matchVia' => (string) ($item['match_via'] ?? ''),
            'verificationStatus' => (string) ($item['verification_status'] ?? ''),
            'origin' => (string) ($item['origin'] ?? 'parsed'),
            'sectionSource' => (string) ($item['section_source'] ?? 'document'),
            'section' => (string) ($item['section'] ?? ''),
        ];
        $warnings = array_values(array_filter((array) ($item['warnings'] ?? []), 'is_string'));

        return Prx400_Xml::node('Item', $attributes, array_values(array_filter([
            Prx400_Xml::node('Name', [], [], (string) ($item['raw_text'] ?? '')),
            $code !== '' ? Prx400_Xml::node('Catalog', ['code' => $code, 'name' => (string) ($item['standard_name'] ?? '')], [],
                $code) : NULL,
            $warnings !== [] ? Prx400_Xml::node('Warnings',
                [], array_map(static fn (string $w): array => Prx400_Xml::node('Warning', ['code' => $w]), $warnings)) : NULL,
            ! empty($item['children']) ? Prx400_Xml::node('SubComponents',
                [], array_map([self::class, 'item_node'], $item['children'])) : NULL,
        ])));
    }

    /** Позиция + вложенные дети (рекурсивно, глубина ограничена 8 уровнями BOM). */
    private static function with_children(array $item, array $children, int $depth = 0): array
    {
        $id = (int) ($item['row_id'] ?? 0);
        $kids = [];
        if ($depth < 8 AND $id > 0 AND ! empty($children[$id]))
        {
            foreach ($children[$id] as $child) $kids[] = self::with_children($child, $children, $depth + 1);
        }
        $item['children'] = $kids;

        return $item;
    }

    private static function first_page(array $items): ?int
    {
        foreach ($items as $item)
        {
            if (isset($item['page']) AND (int) $item['page'] > 0) return max(1, (int) $item['page']);
            foreach ((array) ($item['children'] ?? []) as $child)
            {
                $page = self::first_page([$child]);
                if ($page !== NULL) return $page;
            }
        }

        return NULL;
    }

    private static function person(array $people, array $roles): array
    {
        foreach ($people as $person)
        {
            // «Разраб.» → «разраб»: точки — разделители, хвост отбрасываем.
            $role = trim(explode(' ', Service_Prx400_Match::normalize((string) ($person['role'] ?? '')))[0]);
            $name = trim((string) ($person['name'] ?? ''));
            if ($name === '') continue;
            foreach ($roles as $needle)
            {
                if ($role !== '' AND str_starts_with($role, $needle))
                {
                    return ['role' => (string) ($person['role'] ?? ''), 'name' => $name];
                }
            }
        }

        return [];
    }

    private static function first_text(array $values, int $max): string
    {
        foreach ($values as $value)
        {
            $text = trim((string) ($value ?? ''));
            if ($text !== '') return mb_substr($text, 0, $max);
        }

        return '';
    }

    /** math спецификации: JSON-строка из БД или готовый массив (тесты/экспорт). */
    private static function math(array $spec): array
    {
        $math = $spec['math'] ?? [];
        if (is_string($math)) $math = json_decode($math, TRUE);

        return is_array($math) ? $math : [];
    }
}
