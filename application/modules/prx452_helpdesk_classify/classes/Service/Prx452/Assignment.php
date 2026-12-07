<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Ответ модели → выбранные категории. «Модель предлагает, код распоряжается»:
 * воркер присылает для среза только НОМЕР варианта (1..N), название берётся
 * из входа клиента. Выдуманная категория физически не попадает в ответ.
 *
 *   picks: [{"slice_id": 6, "option": 5}, ...]
 *   → [{"slice_id": 6, "slice_name": "Тип запроса по смыслу", "selected_category": "Поддержка"}, ...]
 *
 * Порядок ответа — порядок срезов во входе. Неизвестный срез, номер вне
 * диапазона и повтор среза игнорируются (берётся первый допустимый выбор);
 * срез с единственным вариантом заполняется без модели.
 */
final class Service_Prx452_Assignment
{
    /**
     * @param list<array{id: int, name: string, categories: list<string>}> $slices
     * @return array{assigned: list<array>, missing: list<int>}
     */
    public static function build(array $slices, $picks): array
    {
        $chosen = [];
        foreach (is_array($picks) ? $picks : [] as $pick)
        {
            if ( ! is_array($pick)) continue;
            $slice_id = $pick['slice_id'] ?? NULL;
            $option = $pick['option'] ?? NULL;
            if ( ! is_int($slice_id) || ! is_int($option) || isset($chosen[$slice_id])) continue;
            $chosen[$slice_id] = $option;
        }

        $assigned = [];
        $missing = [];
        foreach ($slices as $slice)
        {
            $categories = $slice['categories'];
            $option = count($categories) === 1 ? 1 : ($chosen[$slice['id']] ?? 0);
            if ($option < 1 || $option > count($categories))
            {
                $missing[] = $slice['id'];
                continue;
            }
            $assigned[] = [
                'slice_id' => $slice['id'],
                'slice_name' => $slice['name'],
                'selected_category' => $categories[$option - 1],
            ];
        }
        return ['assigned' => $assigned, 'missing' => $missing];
    }
}
