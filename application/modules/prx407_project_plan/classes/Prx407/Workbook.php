<?php defined('SYSPATH') or die('No direct script access.');

/**
 * plan/v1 → XLSX по исходному шаблону. Части книги с формулами и форматами заранее
 * собраны в seed/export.json; здесь меняются только значения ячеек. PhpSpreadsheet не
 * нужен: он пересобрал бы книгу и потерял часть оформления.
 */
final class Prx407_Workbook
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const VISIBLE_PRODUCTS = 5;
    private const STATES = ['from_document' => 'из документа', 'manual' => 'введено вручную', 'needs_review' => 'требует проверки'];
    private const REASONS = [
        'no_data' => 'в документах нет данных', 'low_confidence' => 'низкая уверенность', 'quote_not_found' => 'цитата не найдена в источнике', 'conflict' => 'в документах разные значения',
        'unit_unknown' => 'неизвестная единица', 'unit_needs_factor' => 'нет правила пересчёта', 'invalid_answer' => 'обработка не удалась',
    ];

    public static function reason(?string $code): string
    {
        return self::REASONS[$code] ?? (string) $code;
    }

    public static function build(array $document): string
    {
        $raw = file_get_contents(dirname(__DIR__, 2).'/seed/export.json');
        $seed = $raw === FALSE ? NULL : json_decode($raw, TRUE, 16);
        if ( ! is_array($seed) || $seed['template'] !== $document['plan']['template']['id'] || $seed['source_sha256'] !== $document['plan']['template']['sha256'])
            throw new Prx407_Error('export_unavailable', 503);

        $files = $seed['files'];
        foreach ($seed['layout'] as $form => $layout) $files[$layout['path']] = self::sheet($files[$layout['path']], $form, $layout, $seed['rows'], $document);
        return self::zip(self::with_sources($files, $document));
    }

    private static function sheet(string $xml, string $form, array $layout, array $numbers, array $document): string
    {
        $dom = new DOMDocument;
        if ( ! $dom->loadXML($xml, LIBXML_NONET)) throw new Prx407_Error('export_unavailable', 503);
        $cells = [];
        foreach ($dom->getElementsByTagNameNS(self::NS, 'c') as $node) $cells[$node->getAttribute('r')] = $node;

        $letters = [];
        foreach ($document['columns'] as $i => $column)
        {
            $letters[$column['key']] = $layout['columns'][$i];
            $title = $column['title'].($column['designation'] ? "\n".$column['designation'] : '');
            // На втором листе заголовок — формула на первый; в ней обновляется показанное значение.
            self::put($dom, $cells[$layout['columns'][$i].$layout['header']], $title);
        }
        foreach ($document['rows'] as $row)
        {
            if ($row['form'] !== $form || ! isset($numbers[$row['key']])) continue;
            $n = $numbers[$row['key']];
            foreach ((array) $row['cells'] as $col => $cell)
            {
                $cell = (array) $cell;
                $value = $cell['state'] === 'needs_review' ? NULL : $cell['value'];
                if ($value === NULL && ! in_array($row['kind'], ['total', 'reference'], TRUE)) continue;
                self::put($dom, $cells[$letters[$col].$n], $value ?? 0);
            }
            if ($row['executor'] !== NULL && isset($cells[$layout['executor'].$n])) self::put($dom, $cells[$layout['executor'].$n], $row['executor']);
        }

        $shown = max(self::VISIBLE_PRODUCTS, count($document['columns']) - 1);
        foreach ($dom->getElementsByTagNameNS(self::NS, 'col') as $col)
        {
            $index = array_search(self::letters((int) $col->getAttribute('min')), $layout['columns'], TRUE);
            if ($index !== FALSE && $index > 0) $index > $shown ? $col->setAttribute('hidden', '1') : $col->removeAttribute('hidden');
        }
        return (string) $dom->saveXML();
    }

    /** Значение ячейки; формула и стиль остаются. Текст пишется строкой и формулой не станет. */
    private static function put(DOMDocument $dom, DOMElement $cell, string|int|float $value): void
    {
        $formula = NULL;
        foreach (iterator_to_array($cell->childNodes) as $child)
            if ($child->localName === 'f') $formula = $child;
            else $cell->removeChild($child);
        $cell->removeAttribute('t');
        if (is_string($value) && $formula === NULL)
        {
            $cell->setAttribute('t', 'inlineStr');
            $cell->appendChild($dom->createElementNS(self::NS, 'is'))->appendChild($dom->createElementNS(self::NS, 't'))->appendChild($dom->createTextNode(self::clean($value)));
            return;
        }
        if (is_string($value)) $cell->setAttribute('t', 'str');
        $text = is_string($value) ? self::clean($value) : Prx407_Decimal::text(Prx407_Decimal::parse($value) ?? throw new Prx407_Error('value_out_of_range', 422));
        $cell->appendChild($dom->createElementNS(self::NS, 'v'))->appendChild($dom->createTextNode($text));
    }

    /** Лист «Источники»: откуда каждое число и что ещё проверить. */
    private static function with_sources(array $files, array $document): array
    {
        $names = array_column($document['documents'], 'name', 'id');
        $units = Service_Prx407_Template::UNITS;
        $titles = array_column($document['columns'], 'title', 'key');
        $lines = [['№', 'Наименование', 'Столбец', 'Значение', 'Ед. изм.', 'Состояние', 'Что проверить', 'В документе', 'Документ', 'Стр.', 'Место', 'Цитата']];
        foreach ($document['rows'] as $row)
            foreach ((array) $row['cells'] as $col => $cell)
            {
                $cell = (array) $cell;
                if ( ! isset(self::STATES[$cell['state']])) continue;
                $e = $cell['evidence'][0] ?? NULL;
                $lines[] = [$row['code'], $row['title'], $titles[$col], $cell['value'], $units[$row['unit']] ?? '', self::STATES[$cell['state']], isset($cell['reason']) ? self::reason($cell['reason']) : '',
                    $cell['source_value'] ?? '', $e ? ($names[$e['document']] ?? '') : '', $e['page'] ?? '', $e ? ($e['locator'] ?? 'абзац '.$e['paragraph']) : '', $e['quote'] ?? ''];
            }
        $xml = '';
        foreach ($lines as $r => $line)
        {
            $xml .= '<row r="'.($r + 1).'">';
            foreach ($line as $c => $value)
            {
                if ($value === NULL || $value === '') continue;
                $at = self::letters($c + 1).($r + 1);
                $xml .= is_int($value) || is_float($value)
                    ? '<c r="'.$at.'"><v>'.Prx407_Decimal::text(Prx407_Decimal::parse($value) ?? 0).'</v></c>'
                    : '<c r="'.$at.'" t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars(self::clean((string) $value), ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></is></c>';
            }
            $xml .= '</row>';
        }
        $cols = '';
        foreach ([10, 60, 24, 12, 10, 18, 30, 18, 30, 6, 18, 80] as $i => $width) $cols .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.$width.'" customWidth="1"/>';
        $files['xl/worksheets/sheet4.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<worksheet xmlns="'.self::NS.'"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<cols>'.$cols.'</cols><sheetData>'.$xml.'</sheetData><autoFilter ref="A1:L'.count($lines).'"/></worksheet>';
        $add = static function (string $file, string $before, string $xml) use (&$files): void {
            if (substr_count($files[$file], $before) !== 1) throw new Prx407_Error('export_unavailable', 503);
            $files[$file] = str_replace($before, $xml.$before, $files[$file]);
        };
        $add('xl/workbook.xml', '</sheets>', '<sheet name="Источники" sheetId="407" r:id="rId407"/>');
        $add('xl/_rels/workbook.xml.rels', '</Relationships>', '<Relationship Id="rId407" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet4.xml"/>');
        $add('[Content_Types].xml', '</Types>', '<Override PartName="/xl/worksheets/sheet4.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>');
        return $files;
    }

    private static function letters(int $index): string
    {
        for ($name = ''; $index > 0; $index = intdiv($index - 1, 26)) $name = chr(65 + ($index - 1) % 26).$name;
        return $name;
    }

    private static function clean(string $text): string
    {
        return mb_substr((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text), 0, 32000, 'UTF-8');
    }

    /** ZIP с постоянной датой: одинаковый план даёт одинаковый файл. */
    private static function zip(array $files): string
    {
        $data = $central = '';
        $date = ((2026 - 1980) << 9) | (1 << 5) | 1;
        foreach ($files as $name => $content)
        {
            $packed = gzdeflate($content, 6);
            if ($packed === FALSE) throw new Prx407_Error('export_unavailable', 503);
            $meta = pack('vvvvVVVvv', 0x0800, 8, 0, $date, crc32($content), strlen($packed), strlen($content), strlen($name), 0);
            $central .= "PK\x01\x02".pack('vv', 20, 20).$meta.pack('vvvVV', 0, 0, 0, 0, strlen($data)).$name;
            $data .= "PK\x03\x04".pack('v', 20).$meta.$name.$packed;
        }
        return $data.$central."PK\x05\x06".pack('vvvvVVv', 0, 0, count($files), count($files), strlen($central), strlen($data), 0);
    }
}
