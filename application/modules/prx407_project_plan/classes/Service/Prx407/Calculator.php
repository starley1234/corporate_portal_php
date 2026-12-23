<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Итоги плана по формулам шаблона. Без БД, LLM и float.
 *
 * Неизвестное не становится нулём: итог складывает известное и сообщает, скольких
 * значений ввода не хватает. Неприменимые и незаполненные свободные строки не участвуют.
 */
final class Service_Prx407_Calculator
{
    /** @var array<string, array<int, array{0:string,1:?string}>> итог → слагаемые */
    private array $terms = [];

    public function __construct(private readonly Service_Prx407_Template $template)
    {
        foreach ($template->terms as [$total, $source, $factor]) $this->terms[$total][] = [$source, $factor];
    }

    /**
     * @param array<string, ?int> $values   row_key → десятитысячные или NULL (один столбец)
     * @param array<string, bool> $excluded row_key → TRUE, если строка неприменима
     * @return array<string, array{value:?int, applicable:bool, completeness:string, missing:int}>
     */
    public function column(array $values, array $excluded = []): array
    {
        $memo = $out = [];
        foreach ($this->template->rows as $key => $row)
        {
            if ( ! Service_Prx407_Template::is_calculated($row)) continue;
            $sum = $this->evaluate((string) $key, $values, $excluded, $memo, []);
            $out[$key] = [
                'value' => $sum['value'],
                'applicable' => ! $sum['excluded'],
                'completeness' => $sum['value'] === NULL ? 'empty' : ($sum['missing'] ? 'partial' : 'complete'),
                'missing' => count($sum['missing']),
            ];
        }
        return $out;
    }

    /** @return array{value:?int, excluded:bool, missing:array<string, TRUE>} */
    private function evaluate(string $key, array $values, array $excluded, array &$memo, array $path): array
    {
        if (isset($memo[$key])) return $memo[$key];
        if (isset($path[$key])) throw new LogicException('prx407: цикл в формулах шаблона: '.$key);
        $row = $this->template->rows[$key] ?? throw new LogicException('prx407: нет строки '.$key);
        $out = ['value' => NULL, 'excluded' => FALSE, 'missing' => []];

        if ( ! empty($excluded[$key])) $out['excluded'] = TRUE;
        elseif ( ! isset($this->terms[$key]))
        {
            $value = $values[$key] ?? NULL;
            if ($value !== NULL) $out['value'] = $value;
            elseif ($row['is_placeholder']) $out['excluded'] = TRUE;
            else $out['missing'][$key] = TRUE;
        }
        else
        {
            $out['excluded'] = TRUE;
            foreach ($this->terms[$key] as [$source, $factor])
            {
                $part = $this->evaluate($source, $values, $excluded, $memo, $path + [$key => TRUE]);
                if ($part['excluded']) continue;
                $out['excluded'] = FALSE;
                $out['missing'] += $part['missing'];
                if ($part['value'] === NULL) continue;
                $value = $part['value'];
                if ($factor !== NULL && $value !== 0)
                {
                    $ratio = $this->evaluate($factor, $values, $excluded, $memo, $path + [$key => TRUE]);
                    if ($ratio['excluded']) continue;
                    $out['missing'] += $ratio['missing'];
                    if ($ratio['value'] === NULL) continue;
                    $value = Prx407_Decimal::mul($value, $ratio['value']);
                }
                $out['value'] = ($out['value'] ?? 0) + $value;
                if ($out['value'] > Prx407_Decimal::MAX) throw new Prx407_Error('value_out_of_range', 422);
            }
        }

        return $memo[$key] = $out;
    }
}
