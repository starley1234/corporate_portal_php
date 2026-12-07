<?php
/**
 * Контракт prx400_specflow: XML/JSON-выгрузка внешнего API (без БД).
 *
 *  - Header изделия: designation/name/documentType/status/mass + Author/Reviewer
 *    из ролей основной надписи; workflow-статус спецификации в Header НЕ попадает;
 *  - Item: catalogMatched = «найдено в НСИ» (производный признак), sectionSource;
 *  - Section: группировка по разделу, наследование с прошлого листа (source=inherited);
 *  - XML: экранирование, недопустимые символы OCR, стабильный пролог, SubComponents;
 *  - Prx400_Format: ?format сильнее Accept, Accept: application/xml → XML,
 *    неизвестный ?format → 400 invalid_format, оболочка <Response> для ошибок;
 *  - JSON-экспорт содержит те же header/sections (форматы не расходятся).
 *
 * PHP CLI: php tests/Contracts/prx400_xml_contract.php
 */
if (!defined('SYSPATH')) define('SYSPATH', dirname(__DIR__, 2).'/system/');

function check(bool $condition, string $message = 'contract violated'): void
{
    if ( ! $condition) {
        $at = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line'] ?? 0;
        fwrite(defined('STDERR') && is_resource(STDERR) ? STDERR : fopen('php://stderr', 'w'), 'FAIL line '.$at.': '.$message."\n");
        exit(1);
    }
}

function check_error(callable $fn, string $code, int $status): void
{
    try {
        $fn();
    } catch (Prx_DomainError $e) {
        check($e->getMessage() === $code, 'код ошибки: '.$e->getMessage().' вместо '.$code);
        check($e->getCode() === $status, 'HTTP-статус '.$code.': '.$e->getCode());
        return;
    }
    check(FALSE, 'ожидалась ошибка '.$code);
}

$root = dirname(__DIR__, 2);
$module = $root.'/application/modules/prx400_specflow';

// ---- Заглушки инфраструктуры: контроллер не поднимаем, БД нет.
class Kohana { public static $config; }
class ContractConfig
{
    private array $data;
    public function __construct(array $data) { $this->data = $data; }
    public function load($name) { return $this; }
    public function get($key) { return $this->data[$key] ?? NULL; }
}
class Log { const ERROR = 3; const WARNING = 4; const INFO = 6; }
class Log_Plain { public static function event($level, $message, array $values = NULL) {} }
class Model_Prx400_Template { public static function all(): array { return []; } }

/** Поддельный Request: только query()/headers(), которые читает Prx400_Format. */
if ( ! class_exists('Request')) { class Request {} }
class ContractRequest extends Request
{
    private array $query;
    private array $headers;
    public function __construct(array $query = [], array $headers = []) { $this->query = $query; $this->headers = $headers; }
    public function query($key = NULL, $value = NULL) { return $key === NULL ? $this->query : ($this->query[$key] ?? NULL); }
    public function headers($key = NULL, $value = NULL) { return $key === NULL ? $this->headers : ($this->headers[$key] ?? NULL); }
}

require $root.'/application/classes/Prx/DomainError.php';
require $module.'/classes/Prx400/Error.php';
require $module.'/classes/Prx400/Messages.php';
require $module.'/classes/Prx400/Check.php';
require $module.'/classes/Prx400/Xml.php';
foreach (['Limits', 'Templates', 'Match', 'Checks', 'Pipeline', 'Specs', 'Export', 'Xml'] as $class) {
    require $module.'/classes/Service/Prx400/'.$class.'.php';
}
$format_class_file = $module.'/classes/Prx400/Format.php';
check(is_file($format_class_file), 'Prx400_Format follows Kohana autoload path classes/Prx400/Format.php');
require $format_class_file;
Kohana::$config = new ContractConfig(require $module.'/config/prx400_specflow.php');

// ---- Согласование формата
$neg = static fn (array $query, array $headers = []) => Prx400_Format::negotiate(new ContractRequest($query, $headers));
check($neg([]) === 'json', 'без format и Accept — JSON (обратная совместимость)');
check($neg(['format' => 'XML']) === 'xml', 'format не зависит от регистра');
check($neg(['format' => 'xml'], ['Accept' => 'application/json']) === 'xml', '?format сильнее Accept');
check($neg([], ['Accept' => 'application/xml']) === 'xml', 'Accept: application/xml');
check($neg([], ['Accept' => 'text/xml; q=0.9, */*; q=0.1']) === 'xml', 'text/xml');
check($neg([], ['Accept' => 'application/json, application/xml']) === 'json', 'первый из перечисленных');
check($neg([], ['Accept' => 'application/xml, application/json']) === 'xml', 'первый из перечисленных (xml)');
check($neg([], ['Accept' => '*/*']) === 'json', 'Accept: */* — JSON по умолчанию');
check($neg([], ['Accept' => 'text/html']) === 'json', 'неизвестный Accept не ломает ответ');
check_error(static fn () => $neg(['format' => ['xml']]), 'invalid_field', 400);
check_error(static fn () => $neg(['format' => 'csv']), 'invalid_format', 400);
check_error(static fn () => $neg(['format' => 'yaml']), 'invalid_format', 400);

// ---- XML-райтер: экранирование, управляющие символы, запрещённые имена
check(Prx400_Xml::escape('Гайка & <болт> "калёный"') === 'Гайка &amp; &lt;болт&gt; &quot;калёный&quot;', 'экранирование');
$evil = Prx400_Xml::render(Prx400_Xml::node('x', [], [], "a\0b\x07c\x1F &xxe; ]]>"));
check(strpos($evil, "\0") === FALSE && strpos($evil, "\x07") === FALSE, 'управляющие символы вырезаны');
check(strpos($evil, '&amp;xxe;') !== FALSE, 'сущность из текста не раскрывается');
check(strpos($evil, ']]&gt;') !== FALSE, ']]> экранирован (иначе парсер оборвёт CDATA-подобный текст)');
check(Prx400_Xml::scalar(12.30) === '12.3' && Prx400_Xml::scalar(TRUE) === 'true' && Prx400_Xml::scalar(NULL) === '');
try { Prx400_Xml::node('bad name'); check(FALSE, 'имя элемента с пробелом должно падать'); }
catch (InvalidArgumentException $e) { check(TRUE); }

// ---- Данные: спецификация с разделами, сборкой и унаследованным разделом
$spec = [
    'id' => 42, 'status' => 'review', 'template_id' => 'spec_pto_standard_v1', 'template_title' => 'Спецификация',
    'spec_number' => 'АБВГ.301412.001', 'department' => 'ПТО', 'original_name' => 'scan.pdf', 'parse_mode' => 'ocr',
    'pages' => 3, 'text_sha256' => str_repeat('a', 64), 'updated_at' => '2026-12-01 10:00:00',
];
$math = [
    'metadata' => [['file_no' => NULL, 'page' => NULL, 'title' => 'Корпус', 'designation' => 'АБВГ.301412.001',
        'people' => [['role' => 'Разраб.', 'name' => 'Иванов И.И.', 'signed' => NULL]]]],
    'warnings' => ['catalog_stale'],
    'header' => [
        'designation' => 'АБВГ.301412.001', 'name' => 'Корпус прибора в сборе', 'spec_number' => 'АБВГ.301412.001',
        'document_type' => 'Спецификация', 'status' => 'Утверждено', 'mass' => 1.45, 'mass_unit' => 'kg',
        'people' => [['role' => 'Разраб.', 'name' => 'Иванов И.И.', 'signed' => NULL],
                     ['role' => 'Пров.', 'name' => 'Петров П.П.', 'signed' => NULL]],
    ],
];
$spec['math'] = json_encode($math, JSON_UNESCAPED_UNICODE);
$rows = [
    ['seq' => 0, 'id' => 10, 'pos' => 1, 'pos_path' => '1', 'level' => 0, 'section' => 'Детали', 'section_source' => 'document',
     'page' => 1, 'raw_name' => 'Основание & <корпус>', 'code_doc' => 'АБВГ.301412.002', 'qty' => 1.0, 'unit' => 'шт',
     'unit_price' => 1200.0, 'total_price' => 1200.0, 'flags' => [], 'status' => 'ok',
     'match' => ['catalog_id' => 5, 'code' => 'NSI-0005', 'name' => 'Основание корпуса', 'score' => 0.97, 'via' => 'code']],
    ['seq' => 1, 'id' => 11, 'pos' => 1, 'pos_path' => '1.1', 'level' => 1, 'parent_id' => 10, 'section' => 'Детали',
     'section_source' => 'document', 'page' => 1, 'raw_name' => 'Втулка распорная', 'code_doc' => '', 'qty' => 4.0, 'unit' => 'шт',
     'unit_price' => NULL, 'total_price' => NULL, 'flags' => [], 'status' => 'new', 'match' => NULL],
    ['seq' => 2, 'id' => 12, 'pos' => 2, 'pos_path' => '2', 'level' => 0, 'section' => 'Детали',
     'section_source' => 'inherited', 'page' => 2, 'raw_name' => 'Крышка', 'code_doc' => '', 'qty' => 1.0, 'unit' => 'шт',
     'unit_price' => NULL, 'total_price' => NULL, 'flags' => [['type' => 'section_inherited', 'section' => 'Детали', 'from_page' => 1]],
     'status' => 'new', 'match' => NULL],
    ['seq' => 3, 'id' => 13, 'pos' => 7, 'pos_path' => '7', 'level' => 0, 'section' => 'Материалы',
     'section_source' => 'document', 'page' => 3, 'raw_name' => 'Клей', 'code_doc' => 'ГОСТ 18829-2017', 'qty' => 15.0,
     'unit' => 'г', 'unit_price' => NULL, 'total_price' => NULL, 'flags' => [], 'status' => 'new', 'match' => NULL],
];

// ---- Header: реквизиты изделия, роли → Author/Reviewer, workflow отдельно
$header = Service_Prx400_Xml::header($spec, $rows);
check($header['designation'] === 'АБВГ.301412.001' && $header['name'] === 'Корпус прибора в сборе');
check($header['document_type'] === 'Спецификация' && $header['status'] === 'Утверждено', 'тип и статус документа');
check($header['author'] === 'Иванов И.И.' && $header['reviewer'] === 'Петров П.П.', 'роли основной надписи');
check($header['mass'] === 1.45 && $header['mass_unit'] === 'kg', 'масса: '.json_encode([$header['mass'],$header['mass_unit']]).' / тип '.gettype($header['mass']));
check($header['workflow_status'] === 'review', 'workflow-статус спецификации не подменяет статус документа');
check($header['people'][0]['signed'] === NULL, 'подпись не подтверждается текстом');
// без реквизитов — честные пустые значения, а не выдуманные из workflow
$bare = Service_Prx400_Xml::header(['id' => 1, 'status' => 'done', 'spec_number' => '', 'math' => '{}'], []);
check($bare['designation'] === '' && $bare['author'] === '' && $bare['mass'] === NULL && $bare['mass_unit'] === NULL);
check($bare['document_type'] === 'Спецификация', 'тип документа по умолчанию — из названия формы');

// ---- Item: «найдено в НСИ» — производный признак
$json = Service_Prx400_Export::json($spec, $rows);
check($json['positions'][0]['in_catalog'] === TRUE && $json['positions'][1]['in_catalog'] === FALSE, 'catalogMatched из match');
check(isset($json['header'], $json['sections']), 'JSON содержит Header и Section (одна схема с XML)');
$sections = $json['sections'];
check(count($sections) === 2 && $sections[0]['name'] === 'Детали' && $sections[1]['name'] === 'Материалы', 'разделы по порядку');
check(count($sections[0]['items']) === 2, 'продолжение раздела на листе 2 — тот же Section: '.json_encode(array_map(static fn ($i) => [$i['row_id'], $i['section']], $sections[0]['items'])));
check($sections[0]['source'] === 'inherited' && $sections[0]['from_page'] === 1, 'Section помечен как продолжение с листа 1');
check(count($sections[0]['items'][0]['children']) === 1 && $sections[0]['items'][0]['children'][0]['raw_text'] === 'Втулка распорная',
    'SubComponents — состав сборки');

// ---- XML-документ
$xml = Service_Prx400_Xml::render($spec, $rows);
check(strpos($xml, '<?xml version="1.0" encoding="UTF-8"?>') === 0, 'пролог');
check(strpos($xml, '<ProductSpecification xmlns="urn:prx:spec:1"') !== FALSE, 'корень и namespace');
check(strpos($xml, 'workflowStatus="review"') !== FALSE, 'workflow в атрибуте корня, не в Header');
check(strpos($xml, 'specificationId="42"') !== FALSE);
check(strpos($xml, '<Header designation="АБВГ.301412.001" name="Корпус прибора в сборе" documentType="Спецификация"') !== FALSE,
    'Header с реквизитами: '.substr($xml, 0, 600));
check(strpos($xml, '<Author role="Разраб.">Иванов И.И.</Author>') !== FALSE, 'Author');
check(strpos($xml, '<Reviewer role="Пров.">Петров П.П.</Reviewer>') !== FALSE, 'Reviewer');
check(strpos($xml, '<Mass unit="kg">1.45</Mass>') !== FALSE, 'масса с единицей');
check(strpos($xml, '<BillOfMaterials>') !== FALSE);
check(strpos($xml, '<Section name="Детали" source="inherited" fromPage="1">') !== FALSE, 'Section с источником раздела');
check(strpos($xml, '<Section name="Материалы">') !== FALSE);
check(strpos($xml, 'catalogMatched="true" catalogCode="NSI-0005"') !== FALSE, 'найдено в НСИ');
check(strpos($xml, 'catalogMatched="false"') !== FALSE, 'новая позиция — честный false');
check(strpos($xml, 'sectionSource="inherited"') !== FALSE, 'источник раздела у позиции');
check(strpos($xml, '<SubComponents><Item') !== FALSE, 'состав сборки вложен');
check(strpos($xml, '&amp; &lt;корпус&gt;') !== FALSE, 'текст из скана экранирован');
check(strpos($xml, '<ParseWarning code="catalog_stale"/>') !== FALSE, 'предупреждения разбора в документе');
// XML разбирается стандартным парсером и повторный рендер совпадает по структуре
$dom = new DOMDocument;
check(@$dom->loadXML($xml) === TRUE, 'документ — корректный XML');
check($dom->getElementsByTagName('Item')->length === 4, 'позиции на месте: '.$dom->getElementsByTagName('Item')->length);
check($dom->getElementsByTagName('Section')->length === 2);
check(Prx400_Xml::render(Prx400_Xml::node('a', ['b' => 'c'], [Prx400_Xml::node('d')])) ===
    "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<a b=\"c\"><d/></a>\n", 'рендер детерминирован');

// ---- Оболочка ответа: ошибки и статусы в XML
$envelope = Prx400_Format::envelope(['error' => ['code' => 'invalid_format', 'details' => ['allowed' => ['json', 'xml']]]], 'xml');
check(strpos($envelope, '<Response><error code="invalid_format"><details><allowed>') !== FALSE, 'оболочка: '.$envelope);
check(@(new DOMDocument)->loadXML($envelope) === TRUE, 'оболочка — корректный XML');
$list = Prx400_Format::envelope(['items' => [['spec_id' => 1], ['spec_id' => 2]], 'total' => 2], 'xml');
check(strpos($list, '<item spec_id="1"/><item spec_id="2"/>') !== FALSE && strpos($list, '<total>2</total>') !== FALSE,
    'список — повторяющийся элемент в единственном числе: '.$list);
$flags_xml = Prx400_Format::envelope(['rows' => [['row_id' => 7, 'warnings' => ['gap'], 'verified' => TRUE]]], 'xml');
check(strpos($flags_xml, '<row row_id="7" verified="true"><warning>gap</warning></row>') !== FALSE, 'вложенный список: '.$flags_xml);

// ---- Флаги строк: section_inherited сохраняется пересчётом после правки
$flag = Prx400_Check::clean(['type' => 'section_inherited', 'section' => 'Детали', 'from_page' => 1, 'evil' => 'x']);
check($flag['type'] === 'section_inherited' && $flag['from_page'] === 1 && ! isset($flag['evil']), 'флаг санитайзится');
check(Prx400_Check::clean(['type' => 'unknown_flag']) === NULL, 'неизвестный тип флага отбрасывается');
$row = Service_Prx400_Pipeline::clean_row(0, ['pos' => 2, 'pos_path' => '2', 'raw_name' => 'Крышка', 'section' => 'Детали',
    'section_source' => 'inherited', 'page' => 2, 'unit' => 'шт', 'flags' => []]);
check(in_array('section_inherited', array_map(static fn ($f) => $f['type'], $row['flags']), TRUE),
    'флаг наследования раздела проставлен сервером');
$row_manual = Service_Prx400_Pipeline::clean_row(0, ['pos' => 3, 'pos_path' => '3', 'raw_name' => 'Опора',
    'section' => 'Детали', 'section_source' => 'document', 'unit' => 'шт', 'flags' => []]);
check( ! in_array('section_inherited', array_map(static fn ($f) => $f['type'], $row_manual['flags']), TRUE),
    'раздел рядом со строкой — без флага');

// ---- Header из результата воркера: санитайз и единицы массы
// Воркер присылает массу числом (он сам разбирает «1,45 кг» из OCR);
// строка «1,45» — уже не число, её отбрасываем, а не угадываем локаль.
$clean = Service_Prx400_Pipeline::clean_header(['designation' => ' АБВГ.1 ', 'name' => 'Корпус', 'mass' => 1.45,
    'mass_unit' => 'KG', 'people' => [['role' => 'Разраб.', 'name' => 'Иванов И.И.', 'signed' => TRUE]]]);
check($clean['designation'] === 'АБВГ.1' && $clean['mass'] === 1.45 && $clean['mass_unit'] === 'kg', 'масса и единица');
check($clean['people'][0]['signed'] === NULL, 'signed всегда NULL');
check(Service_Prx400_Pipeline::clean_header(['mass' => '1,45'])['mass'] === NULL, 'нечисловая масса не проходит');
$bad = Service_Prx400_Pipeline::clean_header(['mass' => -5, 'mass_unit' => 'фунт']);
check($bad['mass'] === NULL && $bad['mass_unit'] === NULL, 'отрицательная масса и неизвестная единица отброшены');

// ---- Проводка контроллера: выбор формата и Content-Type (без БД и без сети)
$controller_class = $module.'/classes/Controller/Prx400/Api.php';
$src = file_get_contents($controller_class);
check(strpos($src, 'extends Controller_Prx150_Machine') !== FALSE, 'API наследует машинный контроллер prx150');
check(strpos($src, 'function _json_response') !== FALSE, 'ответ переопределён локально (Base общий для платформы)');
check(strpos(file_get_contents($root.'/application/classes/Controller/Base.php'), 'application/xml') === FALSE,
    'глобальный Base не учит XML — негоциация только в prx400');

echo "OK prx400_xml_contract\n";
