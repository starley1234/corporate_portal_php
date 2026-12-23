<?php defined('SYSPATH') or die('No direct script access.');

/** План для человека и API: статус, документ plan/v1, правка, версии. */
final class Service_Prx407_Plan
{
    private const MAX_CHANGES = 500;

    // ------------------------------------------------------------ чтение

    public function own(Prx_Principal $principal, int $id): array
    {
        Policy_Prx407_Plan::owner_id($principal);
        return Policy_Prx407_Plan::require_own($principal, $id > 0 ? Model_Prx407_Plan::find($id) : NULL);
    }

    public function recent(Prx_Principal $principal, int $limit = 20): array
    {
        return array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'title' => self::title($p, $p['name']), 'status' => $p['status'], 'version' => (int) $p['version'],
            'files' => (int) $p['files'], 'created_at' => self::time($p['created_at'])],
            Model_Prx407_Plan::recent(Policy_Prx407_Plan::owner_id($principal), max(1, min(100, $limit))));
    }

    public function status(Prx_Principal $principal, int $id): array
    {
        $plan = $this->own($principal, $id);
        $steps = array_fill_keys(['ingest', 'facts', 'fill'], ['total' => 0, 'done' => 0, 'failed' => 0]);
        foreach (Model_Prx407_Plan::step_counts($id) as $s)
        {
            $steps[$s['kind']]['total'] += (int) $s['n'];
            if ($s['status'] !== 'queued') $steps[$s['kind']][$s['status']] += (int) $s['n'];
        }
        $out = [
            'plan_id' => $id, 'status' => $plan['status'], 'title' => self::title($plan, Service_Prx407_Pipeline::dossier($plan)['name']['value'] ?? NULL),
            'version' => (int) $plan['version'], 'steps' => $steps,
            'files' => array_map(static fn (array $f): array => ['id' => 'd'.$f['no'], 'name' => $f['name'], 'status' => $f['status'],
                'pages' => $f['pages'] === NULL ? NULL : (int) $f['pages']] + ($f['error_code'] ? ['error' => ['code' => $f['error_code']]] : []), Model_Prx407_Plan::files($id)),
            'warnings' => $this->warnings($plan),
            'created_at' => self::time($plan['created_at']), 'updated_at' => self::time($plan['updated_at']), 'expires_at' => self::time($plan['expires_at']),
        ];
        if ($plan['status'] === 'failed') $out['error'] = ['code' => $plan['error_code'] ?: 'job_failed'];
        return $out;
    }

    /** plan/v1: текущий план или сохранённая версия. */
    public function document(Prx_Principal $principal, int $id, ?int $version = NULL): array
    {
        $plan = $this->own($principal, $id);
        if ($version !== NULL)
        {
            $saved = Model_Prx407_Sheet::version($id, $version) ?? throw new Prx407_Error('version_not_found', 404);
            return self::restore(json_decode((string) $saved['snapshot'], TRUE, 64, JSON_THROW_ON_ERROR));
        }
        if ( ! in_array($plan['status'], ['review', 'approved'], TRUE)) throw new Prx407_Error($plan['status'] === 'failed' ? 'plan_failed' : 'plan_not_ready', 409, ['status' => $plan['status']]);
        return $this->render($plan);
    }

    /** @return array{versions:array, edits:array} */
    public function history(Prx_Principal $principal, int $id): array
    {
        $this->own($principal, $id);
        return [
            'versions' => array_map(static fn (array $v): array => ['version' => (int) $v['version'], 'by' => (int) $v['created_by'], 'at' => self::time($v['created_at'])], Model_Prx407_Sheet::versions($id)),
            'edits' => array_map(static fn (array $e): array => ['by' => (int) $e['actor_id'], 'at' => self::time($e['created_at']), 'target' => $e['target'],
                'before' => $e['before_value'], 'after' => $e['after_value'], 'after_version' => (int) $e['version']], Model_Prx407_Sheet::edits($id, 200)),
        ];
    }

    private function render(array $plan): array
    {
        $id = (int) $plan['id'];
        $template = Service_Prx407_Template::get((string) $plan['template_id']);
        $dossier = Service_Prx407_Pipeline::dossier($plan);
        $columns = Service_Prx407_Dossier::columns($dossier);
        $keys = array_column($columns, 'key');
        $decisions = array_column(Model_Prx407_Sheet::rows($id), NULL, 'row_key');
        $cells = [];
        foreach (Model_Prx407_Sheet::cells($id) as $c) $cells[$c['row_key']][$c['col']] = $c;

        $excluded = [];
        foreach ($decisions as $key => $d) if ($d['applicable'] !== NULL && ! Service_Prx407_Pipeline::truth($d['applicable'])) $excluded[$key] = TRUE;
        // Значение, которое ждёт проверки, в итог не входит: сумма помечается неполной.
        $calculator = new Service_Prx407_Calculator($template);
        $totals = [];
        foreach ($keys as $col)
        {
            $values = [];
            foreach ($cells as $key => $row)
                if (isset($row[$col]) && in_array($row[$col]['state'], ['from_document', 'manual'], TRUE)) $values[$key] = Prx407_Decimal::parse($row[$col]['value']);
            $totals[$col] = $calculator->column($values, $excluded);
        }

        $rows = [];
        $counters = array_fill_keys(['from_document', 'manual', 'needs_review', 'empty', 'not_applicable'], 0);
        foreach ($template->rows as $key => $row)
        {
            $decision = $decisions[$key] ?? [];
            $out = [];
            if (Service_Prx407_Template::is_calculated($row))
                foreach ($keys as $col) $out[$col] = self::total($totals[$col][$key]);
            elseif (Service_Prx407_Template::is_editable($row))
                foreach ($keys as $col)
                {
                    $out[$col] = isset($excluded[$key]) ? ['value' => NULL, 'state' => 'not_applicable'] : self::cell($cells[$key][$col] ?? NULL);
                    $counters[$out[$col]['state']]++;
                }
            $rows[] = [
                'key' => $key, 'form' => $row['form'], 'code' => (string) $row['code'], 'title' => (string) ($decision['title'] ?? NULL ?: $row['title']), 'parent' => $row['parent_key'],
                'kind' => $row['kind'], 'unit' => $row['unit'], 'stage' => $row['stage'],
                'applicable' => isset($excluded[$key]) ? FALSE : (isset($decision['applicable']) ? TRUE : NULL),
                'executor' => $decision['executor'] ?? NULL ?: ($row['executor'] ?: NULL), 'cells' => (object) $out,
            ];
        }

        $fact = static fn (array $f): array => ['value' => $f['value'] ?? NULL, 'evidence' => self::evidence($f['evidence'] ?? [])];
        return [
            'schema' => 'plan/v1',
            'plan' => [
                'id' => $id, 'title' => self::title($plan, $dossier['name']['value'] ?? NULL), 'status' => $plan['status'], 'version' => (int) $plan['version'],
                'template' => ['id' => $template->id, 'sha256' => $template->sha256], 'updated_at' => self::time($plan['updated_at']),
                'approved' => $plan['status'] === 'approved' ? ['at' => self::time($plan['approved_at']), 'by' => (int) $plan['approved_by']] : NULL,
            ],
            'dossier' => [
                'status' => Service_Prx407_Pipeline::truth($plan['dossier_edited']) ? 'edited' : 'auto',
                'name' => $fact($dossier['name']), 'customer' => $fact($dossier['customer']), 'aircraft_type' => $fact($dossier['aircraft_type']),
                'platforms' => $dossier['platforms'], 'stages' => $dossier['stages'],
                'conversion' => [
                    'hours_per_day' => Prx407_Decimal::number(Prx407_Decimal::parse($dossier['conversion']['hours_per_day'])),
                    'norm_hours_per_person_hour' => Prx407_Decimal::number(Prx407_Decimal::parse($dossier['conversion']['norm_hours_per_person_hour'])),
                    'source' => $dossier['conversion']['source'],
                ],
            ],
            'columns' => $columns,
            'documents' => array_map(static fn (array $f): array => ['id' => 'd'.$f['no'], 'name' => $f['name'], 'sha256' => $f['sha256'], 'pages' => $f['pages'] === NULL ? NULL : (int) $f['pages']], Model_Prx407_Plan::files($id)),
            'rows' => $rows, 'counters' => $counters, 'warnings' => $this->warnings($plan),
        ];
    }

    /** Что из документов не попало в план. */
    private function warnings(array $plan): array
    {
        $out = Service_Prx407_Pipeline::json($plan['warnings']);
        foreach (Model_Prx407_Plan::files((int) $plan['id']) as $f)
            if ($f['status'] === 'failed') $out[] = ['code' => 'document_unread', 'document' => 'd'.$f['no'], 'reason' => (string) $f['error_code']];
        return $out;
    }

    private static function cell(?array $c): array
    {
        if ($c === NULL) return ['value' => NULL, 'state' => 'empty'];
        $out = ['value' => $c['value'] === NULL ? NULL : Prx407_Decimal::number(Prx407_Decimal::parse($c['value'])), 'state' => $c['state']];
        if ($c['reason'] !== NULL) $out['reason'] = $c['reason'];
        if ($c['confidence'] !== NULL) $out['confidence'] = (float) $c['confidence'];
        if ($c['source_value'] !== NULL) $out['source_value'] = $c['source_value'];
        if ($c['rule'] !== NULL) $out['rule'] = $c['rule'];
        $evidence = self::evidence(Service_Prx407_Pipeline::json($c['evidence']));
        if ($evidence !== []) $out['evidence'] = $evidence;
        return $out;
    }

    private static function total(array $t): array
    {
        if ( ! $t['applicable']) return ['value' => NULL, 'state' => 'not_applicable'];
        return ['value' => $t['value'] === NULL ? NULL : Prx407_Decimal::number($t['value']), 'state' => 'calculated', 'completeness' => $t['completeness'], 'missing' => $t['missing']];
    }

    /** Ссылка, которой в документах нет, наружу не выдаётся: проверять по ней нечего. */
    private static function evidence(array $items): array
    {
        $out = [];
        foreach ($items as $e)
        {
            if (empty($e['document']) || (int) ($e['paragraph'] ?? 0) < 1 || (string) ($e['quote'] ?? '') === '') continue;
            $item = ['document' => $e['document'], 'page' => $e['page'] ?? NULL, 'paragraph' => (int) $e['paragraph'], 'quote' => $e['quote'], 'verified' => (bool) $e['verified']];
            if ( ! empty($e['locator'])) $item['locator'] = $e['locator'];
            $out[] = $item;
        }
        return $out;
    }

    /** JSONB теряет порядок ключей и разницу {} и []: пустые cells возвращаются объектом. */
    private static function restore(array $document): array
    {
        foreach ($document['rows'] as $i => $row) $document['rows'][$i]['cells'] = (object) $row['cells'];
        return $document;
    }

    // ------------------------------------------------------------ правка

    /**
     * Правки строк и ячеек. Все или ни одной.
     *
     * @param array $changes [{row, column, value|null}] · [{row, column, accept:true}] · [{row, applicable|executor|title}]
     */
    public function edit(Prx_Principal $principal, int $id, $changes): array
    {
        $actor = Policy_Prx407_Plan::owner_id($principal);
        if ( ! is_array($changes) || ! array_is_list($changes) || $changes === []) throw new Prx407_Error('invalid_changes', 400);
        if (count($changes) > self::MAX_CHANGES) throw new Prx407_Error('too_many_changes', 413, ['max' => self::MAX_CHANGES]);
        Prx_Db::transaction(function () use ($principal, $id, $actor, $changes): void {
            $plan = $this->editable($principal, $id);
            $template = Service_Prx407_Template::get((string) $plan['template_id']);
            $columns = array_column(Service_Prx407_Dossier::columns(Service_Prx407_Pipeline::dossier($plan)), 'key');
            $cells = [];
            foreach (Model_Prx407_Sheet::cells($id) as $c) $cells[$c['row_key']][$c['col']] = $c;
            $rows = array_column(Model_Prx407_Sheet::rows($id), NULL, 'row_key');
            foreach ($changes as $i => $change)
            {
                $key = is_array($change) ? ($change['row'] ?? NULL) : NULL;
                $row = is_string($key) ? ($template->rows[$key] ?? NULL) : NULL;
                if ($row === NULL || ! Service_Prx407_Template::is_editable($row)) throw new Prx407_Error('invalid_row', 400, ['index' => $i]);
                if (array_key_exists('column', $change)) $this->edit_cell($plan, $actor, $row, $change, $columns, $cells, $i);
                else $this->edit_row($plan, $actor, $row, $change, $rows, $i);
            }
            Model_Prx407_Plan::reopen($id);
        });
        return $this->document($principal, $id);
    }

    private function edit_cell(array $plan, int $actor, array $row, array $change, array $columns, array &$cells, int $index): void
    {
        $id = (int) $plan['id'];
        [$key, $col] = [(string) $row['row_key'], $change['column']];
        if ( ! in_array($col, $columns, TRUE)) throw new Prx407_Error('invalid_column', 400, ['index' => $index]);
        $current = $cells[$key][$col] ?? NULL;
        $before = $current['value'] ?? NULL;
        if (($change['accept'] ?? FALSE) === TRUE)
        {
            if ($before === NULL) throw new Prx407_Error('nothing_to_accept', 409, ['index' => $index]);
            $value = Prx407_Decimal::parse($before);
        }
        elseif ( ! array_key_exists('value', $change)) throw new Prx407_Error('invalid_change', 400, ['index' => $index]);
        elseif ($change['value'] === NULL || $change['value'] === '') $value = NULL;
        else
        {
            $value = Prx407_Decimal::parse($change['value']);
            if ($value === NULL) throw new Prx407_Error('invalid_value', 400, ['index' => $index]);
        }

        // Источник остаётся у принятого числа; у введённого вручную источника нет.
        $evidence = $value !== NULL && $before !== NULL && $value === Prx407_Decimal::parse($before) ? Service_Prx407_Pipeline::json($current['evidence']) : [];
        if ($value === NULL) Model_Prx407_Sheet::delete_cell($id, $key, $col);
        else Model_Prx407_Sheet::save_cell($id, $key, $col, ['value' => Prx407_Decimal::text($value), 'state' => 'manual', 'evidence' => $evidence]);
        // Отметка «нет данных» относится ко всей строке: после ввода она не нужна.
        if ($value !== NULL)
            foreach ($cells[$key] ?? [] as $other => $cell)
                if ($other !== $col && $cell['reason'] !== NULL && $cell['value'] === NULL) Model_Prx407_Sheet::delete_cell($id, $key, $other);
        $cells[$key][$col] = ['value' => $value === NULL ? NULL : Prx407_Decimal::text($value), 'state' => 'manual', 'reason' => NULL, 'evidence' => $evidence];
        $before = $before === NULL ? NULL : Prx407_Decimal::text(Prx407_Decimal::parse($before));
        Model_Prx407_Sheet::log_edit($id, $actor, $key.':'.$col, $before, $value === NULL ? NULL : Prx407_Decimal::text($value), (int) $plan['version']);
    }

    private function edit_row(array $plan, int $actor, array $row, array $change, array &$rows, int $index): void
    {
        $id = (int) $plan['id'];
        $key = (string) $row['row_key'];
        $fields = array_intersect(['applicable', 'executor', 'title'], array_keys($change));
        if ($fields === []) throw new Prx407_Error('invalid_change', 400, ['index' => $index]);
        $current = $rows[$key] ?? ['applicable' => NULL, 'executor' => NULL, 'title' => NULL];
        $new = ['applicable' => $current['applicable'] === NULL ? NULL : Service_Prx407_Pipeline::truth($current['applicable']), 'executor' => $current['executor'], 'title' => $current['title']];
        foreach ($fields as $field)
        {
            $before = $new[$field];
            if ($field === 'applicable')
            {
                if ($change[$field] !== NULL && ! is_bool($change[$field])) throw new Prx407_Error('invalid_change', 400, ['index' => $index]);
                $new[$field] = $change[$field];
            }
            else
            {
                if ($field === 'title' && ! $row['is_placeholder']) throw new Prx407_Error('title_is_fixed', 400, ['index' => $index]);
                $new[$field] = Service_Prx407_Facts::text($change[$field], 300);
            }
            $show = static fn ($v): ?string => is_bool($v) ? ($v ? 'да' : 'нет') : $v;
            if ($before !== $new[$field]) Model_Prx407_Sheet::log_edit($id, $actor, $key.':'.$field, $show($before), $show($new[$field]), (int) $plan['version']);
        }
        Model_Prx407_Sheet::save_row($id, $key, $new['applicable'], $new['executor'], $new['title'], 'manual');
        $rows[$key] = $new;
    }

    /** Правка досье необязательна; она пересобирает план, сохраняя ручные значения. */
    public function edit_dossier(Prx_Principal $principal, int $id, $input): void
    {
        $actor = Policy_Prx407_Plan::owner_id($principal);
        if ( ! is_array($input) || array_diff(array_keys($input), ['name', 'customer', 'aircraft_type', 'platforms', 'stages', 'products', 'hours_per_day', 'norm_hours_per_person_hour']) !== [])
            throw new Prx407_Error('invalid_dossier', 400);
        Prx_Db::transaction(function () use ($principal, $id, $actor, $input): void {
            $plan = $this->editable($principal, $id);
            $old = Service_Prx407_Pipeline::dossier($plan);
            $new = Service_Prx407_Dossier::edited($old, $input);
            $changed = FALSE;
            foreach (['name', 'customer', 'aircraft_type', 'platforms', 'stages', 'products', 'conversion'] as $field)
            {
                [$before, $after] = [self::brief($field, $old[$field]), self::brief($field, $new[$field])];
                if ($before === $after) continue;
                $changed = TRUE;
                Model_Prx407_Sheet::log_edit($id, $actor, 'dossier:'.$field, $before, $after, (int) $plan['version']);
            }
            if ( ! $changed) return;
            Model_Prx407_Plan::set_dossier($id, $new, TRUE);
            $this->move_columns($id, $old, $new);
            Model_Prx407_Plan::reopen($id);
            (new Service_Prx407_Pipeline)->refill(Model_Prx407_Plan::lock($id));
        });
    }

    /** Изделия переставили или убрали: ручные значения идут за названием изделия, а не за номером столбца. */
    private function move_columns(int $id, array $old, array $new): void
    {
        $target = array_column(Service_Prx407_Dossier::columns($new), 'key', 'title');
        $source = array_column(Service_Prx407_Dossier::columns($old), 'title', 'key');
        $manual = array_filter(Model_Prx407_Sheet::cells($id), static fn (array $c): bool => $c['col'] !== 'system' && $c['state'] === 'manual');
        Model_Prx407_Sheet::delete_columns_except($id, ['system']);
        foreach ($manual as $c)
        {
            $col = $target[$source[$c['col']] ?? ''] ?? NULL;
            if ($col !== NULL) Model_Prx407_Sheet::save_cell($id, $c['row_key'], $col, ['value' => $c['value'], 'state' => 'manual', 'evidence' => Service_Prx407_Pipeline::json($c['evidence'])]);
        }
    }

    /** Подтверждение: неизменяемый снимок plan/v1 с номером версии. */
    public function approve(Prx_Principal $principal, int $id): int
    {
        $actor = Policy_Prx407_Plan::owner_id($principal);
        return Prx_Db::transaction(function () use ($principal, $id, $actor): int {
            $plan = $this->editable($principal, $id);
            if ($plan['status'] === 'approved') return (int) $plan['version'];
            $version = (int) $plan['version'] + 1;
            Model_Prx407_Plan::set_approved($id, $version, $actor, Service_Prx407_Limits::get('approved_ttl_hours'));
            Model_Prx407_Sheet::insert_version($id, $version, Model_Prx407_Plan::json($this->render(Model_Prx407_Plan::lock($id))), $actor);
            return $version;
        });
    }

    public function delete(Prx_Principal $principal, int $id): void
    {
        $this->own($principal, $id);
        (new Service_Prx407_Pipeline)->purge($id);
    }

    private function editable(Prx_Principal $principal, int $id): array
    {
        $plan = Policy_Prx407_Plan::require_own($principal, Model_Prx407_Plan::lock($id));
        if ( ! in_array($plan['status'], ['review', 'approved'], TRUE)) throw new Prx407_Error('plan_busy', 409, ['status' => $plan['status']]);
        return $plan;
    }

    private static function brief(string $field, array $value): ?string
    {
        if (in_array($field, ['name', 'customer', 'aircraft_type'], TRUE)) return $value['value'] ?? NULL;
        if ($field === 'products') $value = array_column($value, 'title');
        if ($field === 'conversion') unset($value['source']);
        return Model_Prx407_Plan::json($value);
    }

    private static function title(array $plan, ?string $name): string
    {
        return mb_substr((string) $plan['title'] ?: ((string) $name ?: 'План № '.$plan['id']), 0, 300, 'UTF-8');
    }

    private static function time($value): string
    {
        return gmdate('c', strtotime((string) $value));
    }
}
