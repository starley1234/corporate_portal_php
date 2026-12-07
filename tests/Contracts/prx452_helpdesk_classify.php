<?php
/**
 * prx452: вход классификации и сборка ответа без БД, Kohana и модели.
 *
 * Проверяет: проверку тела запроса (коды и поля ошибок, лимиты, ticket_id
 * строкой, срезы по умолчанию, битый UTF-8), отпечаток для идемпотентности,
 * 41 срез по умолчанию из config/prx452_slices.php и главное правило модуля —
 * категория в ответе берётся только из входа клиента по номеру варианта.
 * Приём результата воркера на настоящих prx120/PostgreSQL проверяет
 * tests/Smoke/Prx452ClassifyResultTest.php.
 */
if (!defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');
$root = dirname(__DIR__, 2);
$module = $root.'/application/modules/prx452_helpdesk_classify';

require_once $root.'/application/classes/Prx/DomainError.php';
foreach (['Prx452/Error', 'Service/Prx452/Request', 'Service/Prx452/Assignment'] as $class)
{
    require $module.'/classes/'.$class.'.php';
}

$n = 0;
function verify452($ok, string $what = '') { global $n; $n++; if (!$ok) throw new RuntimeException('prx452 contract mismatch #'.$n.($what !== '' ? ' ('.$what.')' : '')); }
function error452(string $code, int $status, callable $fn, array $details = []): void
{
    try { $fn(); verify452(FALSE, 'expected '.$code); }
    catch (Prx452_Error $e)
    {
        verify452($e->getMessage() === $code && $e->getCode() === $status, $code.' got '.$e->getMessage().'/'.$e->getCode());
        foreach ($details as $key => $value) verify452(($e->details()[$key] ?? NULL) === $value, $code.' details.'.$key);
    }
}

$limits = ['max_content_chars' => 50, 'max_slices' => 3, 'max_categories' => 3, 'max_label_chars' => 20];
$slices = [
    ['id' => 6, 'name' => 'Тип запроса', 'categories' => ['Настройка ПО', 'Поддержка']],
    ['id' => 30, 'name' => '  Тип   ПО ', 'categories' => ['1C ERP', 'CRM', 'Helpdesk']],
    ['id' => 99, 'name' => 'Один', 'categories' => ['Единственный']],
];
$body = fn (array $ticket, $s = 'absent') => $s === 'absent'
    ? ['ticket_data' => $ticket] : ['ticket_data' => $ticket, 'category_slices' => $s];
$norm = fn ($b, ?callable $d = NULL) => Service_Prx452_Request::normalize($b, $limits, $d);

// Успешная нормализация: пробелы в названиях схлопнуты, управляющие символы вычищены.
$in = $norm($body(['ticket_id' => 42, 'content' => "  Не работает\x00 1С \n"], $slices));
verify452($in['ticket_id'] === 42 && $in['content'] === "Не работает 1С", 'content cleaned');
verify452($in['category_slices'][1]['name'] === 'Тип ПО', 'label collapsed');
verify452($norm($body(['ticket_id' => '17', 'content' => 'x'], $slices))['ticket_id'] === 17, 'digit string id');
verify452($norm($body(['ticket_id' => 0, 'content' => 'x'], $slices))['ticket_id'] === 0, 'zero id');

// Срезы по умолчанию — когда поле не передано или null; пустой список — ошибка, а не «по умолчанию».
$defaults = fn () => [['id' => 1, 'name' => 'D', 'categories' => ['a', 'b']]];
verify452($norm($body(['ticket_id' => 1, 'content' => 'x']), $defaults)['category_slices'][0]['name'] === 'D', 'defaults absent');
verify452($norm($body(['ticket_id' => 1, 'content' => 'x'], NULL), $defaults)['category_slices'][0]['name'] === 'D', 'defaults null');
error452('category_slices_required', 400, fn () => $norm($body(['ticket_id' => 1, 'content' => 'x'])));
error452('invalid_category_slices', 400, fn () => $norm($body(['ticket_id' => 1, 'content' => 'x'], []), $defaults), ['reason' => 'non_empty_array_required']);

// Ошибки тела и заявки.
error452('invalid_json', 400, fn () => $norm('строка'));
error452('invalid_json', 400, fn () => $norm([1, 2]));
error452('ticket_data_required', 400, fn () => $norm(['category_slices' => $slices]), ['field' => 'ticket_data']);
foreach ([NULL, -1, 1.5, '0017', '12a', '', ' 1', '01x', TRUE, '9999999999999999999'] as $bad_id)
{
    error452('invalid_ticket_id', 400, fn () => $norm($body(['ticket_id' => $bad_id, 'content' => 'x'], $slices)), ['field' => 'ticket_data.ticket_id']);
}
error452('content_required', 400, fn () => $norm($body(['ticket_id' => 1, 'content' => " \n\t "], $slices)));
error452('content_required', 400, fn () => $norm($body(['ticket_id' => 1, 'content' => 5], $slices)));
error452('invalid_encoding', 400, fn () => $norm($body(['ticket_id' => 1, 'content' => "abc\xC3\x28"], $slices)), ['field' => 'ticket_data.content']);
verify452(mb_strlen($norm($body(['ticket_id' => 1, 'content' => str_repeat('я', 50)], $slices))['content']) === 50, 'limit in chars, not bytes');
error452('content_too_large', 413, fn () => $norm($body(['ticket_id' => 1, 'content' => str_repeat('я', 51)], $slices)), ['max_chars' => 50]);

// Ошибки срезов: поле указывает на конкретный элемент.
$bad = function (array $s, string $field, string $reason) use ($norm, $body) {
    error452('invalid_category_slices', 400, fn () => $norm($body(['ticket_id' => 1, 'content' => 'x'], $s)), ['field' => $field, 'reason' => $reason]);
};
$bad([['id' => '1', 'name' => 'a', 'categories' => ['x']]], 'category_slices[0].id', 'non_negative_integer_required');
$bad([['id' => 1, 'name' => 'a', 'categories' => ['x']], ['id' => 1, 'name' => 'b', 'categories' => ['y']]], 'category_slices[1].id', 'duplicate_id');
$bad([['id' => 1, 'name' => ' ', 'categories' => ['x']]], 'category_slices[0].name', 'non_empty_string_required');
$bad([['id' => 1, 'name' => str_repeat('n', 21), 'categories' => ['x']]], 'category_slices[0].name', 'non_empty_string_required');
$bad([['id' => 1, 'name' => 'a', 'categories' => []]], 'category_slices[0].categories', 'non_empty_array_required');
$bad([['id' => 1, 'name' => 'a', 'categories' => ['x' => 'y']]], 'category_slices[0].categories', 'non_empty_array_required');
$bad([['id' => 1, 'name' => 'a', 'categories' => ['x', 7]]], 'category_slices[0].categories[1]', 'non_empty_string_required');
$bad([['id' => 1, 'name' => 'a', 'categories' => ['x', ' x ']]], 'category_slices[0].categories[1]', 'duplicate_category');
$bad([['id' => 1, 'name' => "\xFF", 'categories' => ['x']]], 'category_slices[0].name', 'non_empty_string_required');
$bad(['строка'], 'category_slices[0]', 'object_required');
error452('too_many_slices', 400, fn () => $norm($body(['ticket_id' => 1, 'content' => 'x'], array_fill(0, 4, $slices[0]))), ['max' => 3]);
error452('too_many_categories', 400, fn () => $norm($body(['ticket_id' => 1, 'content' => 'x'],
    [['id' => 1, 'name' => 'a', 'categories' => ['a', 'b', 'c', 'd']]])), ['field' => 'category_slices[0].categories']);

// Отпечаток: одинаков для одинакового нормализованного входа, иной — для иного.
$a = $norm($body(['ticket_id' => 1, 'content' => ' x '], $slices));
$b = $norm($body(['ticket_id' => '1', 'content' => 'x'], $slices));
verify452(Service_Prx452_Request::fingerprint($a) === Service_Prx452_Request::fingerprint($b), 'fingerprint stable');
verify452(Service_Prx452_Request::fingerprint($a) !== Service_Prx452_Request::fingerprint(['ticket_id' => 2] + $a), 'fingerprint differs');
verify452(preg_match('/\A[0-9a-f]{64}\z/', Service_Prx452_Request::fingerprint($a)) === 1, 'sha256 hex');

// Срезы по умолчанию: 41 штука, проходят собственную проверку при штатных лимитах.
$default_slices = require $module.'/config/prx452_slices.php';
$checked = Service_Prx452_Request::slices($default_slices, ['max_content_chars' => 20000, 'max_slices' => 100, 'max_categories' => 50, 'max_label_chars' => 200]);
verify452(count($checked) === 41 && array_column($checked, 'id') === range(1, 41), '41 default slices');
verify452($checked[5]['name'] === 'Тип запроса по смыслу', 'slice 6 name');
verify452($checked === $default_slices, 'defaults are already canonical');

// Сборка ответа: категория — только по номеру из входа клиента, порядок — порядок срезов.
$s = $in['category_slices'];
$r = Service_Prx452_Assignment::build($s, [['slice_id' => 30, 'option' => 3], ['slice_id' => 6, 'option' => 2]]);
verify452($r['missing'] === [], 'complete');
verify452($r['assigned'] === [
    ['slice_id' => 6, 'slice_name' => 'Тип запроса', 'selected_category' => 'Поддержка'],
    ['slice_id' => 30, 'slice_name' => 'Тип ПО', 'selected_category' => 'Helpdesk'],
    ['slice_id' => 99, 'slice_name' => 'Один', 'selected_category' => 'Единственный'],
], 'assignment shape and order');
// Выдумка модели не проходит: номер вне диапазона, строка вместо номера, чужой срез, имя категории вместо номера.
$r = Service_Prx452_Assignment::build($s, [
    ['slice_id' => 6, 'option' => 0], ['slice_id' => 6, 'option' => 2], ['slice_id' => 30, 'option' => 4],
    ['slice_id' => 777, 'option' => 1], ['slice_id' => 30, 'option' => '1'], ['slice_id' => 30, 'selected_category' => 'Взлом'], 'мусор',
]);
verify452($r['missing'] === [6, 30], 'out of range / foreign / non-int are missing; first pick for a slice wins');
verify452(array_column($r['assigned'], 'selected_category') === ['Единственный'], 'single-option slice filled without model');
verify452(Service_Prx452_Assignment::build($s, 'не список')['missing'] === [6, 30], 'garbage picks');
verify452(Service_Prx452_Assignment::build($s, [['slice_id' => 6, 'option' => 1], ['slice_id' => 6, 'option' => 2], ['slice_id' => 30, 'option' => 1]])['assigned'][0]['selected_category'] === 'Настройка ПО', 'duplicate slice: first wins');

echo "prx452 helpdesk classify contract: $n checks OK\n";
