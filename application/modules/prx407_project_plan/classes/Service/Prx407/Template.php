<?php defined('SYSPATH') or die('No direct script access.');

/** Шаблон в памяти запроса: строки форм, формулы и слова для поиска. */
final class Service_Prx407_Template
{
    public const CURRENT = 'plan-project-2026-11';
    public const PLATFORMS = ['civil' => 'Гражданский', 'military' => 'Военный', 'ground' => 'Наземный', 'sea' => 'Морской'];
    public const STAGES = [
        'pre_contract' => 'Предконтрактная подготовка', 'ep' => 'Эскизный проект', 'tp' => 'Технический проект',
        'rkd' => 'РКД / рабочий проект', 'lit_o' => 'Литера О', 'lit_o1' => 'Литера О1',
        'design_other' => 'Прочие работы КБ', 'tests' => 'Испытания', 'object_tests' => 'Испытания объекта',
    ];
    public const UNITS = ['norm_hour' => 'н.час', 'machine_hour' => 'маш.час', 'kilo_rub' => 'тыс. руб.', 'ratio' => '%'];

    /** @var array<string, self> */
    private static array $loaded = [];

    /**
     * @param array<string, array> $rows  row_key → строка
     * @param array<int, array{0:string,1:string,2:?string}> $terms итог, слагаемое, коэффициент
     */
    public function __construct(
        public readonly string $id,
        public readonly string $sha256,
        public readonly array $rows,
        public readonly array $terms,
    ) {}

    public static function get(string $id = self::CURRENT): self
    {
        if (isset(self::$loaded[$id])) return self::$loaded[$id];
        $head = Model_Prx407_Template::find($id);
        if ( ! $head) throw new Prx407_Error('template_unavailable', 503);

        $rows = [];
        foreach (Model_Prx407_Template::rows($id) as $row)
        {
            $row['platforms'] = json_decode((string) $row['platforms'], TRUE) ?: [];
            $row['is_placeholder'] = in_array($row['is_placeholder'], [TRUE, 't', '1', 1], TRUE);
            $row['sheet_row'] = $row['sheet_row'] === NULL ? NULL : (int) $row['sheet_row'];
            $rows[(string) $row['row_key']] = $row;
        }
        $terms = [];
        foreach (Model_Prx407_Template::terms($id) as $term)
            $terms[] = [(string) $term['row_key'], (string) $term['source_key'], (string) $term['factor_key'] ?: NULL];

        return self::$loaded[$id] = new self($id, (string) $head['source_sha256'], $rows, $terms);
    }

    /** Строки, куда пишутся значения: ввод и коэффициенты. */
    public static function is_editable(array $row): bool
    {
        return in_array($row['kind'], ['input', 'factor'], TRUE);
    }

    public static function is_calculated(array $row): bool
    {
        return in_array($row['kind'], ['total', 'reference'], TRUE);
    }

    /** Название с контекстом родителя: «ВВФ для гражданских ВС → КТ-160G → Повышенная температура». */
    public function path(string $key): string
    {
        $parts = [];
        for ($node = $this->rows[$key] ?? NULL; $node; $node = $this->rows[$node['parent_key'] ?? ''] ?? NULL)
            array_unshift($parts, (string) $node['title']);
        return implode(' → ', $parts);
    }
}
