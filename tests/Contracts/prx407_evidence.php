<?php
/** prx407: чанки, цитаты, единица у числа, факты, досье, ответы модели, книга XLSX. Без Kohana и БД. */
require __DIR__.'/../Support/prx407/bootstrap.php';
use Prx407_Check as T;

$d = static fn (string $v): int => Prx407_Decimal::parse($v);

// Числа: пробелы разрядов, запятая, даты и номера пунктов не склеиваются.
T::same([$d('2400000'), $d('3.1')], Prx407_Text::numbers('2 400 000 руб. или 3,1 млн'), 'разряды и дробь');
T::same([], Prx407_Text::numbers('п. 5.3.1.2'), 'номер пункта — не число');
T::same([$d('1200')], Prx407_Text::numbers("1\u{00A0}200"), 'неразрывный пробел');
T::same(TRUE, Prx407_Text::contains('Блок «АБВ» — основной', 'блок "абв" - основной'), 'кавычки и тире не важны');

// Чанки: порядок, без потерь и повторов, не больше 1000 токенов.
$paragraphs = [];
for ($i = 1; $i <= 120; $i++) $paragraphs[] = ['no' => $i, 'text' => str_repeat('слово ', 20 + $i % 37)];
$next = 1;
foreach (Prx407_Text::chunks($paragraphs) as $c)
{
    T::same($next, $c['first'], 'чанк продолжает предыдущий');
    T::same(TRUE, $c['tokens'] <= 1000, 'чанк не больше 1000 токенов');
    $next = $c['last'] + 1;
}
T::same(121, $next, 'все абзацы попали в чанки');

// Единица числа берётся из текста.
foreach ([
    ['Испытания: 360 тыс. руб.', '360', ['тыс. руб'], TRUE],
    ['Стоимость, руб.: 2400000', '2400000', ['руб'], FALSE],
    ['Вибрация 24 ч, шум 55', '55', [], FALSE],
    ['Трудоёмкость, н.час: 120 | Стоимость, тыс. руб.: 70', '120', ['н.час'], FALSE],
    ['Трудоёмкость, н.час: 120 | Стоимость, тыс. руб.: 70', '70', ['тыс. руб'], FALSE],
    ['55 условных единиц', '55', [], FALSE],
    ['Доля 15 %', '15', ['%'], TRUE],
] as [$text, $number, $units, $adjacent])
{
    $got = Prx407_Units::beside($text, $d($number));
    T::same([TRUE, $units, $adjacent], [$got['found'], $got['units'], $got['adjacent']], $text.' → '.$number);
}
T::same(FALSE, Prx407_Units::beside('Стоимость 70 руб.', $d('71'))['found'], 'числа нет');
T::same(TRUE, Prx407_Units::labels('Работа | Стоимость, тыс. руб.', 'krub'), 'шапка');
T::same(FALSE, Prx407_Units::labels('Работа | Стоимость, тыс. руб.', 'rub'), 'тыс. руб. — не руб.');
T::same(FALSE, Prx407_Units::labels('Шум: 90 тыс. руб.', 'krub'), 'единица чужого числа — не шапка');

// Факты: цитата из документа обязательна.
$texts = [1 => 'Заказчик: АО «Пример»', 2 => 'Вибрация: 24 ч', 3 => 'Шум'];
$fact = ['type' => 'customer', 'subject' => 'проект', 'value' => 'АО «Пример»', 'paragraph' => 1, 'quote' => 'Заказчик: АО «Пример»'];
T::same('АО «Пример»', Service_Prx407_Facts::check($fact, 1, $texts)['value'], 'факт принят');
T::same(NULL, Service_Prx407_Facts::check(['value' => 'ПАО «Другое»'] + $fact, 1, $texts), 'названия нет в источнике');
T::same(NULL, Service_Prx407_Facts::check(['quote' => 'Заказчик: ООО'] + $fact, 1, $texts), 'цитаты нет в источнике');
$duration = ['type' => 'duration', 'subject' => 'Вибрация', 'value' => '24', 'unit' => 'ч', 'paragraph' => 3, 'quote' => 'Вибрация: 24 ч'];
T::same(2, Service_Prx407_Facts::check($duration, 1, $texts)['paragraph'], 'якорь исправлен по цитате');
T::same(NULL, Service_Prx407_Facts::check(['value' => '25'] + $duration, 1, $texts), 'числа нет в цитате');
$a = Service_Prx407_Facts::check($duration, 1, $texts);
$b = Service_Prx407_Facts::check($duration, 2, $texts);
T::same($a['hash'], $b['hash'], 'одинаковый факт из двух документов — дубль');
$rivals = Service_Prx407_Facts::rivals([['id' => 1] + $a, ['id' => 2, 'value' => '30'] + $b]);
T::same(['d1:2|24', 'd2:2|30'], array_keys($rivals), 'разные числа об одном — конфликт у обоих');

// Ответы модели.
$source = ['d1' => [1 => ['text' => 'Работа | Стоимость, тыс. руб.', 'page' => 1, 'locator' => NULL], 2 => ['text' => 'Вибрация 120', 'page' => 1, 'locator' => NULL],
    3 => ['text' => 'Шум: 1 500 000 руб., исполнитель НИО-3', 'page' => 2, 'locator' => NULL], 4 => ['text' => 'Удар не проводится', 'page' => 2, 'locator' => NULL]]];
$checker = new Service_Prx407_Answers($source);
$row = ['key' => 'x', 'unit' => 'kilo_rub', 'title' => 'Испытания на удар'];
$answer = static fn (array $value, array $extra = []): array => $extra + ['applicable' => 'yes', 'basis' => ['ref' => '', 'quote' => ''], 'executor' => NULL,
    'values' => [$value + ['column' => 'system', 'ref' => 'd1:2', 'quote' => 'Вибрация 120', 'value' => '120', 'unit' => 'тыс. руб.', 'confidence' => 0.9]]];
$cell = static fn (array $value, array $extra = []): array => $checker->check($row, ['system', 'p1'], $answer($value, $extra))['cells']['system'];
T::same(['120', 'from_document'], [$cell([])['value'], $cell([])['state']], 'единица из шапки');
T::same([NULL, 'unit_unknown'], [$cell(['unit' => 'руб.'])['value'], $cell(['unit' => 'руб.'])['reason']], 'единица не та, что в шапке');
$noise = ['ref' => 'd1:3', 'quote' => 'Шум: 1 500 000 руб.', 'value' => '1500000', 'unit' => 'тыс. руб.'];
T::same(['1500', 'from_document'], [$cell($noise)['value'], $cell($noise)['state']], 'единица у числа важнее ответа модели');
T::same('quote_not_found', $cell(['value' => '121'])['reason'], 'числа нет в цитате');
T::same('low_confidence', $cell(['confidence' => 0.4])['reason'], 'низкая уверенность');
T::same('no_data', $cell(['column' => 'p7'])['reason'], 'чужой столбец отброшен');
T::same('НИО-3', $checker->check($row, ['system'], $answer($noise, ['executor' => 'НИО-3']))['executor'], 'исполнитель из источника');
T::same(NULL, $checker->check($row, ['system'], $answer($noise, ['executor' => 'КБ-1']))['executor'], 'исполнителя нет в источнике');
$no = ['applicable' => 'no', 'basis' => ['ref' => 'd1:4', 'quote' => 'Удар не проводится'], 'executor' => NULL, 'values' => []];
T::same(FALSE, $checker->check($row, ['system'], $no)['applicable'], 'неприменимо с основанием');
T::same(NULL, $checker->check($row, ['system'], ['basis' => ['ref' => 'd1:4', 'quote' => 'Не нужно']] + $no)['applicable'], 'неприменимо без основания — на проверку');
T::same(NULL, $checker->check(['title' => 'Испытания на шум'] + $row, ['system'], $no)['applicable'], 'отказ от другой работы');
T::same(NULL, $checker->check($row, ['system'], ['basis' => ['ref' => 'd1:2', 'quote' => 'Вибрация 120']] + $no)['applicable'], 'в цитате нет отказа');
T::same('invalid_answer', $checker->check($row, ['system'], NULL)['cells']['system']['reason'], 'ответа нет');

T::done('prx407_evidence');
