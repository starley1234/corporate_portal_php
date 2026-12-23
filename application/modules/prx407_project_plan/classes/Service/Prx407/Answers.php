<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Ответ LLM по строке формы → ячейки плана. Модель предлагает, решает код:
 * цитата должна стоять в источнике, число — в цитате, единица — рядом с числом.
 */
final class Service_Prx407_Answers
{
    private const MIN_CONFIDENCE = 0.6;
    private const UNIT_CONTEXT = 40;

    /**
     * @param array $texts     документ «d1» → номер абзаца → ['text', 'page', 'locator']
     * @param array $conflicts «d1:34|120» → evidence[] других документов с другим числом
     * @param array $executors «d1:34» → исполнитель из факта этого абзаца
     */
    public function __construct(private readonly array $texts, private readonly array $rules = [], private readonly array $conflicts = [], private readonly array $executors = []) {}

    /**
     * @param string[] $columns разрешённые ключи столбцов
     * @return array{applicable:?bool, executor:?string, cells:array<string, array>}
     */
    public function check(array $row, array $columns, $answer): array
    {
        $out = ['applicable' => NULL, 'executor' => NULL, 'cells' => []];
        if ( ! is_array($answer)) return $this->unresolved($out, 'invalid_answer');

        $basis = $this->evidence($answer['basis']['ref'] ?? NULL, $answer['basis']['quote'] ?? NULL);
        // «Неприменимо» без отказа именно от этой работы — догадка: строка остаётся на проверку.
        if (($answer['applicable'] ?? '') === 'no' && $basis['verified'] && ($answer['values'] ?? []) === [] && $this->refuses($basis, (string) ($row['title'] ?? '')))
        {
            $out['applicable'] = FALSE;
            return $out;
        }

        $executor = Service_Prx407_Facts::text($answer['executor'] ?? NULL, 300);
        foreach (is_array($answer['values'] ?? NULL) ? $answer['values'] : [] as $value)
        {
            $col = $value['column'] ?? NULL;
            if ( ! is_array($value) || ! in_array($col, $columns, TRUE)) continue;
            $cell = $this->value($row, $value);
            if ($cell === NULL) continue;
            $out['cells'][$col] = isset($out['cells'][$col]) ? self::merge($out['cells'][$col], $cell) : $cell;
            if ($executor !== NULL && $cell['evidence'][0]['verified'] && $this->mentions($cell['evidence'][0], $executor)) $out['executor'] = $executor;
        }
        if ($executor !== NULL && $basis['verified'] && $this->mentions($basis, $executor)) $out['executor'] = $executor;
        if ($out['cells'] === []) return $this->unresolved($out, 'no_data');
        $out['applicable'] = TRUE;
        // У изделий бывают разные исполнители, а поле в форме одно: перечисляются все.
        $named = [];
        foreach ($out['cells'] as $cell)
            foreach ($cell['evidence'] as $e) if ($e['verified'] && isset($this->executors[$e['document'].':'.$e['paragraph']])) $named[] = $this->executors[$e['document'].':'.$e['paragraph']];
        $named = array_unique($named);
        if (count($named) > 1 || $out['executor'] === NULL && $named !== []) $out['executor'] = mb_substr(implode(', ', $named), 0, 300, 'UTF-8');
        ksort($out['cells']);
        return $out;
    }

    /** Нет данных — одна отметка на строку, а не по одной на каждое изделие. */
    public function unresolved(array $out, string $reason): array
    {
        $out['cells'] = ['system' => ['value' => NULL, 'state' => 'needs_review', 'reason' => $reason, 'evidence' => []]];
        return $out;
    }

    private function value(array $row, array $raw): ?array
    {
        $number = Prx407_Decimal::parse($raw['value'] ?? NULL);
        if ($number === NULL) return NULL;
        $unit = Service_Prx407_Facts::text($raw['unit'] ?? NULL, 64);
        $confidence = is_numeric($raw['confidence'] ?? NULL) ? max(0.0, min(1.0, (float) $raw['confidence'])) : 0.0;
        $evidence = $this->evidence($raw['ref'] ?? NULL, $raw['quote'] ?? NULL);
        $cell = ['value' => NULL, 'state' => 'needs_review', 'reason' => NULL, 'confidence' => $confidence,
            'source_value' => mb_substr(trim(Prx407_Decimal::text($number).' '.$unit), 0, 100, 'UTF-8'), 'rule' => NULL, 'evidence' => [$evidence]];

        if ( ! $evidence['verified'] || ! in_array($number, Prx407_Text::numbers($evidence['quote']), TRUE))
        {
            $cell['evidence'][0]['verified'] = FALSE;
            return ['reason' => 'quote_not_found'] + $cell;
        }
        $source = $this->unit($evidence, $number, $unit);
        if ($source === NULL && $unit !== NULL) return ['reason' => 'unit_unknown'] + $cell;
        $unit = $source;
        $cell['source_value'] = mb_substr(trim(Prx407_Decimal::text($number).' '.$unit), 0, 100, 'UTF-8');

        $converted = Prx407_Units::convert($number, $unit, (string) $row['unit'], $this->rules);
        if ($converted['value'] === NULL) return ['reason' => $converted['reason']] + $cell;
        $cell['value'] = Prx407_Decimal::text($converted['value']);
        $cell['rule'] = $converted['rule'];

        $others = $this->conflicts[$evidence['document'].':'.$evidence['paragraph'].'|'.Prx407_Decimal::text($number)] ?? [];
        if ($others !== [])
        {
            $cell['evidence'] = array_merge([$evidence], array_slice($others, 0, 4));
            return ['reason' => 'conflict'] + $cell;
        }
        if ($confidence < self::MIN_CONFIDENCE) return ['reason' => 'low_confidence'] + $cell;
        return ['state' => 'from_document', 'reason' => NULL] + $cell;
    }

    /** Два разных числа в одну ячейку — конфликт; одинаковые — второй источник. */
    private static function merge(array $a, array $b): array
    {
        if ($b['value'] === NULL) return $a;
        if ($a['value'] === NULL) return $b;
        $best = $b['confidence'] > $a['confidence'] ? $b : $a;
        $best['evidence'] = array_slice(array_merge($best['evidence'], ($best === $a ? $b : $a)['evidence']), 0, 5);
        if ($a['value'] !== $b['value']) return ['state' => 'needs_review', 'reason' => 'conflict'] + $best;
        return $best;
    }

    /** Ссылка «d1:34» и цитата → evidence; verified — цитата действительно там. */
    private function evidence($ref, $quote): array
    {
        $quote = Service_Prx407_Facts::text($quote, 1000) ?? '';
        $document = NULL;
        $claimed = 0;
        if (is_string($ref) && preg_match('/\A\[?(d[1-9]\d{0,2}):(\d{1,6})\]?\z/', trim($ref), $m)) [$document, $claimed] = [$m[1], (int) $m[2]];
        $texts = $this->texts[$document] ?? [];
        $found = $quote === '' ? NULL : Service_Prx407_Facts::locate($quote, $claimed, array_map(static fn (array $p): string => $p['text'], $texts));
        $at = $texts[$found ?? $claimed] ?? NULL;
        return ['document' => $document, 'page' => $at['page'] ?? NULL, 'paragraph' => $found ?? $claimed, 'locator' => $at['locator'] ?? NULL,
            'quote' => $quote, 'verified' => $found !== NULL];
    }

    /** Абзац с цитатой содержит отрицание и называет работу, а не только общее слово «испытания». */
    private function refuses(array $evidence, string $title): bool
    {
        $text = (string) ($this->texts[$evidence['document']][$evidence['paragraph']]['text'] ?? '');
        if ( ! preg_match('/(?<!\p{L})(не|нет|без|кроме|исключ\p{L}*|отсутств\p{L}*|неприменим\p{L}*)(?!\p{L})/u', Prx407_Text::normalize($text))) return FALSE;
        return array_diff(array_intersect(Prx407_Text::words($title), Prx407_Text::words($text)), ['испыта', 'провер', 'издели', 'на']) !== [];
    }

    private function mentions(array $evidence, string $text): bool
    {
        return Prx407_Text::contains((string) ($this->texts[$evidence['document']][$evidence['paragraph']]['text'] ?? ''), $text);
    }

    /**
     * Единица числа. Решает текст, а не модель: единица вплотную к числу важнее её ответа.
     * Дальше от числа ответ модели нужен и должен совпасть с подписью в абзаце или с шапкой выше.
     */
    private function unit(array $evidence, int $number, ?string $claimed): ?string
    {
        $texts = $this->texts[$evidence['document']] ?? [];
        // Число ищется в цитате: в абзаце такое же может относиться к другому. Подпись — уже во всём абзаце.
        $beside = Prx407_Units::beside($evidence['quote'], $number);
        if ($beside['units'] === []) $beside = Prx407_Units::beside((string) ($texts[$evidence['paragraph']]['text'] ?? ''), $number);
        if ($beside['adjacent']) return $beside['units'][0];
        $kind = Prx407_Units::detect($claimed);
        if ($claimed === NULL || $kind === NULL) return $claimed;
        if ($beside['units'] !== []) return in_array($kind, array_map([Prx407_Units::class, 'detect'], $beside['units']), TRUE) ? $claimed : NULL;
        for ($no = $evidence['paragraph'] - 1; $no > 0 && $no >= $evidence['paragraph'] - self::UNIT_CONTEXT; $no--)
            if (Prx407_Units::labels((string) ($texts[$no]['text'] ?? ''), $kind)) return $claimed;
        return NULL;
    }
}
