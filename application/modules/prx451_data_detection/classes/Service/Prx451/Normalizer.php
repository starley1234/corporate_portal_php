<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Ответы Presidio по фрагментам → публичные находки prx451.
 *
 *  1. сущность → {type, category, rule}; неизвестные сущности отбрасываются;
 *  2. порог уверенности (общий / правила / запроса) и валидаторы (JWT, СНИЛС, SWIFT);
 *  3. смещения фрагмента → смещения всего текста, original_value — как в тексте;
 *  4. перекрытия: одинаковый диапазон → оставляем самую уверенную находку;
 *     вложенная находка той же категории → остаётся более уверенная;
 *     явные поглощения из `suppress` (email гасит домен внутри себя);
 *     разные категории сохраняются (пароль и API-ключ внутри него — две находки).
 */
class Service_Prx451_Normalizer
{
    /**
     * @param list<array{text: string, offset: int, own_length: int}> $chunks
     * @param list<list<array>> $responses ответы Presidio в порядке фрагментов
     * @param array $options {min_score: float, categories: string[]|null}
     * @return list<array{type, category, start_index, end_index, original_value, score, rule}>
     */
    public static function details(array $chunks, array $responses, array $config, array $rules, array $options = []): array
    {
        $global_min = (float) ($options['min_score'] ?? $config['min_score']);
        $categories = $options['categories'] ?? NULL;
        $found = [];

        foreach ($chunks as $i => $chunk)
        {
            foreach ($responses[$i] ?? [] as $item)
            {
                if ($item['start'] >= $chunk['own_length'])
                {
                    continue; // начало в перекрытии — это находка следующего фрагмента
                }

                $meta = self::meta($item['entity_type'], $config, $rules);
                if ($meta === NULL OR ($categories !== NULL AND ! in_array($meta['category'], $categories, TRUE)))
                {
                    continue;
                }

                $value = mb_substr($chunk['text'], $item['start'], $item['end'] - $item['start'], 'UTF-8');
                $score = (float) $item['score'];

                if ($meta['type'] === 'url' AND ! preg_match('~\A[a-z][a-z0-9+.-]*://~i', $value))
                {
                    $meta['type'] = 'domain'; // URL-распознаватель Presidio отдаёт и голые домены
                }

                if ($meta['type'] === 'date' AND ! preg_match('/\d/', $value))
                {
                    continue; // «today», «Monday» от NER — не дата в смысле контракта
                }

                if ($meta['validator'] !== NULL)
                {
                    $valid = self::validate($meta['validator'], $value);
                    if ($valid === FALSE)
                    {
                        continue;
                    }
                    if ($valid === TRUE)
                    {
                        $score = max($score, 0.85);
                    }
                }

                if ($score < max($global_min, $meta['min_score']))
                {
                    continue;
                }

                $found[] = [
                    'type' => $meta['type'],
                    'category' => $meta['category'],
                    'start_index' => $chunk['offset'] + $item['start'],
                    'end_index' => $chunk['offset'] + $item['end'],
                    'original_value' => $value,
                    'score' => round($score, 2),
                    'rule' => $meta['rule'],
                ];
            }
        }

        return self::resolve($found, (array) ($config['suppress'] ?? []));
    }

    /** Сущность Presidio или кастомного правила → тип, категория, правило. */
    public static function meta(string $entity, array $config, array $rules): ?array
    {
        if (isset($rules[$entity]))
        {
            $rule = $rules[$entity];
            return [
                'type' => (string) $rule['type'],
                'category' => (string) $rule['category'],
                'rule' => (string) $rule['id'],
                'min_score' => (float) ($rule['min_score'] ?? 0),
                'validator' => isset($rule['validator']) ? (string) $rule['validator'] : NULL,
            ];
        }

        if (isset($config['presidio_entities'][$entity]))
        {
            $map = $config['presidio_entities'][$entity];
            return [
                'type' => (string) $map['type'],
                'category' => (string) $map['category'],
                'rule' => 'presidio:'.$entity,
                'min_score' => (float) ($map['min_score'] ?? 0),
                'validator' => NULL,
            ];
        }

        return NULL;
    }

    /**
     * Перекрытия. Сортировка: начало ↑, длина ↓, score ↓ — контейнер раньше вложенных.
     *
     * @param list<array> $found
     */
    public static function resolve(array $found, array $suppress): array
    {
        usort($found, static function (array $a, array $b): int {
            return [$a['start_index'], $b['end_index'], $b['score']] <=> [$b['start_index'], $a['end_index'], $a['score']];
        });

        $count = count($found);
        $dropped = [];

        for ($i = 0; $i < $count; $i++)
        {
            if (isset($dropped[$i])) continue;
            $a = $found[$i];

            for ($j = $i + 1; $j < $count AND $found[$j]['start_index'] < $a['end_index']; $j++)
            {
                if (isset($dropped[$j])) continue;
                $b = $found[$j];

                if ($b['end_index'] > $a['end_index'])
                {
                    continue; // пересечение без вложенности — обе находки остаются
                }

                // $b вложена в $a (или совпадает с ней по диапазону).
                $same_span = ($a['start_index'] === $b['start_index'] && $a['end_index'] === $b['end_index']);

                if ($same_span)
                {
                    // Один и тот же фрагмент (двумя правилами или по-разному): самый уверенный.
                    $dropped[$a['score'] >= $b['score'] ? $j : $i] = TRUE;
                }
                elseif (in_array($b['type'], (array) ($suppress[$a['type']] ?? []), TRUE))
                {
                    $dropped[$j] = TRUE;
                }
                elseif ($a['category'] === $b['category'])
                {
                    // Внутри категории — одна находка: уверенная, при равенстве контейнер.
                    $dropped[$b['score'] > $a['score'] ? $i : $j] = TRUE;
                }

                if (isset($dropped[$i])) break;
            }
        }

        $out = [];
        foreach ($found as $k => $item)
        {
            if ( ! isset($dropped[$k])) $out[] = $item;
        }

        return $out;
    }

    /** Номер строки (с 1) для каждой находки: один проход по тексту. */
    public static function add_lines(string $text, array $details): array
    {
        if ($details === [])
        {
            return $details;
        }

        $starts = [0];
        $position = 0;
        foreach (explode("\n", $text) as $line)
        {
            $position += mb_strlen($line, 'UTF-8') + 1;
            $starts[] = $position;
        }
        array_pop($starts);

        foreach ($details as &$detail)
        {
            $low = 0;
            $high = count($starts) - 1;
            while ($low < $high)
            {
                $mid = intdiv($low + $high + 1, 2);
                if ($starts[$mid] <= $detail['start_index']) $low = $mid;
                else $high = $mid - 1;
            }
            $detail['line'] = $low + 1;
        }
        unset($detail);

        return $details;
    }

    /**
     * Текст для подсветки на странице: чередование обычных кусков и находок.
     * Вложенные находки не размечаются (они есть в таблице) — разметка плоская.
     *
     * @return list<array{text: string, index: int|null}> index — номер находки в details
     */
    public static function segments(string $text, array $details): array
    {
        $chars = mb_str_split($text, 1, 'UTF-8');
        $order = array_keys($details);
        usort($order, static fn ($a, $b) => [$details[$a]['start_index'], $details[$b]['end_index']] <=> [$details[$b]['start_index'], $details[$a]['end_index']]);

        $out = [];
        $cursor = 0;
        foreach ($order as $index)
        {
            $start = (int) $details[$index]['start_index'];
            $end = min(count($chars), (int) $details[$index]['end_index']);
            if ($start < $cursor OR $start >= $end)
            {
                continue;
            }
            if ($start > $cursor)
            {
                $out[] = ['text' => implode('', array_slice($chars, $cursor, $start - $cursor)), 'index' => NULL];
            }
            $out[] = ['text' => implode('', array_slice($chars, $start, $end - $start)), 'index' => $index];
            $cursor = $end;
        }
        if ($cursor < count($chars))
        {
            $out[] = ['text' => implode('', array_slice($chars, $cursor)), 'index' => NULL];
        }

        return $out;
    }

    /** Сводка по категориям: все шесть ключей, чтобы потребителю не проверять наличие. */
    public static function summary(array $details, array $categories): array
    {
        $out = array_fill_keys($categories, 0);
        foreach ($details as $detail)
        {
            $out[$detail['category']] = ($out[$detail['category']] ?? 0) + 1;
        }

        return $out;
    }

    /**
     * Валидаторы снижают ложные срабатывания регулярных выражений.
     * TRUE — подтверждено, FALSE — отбросить, NULL — проверка неприменима.
     */
    public static function validate(string $validator, string $value): ?bool
    {
        switch ($validator)
        {
            case 'jwt':
                $header = explode('.', $value)[0];
                $json = base64_decode(strtr($header, '-_', '+/').str_repeat('=', (4 - strlen($header) % 4) % 4), TRUE);
                $data = is_string($json) ? json_decode($json, TRUE) : NULL;
                return is_array($data) && (isset($data['alg']) || isset($data['typ']) || isset($data['enc']));

            case 'snils':
                $digits = preg_replace('/\D/', '', $value);
                if (strlen($digits) !== 11) return FALSE;
                $sum = 0;
                for ($i = 0; $i < 9; $i++) $sum += (int) $digits[$i] * (9 - $i);
                $check = $sum < 100 ? $sum : ($sum % 101 === 100 ? 0 : $sum % 101);
                return $check === (int) substr($digits, 9, 2);

            case 'swift_bic':
                return in_array(substr($value, 4, 2), self::COUNTRIES, TRUE);
        }

        return NULL;
    }

    /** ISO 3166-1 alpha-2 (+ XK) — 5–6 символы BIC. */
    private const COUNTRIES = ['AD','AE','AF','AG','AI','AL','AM','AO','AQ','AR','AS','AT','AU','AW','AX','AZ','BA','BB','BD','BE','BF','BG','BH','BI','BJ','BL','BM','BN','BO','BQ','BR','BS','BT','BV','BW','BY','BZ','CA','CC','CD','CF','CG','CH','CI','CK','CL','CM','CN','CO','CR','CU','CV','CW','CX','CY','CZ','DE','DJ','DK','DM','DO','DZ','EC','EE','EG','EH','ER','ES','ET','FI','FJ','FK','FM','FO','FR','GA','GB','GD','GE','GF','GG','GH','GI','GL','GM','GN','GP','GQ','GR','GS','GT','GU','GW','GY','HK','HM','HN','HR','HT','HU','ID','IE','IL','IM','IN','IO','IQ','IR','IS','IT','JE','JM','JO','JP','KE','KG','KH','KI','KM','KN','KP','KR','KW','KY','KZ','LA','LB','LC','LI','LK','LR','LS','LT','LU','LV','LY','MA','MC','MD','ME','MF','MG','MH','MK','ML','MM','MN','MO','MP','MQ','MR','MS','MT','MU','MV','MW','MX','MY','MZ','NA','NC','NE','NF','NG','NI','NL','NO','NP','NR','NU','NZ','OM','PA','PE','PF','PG','PH','PK','PL','PM','PN','PR','PS','PT','PW','PY','QA','RE','RO','RS','RU','RW','SA','SB','SC','SD','SE','SG','SH','SI','SJ','SK','SL','SM','SN','SO','SR','SS','ST','SV','SX','SY','SZ','TC','TD','TF','TG','TH','TJ','TK','TL','TM','TN','TO','TR','TT','TV','TW','TZ','UA','UG','UM','US','UY','UZ','VA','VC','VE','VG','VI','VN','VU','WF','WS','XK','YE','YT','ZA','ZM','ZW'];
}
