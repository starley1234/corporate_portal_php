<?php
/** prx407: расчёт итогов и приведение единиц — без БД и LLM. */
require __DIR__.'/../Support/prx407/bootstrap.php';
use Prx407_Check as T;

$d = static fn ($v): int => Prx407_Decimal::parse($v) ?? throw new LogicException("не число: $v");
$t = static fn (?int $v): ?string => $v === NULL ? NULL : Prx407_Decimal::text($v);

// --- Числа
foreach (['1 234,5' => '1234.5', "1\u{00A0}234\u{00A0}567" => '1234567', '0,1' => '0.1', '12.34567' => '12.3457', '0' => '0', '7' => '7'] as $in => $out)
    T::same($out, $t(Prx407_Decimal::parse((string) $in)), "разбор «{$in}»");
foreach (['', '-5', '1,2,3', '1e5', 'abc', '12 34', '9999999999999', NULL, NAN, []] as $bad)
    T::same(NULL, Prx407_Decimal::parse($bad), 'не число: '.json_encode($bad, JSON_PARTIAL_OUTPUT_ON_ERROR));
T::same('0.3', $t($d('0.1') + $d('0.2')), 'десятичная сумма точна');
T::same('30.03', $t(Prx407_Decimal::mul($d('100.1'), $d('0.3'))), 'умножение');
T::same(12, Prx407_Decimal::number($d('12')), 'целое в JSON — целое');
T::same(12.5, Prx407_Decimal::number($d('12,5')), 'дробное в JSON');
T::throws('value_out_of_range', static fn () => Prx407_Decimal::mul(Prx407_Decimal::MAX, Prx407_Decimal::MAX), 'переполнение не заворачивается');

// --- Единицы
$cases = [
    ['1200000', 'руб.', 'kilo_rub', '1200', NULL], ['1,2', 'млн руб.', 'kilo_rub', '1200', NULL], ['350', 'тыс. руб.', 'kilo_rub', '350', NULL],
    ['90', 'мин.', 'machine_hour', '1.5', NULL], ['2', 'суток', 'machine_hour', '48', NULL], ['16', 'маш.-ч', 'machine_hour', '16', NULL],
    ['3', 'смены', 'machine_hour', '24', 'hours_per_day'], ['120', 'н/ч', 'norm_hour', '120', NULL], ['120', 'нормо-часов', 'norm_hour', '120', NULL],
    ['120', 'чел.-ч', 'norm_hour', '120', 'norm_hours_per_person_hour'], ['10', 'чел.-дн.', 'norm_hour', '80', 'hours_per_day'],
    ['50', '%', 'ratio', '0.5', NULL], ['0,5', '', 'ratio', '0.5', NULL],
];
foreach ($cases as [$value, $unit, $target, $want, $rule])
{
    $got = Prx407_Units::convert($d($value), $unit, $target);
    T::same([$want, NULL, $rule], [$t($got['value']), $got['reason'], $got['rule']], "$value $unit → $target");
}
foreach ([['5', 'шт.', 'norm_hour'], ['5', '', 'norm_hour'], ['5', 'руб.', 'norm_hour'], ['5', 'маш.ч', 'norm_hour'], ['5', 'н.час', 'kilo_rub'], ['50', '', 'ratio'], ['5', 'чел.-ч', 'machine_hour']] as [$value, $unit, $target])
    T::same('unit_unknown', Prx407_Units::convert($d($value), $unit, $target)['reason'], "$value «{$unit}» в $target не переводится");
T::same('60', $t(Prx407_Units::convert($d('10'), 'чел-дней', 'norm_hour', ['hours_per_day' => '7,5', 'norm_hours_per_person_hour' => '0,8'])['value']), 'правила досье');

// --- Итоги
$template = prx407_template();
$calc = new Service_Prx407_Calculator($template);
$inputs = array_filter($template->rows, static fn (array $r): bool => Service_Prx407_Template::is_editable($r));

// Всё известно: каждая строка = 1, коэффициенты 0,5 / 0,3 / 0,2.
$values = array_map(static fn (): int => $d('1'), $inputs);
$values['tests.factor.engineer'] = $d('0.5'); $values['tests.factor.methodologist'] = $d('0.3'); $values['tests.factor.designer'] = $d('0.2');
$r = $calc->column($values);
$expect = [
    'design.1' => '9', 'design.2.1' => '8', 'design.2.2' => '13', 'design.2.3' => '14', 'design.2' => '46',
    'tests.5.1.1' => '8', 'tests.5.1.3' => '27', 'tests.5.1.4' => '57', 'tests.labour.5.1.4' => '57', 'tests.labour.5.1' => '98',
    'tests.5.3.2' => '16', 'tests.5.3' => '20', 'tests.5.4' => '7', 'design.6.3' => '7', 'design.6.3.4' => '1',
    'summary.labour' => '160', 'summary.machine' => '98', 'summary.money' => '26',
];
foreach ($expect as $key => $want) T::same([$want, 'complete', 0], [$t($r[$key]['value']), $r[$key]['completeness'], $r[$key]['missing']], "итог $key");

// Ничего не известно: NULL, а не ноль.
$r = $calc->column([]);
foreach ($r as $key => $cell) T::same([NULL, 'empty'], [$cell['value'], $cell['completeness']], "$key без данных");
T::same(5, $r['design.1.1']['missing'], 'сколько не хватает');

// Частично: сумма известного + число пропусков; введённый ноль — это данные.
$r = $calc->column(['design.1.1.1' => $d('40'), 'design.1.1.2' => 0]);
T::same(['40', 'partial', 3], [$t($r['design.1.1']['value']), $r['design.1.1']['completeness'], $r['design.1.1']['missing']], 'частичный итог');

// Неприменимое не считается пропуском.
$military = [];
foreach ($template->rows as $key => $row) if ($row['platforms'] === ['military']) $military[$key] = TRUE;
$r = $calc->column($values, $military);
T::same([FALSE, NULL, 0], [$r['tests.5.1.4']['applicable'], $r['tests.5.1.4']['value'], $r['tests.5.1.4']['missing']], 'блок военных ВС неприменим');
T::same(['41', 'complete'], [$t($r['tests.labour.5.1']['value']), $r['tests.labour.5.1']['completeness']], 'трудоёмкость без военного блока');

// Длительность есть, коэффициента нет — трудоёмкость неизвестна, а не ноль.
$r = $calc->column(['tests.5.1.1.1' => $d('10')]);
T::same([NULL, 'empty'], [$r['tests.labour.5.1.1']['value'], $r['tests.labour.5.1.1']['completeness']], 'нет коэффициентов');
$r = $calc->column(['tests.5.1.1.1' => $d('10'), 'tests.factor.engineer' => $d('0,5')]);
T::same(['5', 'partial'], [$t($r['tests.labour.5.1.1']['value']), $r['tests.labour.5.1.1']['completeness']], 'один коэффициент из трёх');
T::same('10', $t($r['summary.machine']['value']), 'маш.час считаются без коэффициентов');

// Дубль строки 5.1.4.29 на итог не влияет; свободная строка без значения — не пропуск.
$r = $calc->column($values + ['tests.5.1.4.29' => $d('1000')]);
T::same('57', $t($r['tests.5.1.4']['value']), 'дубль не считается');
$only = $calc->column(['design.2.6.1' => $d('1'), 'design.2.6.2' => $d('1'), 'design.2.6.3' => $d('1')]);
T::same(['3', 'complete'], [$t($only['design.2.6']['value']), $only['design.2.6']['completeness']], 'пустые строки «….» не мешают полноте');

$cyclic = new Service_Prx407_Template('x', str_repeat('0', 64), ['a' => ['kind' => 'total', 'is_placeholder' => FALSE], 'b' => ['kind' => 'total', 'is_placeholder' => FALSE]], [['a', 'b', NULL], ['b', 'a', NULL]]);
try { (new Service_Prx407_Calculator($cyclic))->column([]); T::same(TRUE, FALSE, 'цикл должен быть найден'); }
catch (LogicException $e) { T::same(TRUE, TRUE, 'цикл найден'); }

T::done('prx407_calculator');
