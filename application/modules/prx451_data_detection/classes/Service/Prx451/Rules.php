<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Кастомные правила prx451 (`rules/recognizers.json`) → Presidio ad_hoc_recognizers.
 *
 * Файл — единственный источник правил: его же проверяют Python-тест (модуль
 * `regex`, как в Presidio) и PHP-контракт (PCRE). Каждое правило — отдельная
 * сущность `PRX451_<ID>`, поэтому по ответу Presidio видно, какое правило
 * сработало, без `return_decision_process`.
 */
class Service_Prx451_Rules
{
    /** @var array<string,array>|null правила по сущности */
    private static ?array $cache = NULL;

    public static function path(): string
    {
        return dirname(__DIR__, 3).'/rules/recognizers.json';
    }

    /** @return array<string,array> entity → {id, entity, type, category, min_score?, validator?, context, patterns} */
    public static function all(?string $path = NULL): array
    {
        if ($path === NULL AND self::$cache !== NULL)
        {
            return self::$cache;
        }

        $raw = is_file($path ?? self::path()) ? file_get_contents($path ?? self::path()) : FALSE;
        $doc = is_string($raw) ? json_decode($raw, TRUE) : NULL;

        if ( ! is_array($doc) OR ! isset($doc['rules']) OR ! is_array($doc['rules']))
        {
            // Без правил модуль не должен молча искать «меньше»: это ошибка конфигурации.
            throw new Prx451_Error('rules_unavailable', 503);
        }

        $rules = [];
        foreach ($doc['rules'] as $rule)
        {
            if ( ! is_array($rule) OR empty($rule['entity']) OR empty($rule['patterns']))
            {
                throw new Prx451_Error('rules_unavailable', 503);
            }
            unset($rule['examples']);
            $rules[(string) $rule['entity']] = $rule;
        }

        if ($path === NULL)
        {
            self::$cache = $rules;
        }

        return $rules;
    }

    /**
     * Описания распознавателей для одного запроса /analyze.
     *
     * @param string[]|null $categories только эти категории (NULL — все)
     */
    public static function ad_hoc(string $language, ?array $categories = NULL, ?array $rules = NULL): array
    {
        $out = [];
        foreach ($rules ?? self::all() as $entity => $rule)
        {
            if ($categories !== NULL AND ! in_array($rule['category'], $categories, TRUE))
            {
                continue;
            }

            $patterns = [];
            foreach ($rule['patterns'] as $pattern)
            {
                $patterns[] = [
                    'name' => (string) $rule['id'].'.'.(string) $pattern['name'],
                    'regex' => (string) $pattern['regex'],
                    'score' => (float) $pattern['score'],
                ];
            }

            $recognizer = [
                'name' => 'prx451_'.$rule['id'],
                'supported_language' => $language,
                'supported_entity' => (string) $entity,
                'patterns' => $patterns,
            ];

            if ( ! empty($rule['context']))
            {
                $recognizer['context'] = array_values(array_map('strval', $rule['context']));
            }

            $out[] = $recognizer;
        }

        return $out;
    }
}
