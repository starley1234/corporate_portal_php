<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Безопасный поднабор JSON Schema: нет $ref/сетевых загрузок, pattern, форматов
 * и композиционных схем. Ограничены размер, глубина и число узлов; сервер сам
 * повторно валидирует каждый JSON-результат независимо от ответа LLM.
 */
final class Service_Prx406_Schema
{
    private const TYPES = ['object', 'array', 'string', 'number', 'integer', 'boolean', 'null'];
    private const KEYWORDS = [
        '$schema', 'title', 'description', 'type', 'properties', 'required', 'items',
        'additionalProperties', 'enum', 'const', 'minimum', 'maximum', 'exclusiveMinimum',
        'exclusiveMaximum', 'minLength', 'maxLength', 'minItems', 'maxItems', 'uniqueItems',
    ];

    public static function default_schema(): array
    {
        return Kohana::$config->load('prx406_profile')->get('schema');
    }

    /** Разбирает JSON, проверяет структуру и возвращает канонический массив. */
    public static function parse(string $json): array
    {
        if (strlen($json) > Service_Prx406_Limits::get('max_schema_bytes'))
        {
            throw new Prx406_Error('schema_too_large', 400, ['max_bytes' => Service_Prx406_Limits::get('max_schema_bytes')]);
        }
        if ( ! mb_check_encoding($json, 'UTF-8'))
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => 'schema', 'reason' => 'invalid_encoding']);
        }
        try
        {
            $schema = json_decode($json, TRUE, 24, JSON_THROW_ON_ERROR);
        }
        catch (JsonException $e)
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => 'schema', 'reason' => 'invalid_json']);
        }
        if ( ! is_array($schema) || $schema === [] || array_is_list($schema))
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => 'schema', 'reason' => 'object_required']);
        }
        self::assert_no_null_bytes($schema, '$');
        self::assert_definition($schema);
        return self::canonicalize($schema);
    }

    /** PostgreSQL JSONB отвергает символ U+0000 внутри строк и ключей. */
    private static function assert_no_null_bytes($value, string $path): void
    {
        if (is_string($value))
        {
            if (strpos($value, "\0") !== FALSE)
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path, 'reason' => 'null_byte_not_allowed']);
            }
            return;
        }
        if ( ! is_array($value)) return;
        foreach ($value as $key => $child)
        {
            if (is_string($key) && strpos($key, "\0") !== FALSE)
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path, 'reason' => 'null_byte_not_allowed']);
            }
            self::assert_no_null_bytes($child, is_int($key) ? $path.'['.$key.']' : $path.'.'.$key);
        }
    }

    /** Canonical key order keeps version hashes stable through PostgreSQL JSONB. */
    public static function canonical_json(array $schema): string
    {
        return json_encode(self::canonicalize($schema), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function canonicalize(array $value): array
    {
        if (array_is_list($value))
        {
            return array_map(static function ($child) {
                return is_array($child) ? self::canonicalize($child) : $child;
            }, $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $key => $child)
        {
            if (is_array($child)) $value[$key] = self::canonicalize($child);
        }
        return $value;
    }

    public static function assert_definition($schema): void
    {
        $nodes = 0;
        self::assert_node($schema, '$', 0, $nodes);
        if ( ! is_array($schema) || self::types($schema['type'] ?? NULL) !== ['object'])
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => 'schema.type', 'reason' => 'root_must_be_object']);
        }
        if ( ! isset($schema['properties']) || ! is_array($schema['properties']) || $schema['properties'] === [])
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => 'schema.properties', 'reason' => 'properties_required']);
        }
    }

    /** Возвращает первую ошибку JSON Pointer-подобного пути без значения документа. */
    public static function validate_result($schema, $data): ?string
    {
        return self::validate_node_data($schema, $data, '$');
    }

    private static function assert_node($schema, string $path, int $depth, int &$nodes): void
    {
        $nodes++;
        if ($nodes > 400 || $depth > 12)
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path, 'reason' => 'schema_too_complex']);
        }
        if ( ! is_array($schema) || $schema === [] || array_is_list($schema))
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path, 'reason' => 'schema_object_required']);
        }
        foreach ($schema as $key => $value)
        {
            if ( ! is_string($key) || ! in_array($key, self::KEYWORDS, TRUE))
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.'.$key, 'reason' => 'unsupported_keyword']);
            }
        }

        if (array_key_exists('$schema', $schema) && $schema['$schema'] !== 'https://json-schema.org/draft/2020-12/schema')
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.'.'$schema', 'reason' => 'unsupported_dialect']);
        }
        self::assert_text_keyword($schema, 'title', $path, 256);
        self::assert_text_keyword($schema, 'description', $path, 2048);

        $types = self::types($schema['type'] ?? NULL);
        if ($types === [])
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.type', 'reason' => 'type_required']);
        }
        foreach ($types as $type)
        {
            if ( ! is_string($type) || ! in_array($type, self::TYPES, TRUE))
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.type', 'reason' => 'unsupported_type']);
            }
        }
        if (is_array($schema['type'] ?? NULL) && (! array_is_list($schema['type'])
            || $schema['type'] === [] || count(array_unique($schema['type'])) !== count($schema['type'])))
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.type', 'reason' => 'invalid_type_union']);
        }

        $is_object = in_array('object', $types, TRUE);
        $is_array = in_array('array', $types, TRUE);
        $is_string = in_array('string', $types, TRUE);
        $is_number = in_array('number', $types, TRUE) || in_array('integer', $types, TRUE);
        if (isset($schema['properties']))
        {
            if ( ! $is_object || ! is_array($schema['properties']) || array_is_list($schema['properties'])
                || $schema['properties'] === [] || count($schema['properties']) > 100)
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.properties', 'reason' => 'invalid_properties']);
            }
            foreach ($schema['properties'] as $name => $child)
            {
                if ( ! is_string($name) || $name === '' || strlen($name) > 128)
                {
                    throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.properties', 'reason' => 'invalid_property_name']);
                }
                self::assert_node($child, $path.'.properties.'.$name, $depth + 1, $nodes);
            }
        }
        if (array_key_exists('required', $schema))
        {
            if ( ! $is_object || ! is_array($schema['required']) || ! array_is_list($schema['required'])
                || count($schema['required']) > 100 || ! isset($schema['properties']))
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.required', 'reason' => 'string_array_required']);
            }
            foreach ($schema['required'] as $name)
            {
                if ( ! is_string($name) || ! array_key_exists($name, $schema['properties']))
                {
                    throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.required', 'reason' => 'required_property_missing']);
                }
            }
            if (count(array_unique($schema['required'])) !== count($schema['required']))
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.required', 'reason' => 'duplicate_property']);
            }
        }
        if (array_key_exists('additionalProperties', $schema)
            && ( ! $is_object || ! is_bool($schema['additionalProperties'])))
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.additionalProperties', 'reason' => 'boolean_required']);
        }
        if (array_key_exists('items', $schema))
        {
            if ( ! $is_array) throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.items', 'reason' => 'array_type_required']);
            self::assert_node($schema['items'], $path.'.items', $depth + 1, $nodes);
        }
        if ($is_array && ! array_key_exists('items', $schema))
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.items', 'reason' => 'items_required']);
        }
        self::assert_enum($schema, $path);
        if (array_key_exists('const', $schema))
        {
            if ($schema['const'] !== NULL && ! is_scalar($schema['const']))
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.const', 'reason' => 'scalar_only']);
            }
            if (is_float($schema['const']) && ! is_finite($schema['const']))
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.const', 'reason' => 'finite_number_required']);
            }
        }
        self::assert_integer_keywords($schema, $path, $is_string, $is_array);
        self::assert_numeric_keywords($schema, $path, $is_number);
    }

    private static function validate_node_data($schema, $data, string $path): ?string
    {
        if ( ! is_array($schema)) return $path;
        $types = self::types($schema['type'] ?? NULL);
        if ($types !== [] && ! self::matches_any_type($data, $types)) return $path;
        if (isset($schema['enum']) && ! self::contains($schema['enum'], $data)) return $path;
        if (array_key_exists('const', $schema) && ! self::same_json($schema['const'], $data)) return $path;

        $is_object = is_object($data) || is_array($data) && ! array_is_list($data);
        if (in_array('object', $types, TRUE) && $is_object)
        {
            $properties = is_object($data) ? get_object_vars($data) : $data;
            foreach (($schema['required'] ?? []) as $name)
            {
                if ( ! array_key_exists($name, $properties)) return $path.'.'.$name;
            }
            foreach ($properties as $name => $value)
            {
                if (isset($schema['properties'][$name]))
                {
                    $error = self::validate_node_data($schema['properties'][$name], $value, $path.'.'.$name);
                    if ($error !== NULL) return $error;
                }
                elseif (($schema['additionalProperties'] ?? TRUE) === FALSE) return $path.'.'.$name;
            }
        }
        if (in_array('array', $types, TRUE) && is_array($data) && array_is_list($data))
        {
            $count = count($data);
            if (isset($schema['minItems']) && $count < $schema['minItems']) return $path;
            if (isset($schema['maxItems']) && $count > $schema['maxItems']) return $path;
            if (($schema['uniqueItems'] ?? FALSE)
                && count(array_unique(array_map([self::class, 'json_key'], $data))) !== $count) return $path;
            foreach ($data as $index => $item)
            {
                $error = self::validate_node_data($schema['items'], $item, $path.'['.$index.']');
                if ($error !== NULL) return $error;
            }
        }
        if (is_string($data))
        {
            $length = mb_strlen($data, 'UTF-8');
            if (isset($schema['minLength']) && $length < $schema['minLength']) return $path;
            if (isset($schema['maxLength']) && $length > $schema['maxLength']) return $path;
        }
        if (is_int($data) || is_float($data))
        {
            if (isset($schema['minimum']) && $data < $schema['minimum']) return $path;
            if (isset($schema['maximum']) && $data > $schema['maximum']) return $path;
            if (isset($schema['exclusiveMinimum']) && $data <= $schema['exclusiveMinimum']) return $path;
            if (isset($schema['exclusiveMaximum']) && $data >= $schema['exclusiveMaximum']) return $path;
        }
        return NULL;
    }

    private static function matches_any_type($data, array $types): bool
    {
        foreach ($types as $type)
        {
            $match = match ($type) {
                'object' => is_object($data) || is_array($data) && ! array_is_list($data),
                'array' => is_array($data) && array_is_list($data),
                'string' => is_string($data),
                'number' => is_int($data) || is_float($data),
                'integer' => is_int($data) || (is_float($data) && is_finite($data) && floor($data) === $data),
                'boolean' => is_bool($data),
                'null' => $data === NULL,
                default => FALSE,
            };
            if ($match) return TRUE;
        }
        return FALSE;
    }

    private static function types($raw): array
    {
        if (is_string($raw)) return [$raw];
        return is_array($raw) && array_is_list($raw) ? $raw : [];
    }

    private static function assert_text_keyword(array $schema, string $keyword, string $path, int $max): void
    {
        if (array_key_exists($keyword, $schema) && (! is_string($schema[$keyword])
            || mb_strlen($schema[$keyword], 'UTF-8') > $max))
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.'.$keyword, 'reason' => 'invalid_text']);
        }
    }

    private static function assert_enum(array $schema, string $path): void
    {
        if (array_key_exists('enum', $schema) && (! is_array($schema['enum']) || ! array_is_list($schema['enum'])
            || $schema['enum'] === [] || count($schema['enum']) > 100))
        {
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.enum', 'reason' => 'non_empty_array_required']);
        }
        if (isset($schema['enum']))
        {
            foreach ($schema['enum'] as $value)
            {
                if ($value !== NULL && ! is_scalar($value))
                    throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.enum', 'reason' => 'scalar_values_only']);
                if (is_float($value) && ! is_finite($value))
                    throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.enum', 'reason' => 'finite_number_required']);
            }
            if (count(array_unique(array_map([self::class, 'json_key'], $schema['enum']))) !== count($schema['enum']))
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.enum', 'reason' => 'duplicate_value']);
            }
        }
    }

    private static function assert_integer_keywords(array $schema, string $path, bool $is_string, bool $is_array): void
    {
        foreach (['minLength', 'maxLength'] as $key)
        {
            if (array_key_exists($key, $schema) && ( ! $is_string || ! is_int($schema[$key]) || $schema[$key] < 0 || $schema[$key] > 10000))
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.'.$key, 'reason' => 'invalid_string_limit']);
        }
        foreach (['minItems', 'maxItems'] as $key)
        {
            if (array_key_exists($key, $schema) && ( ! $is_array || ! is_int($schema[$key]) || $schema[$key] < 0 || $schema[$key] > 1000))
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.'.$key, 'reason' => 'invalid_array_limit']);
        }
        if (isset($schema['minLength'], $schema['maxLength']) && $schema['minLength'] > $schema['maxLength'])
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path, 'reason' => 'invalid_length_range']);
        if (isset($schema['minItems'], $schema['maxItems']) && $schema['minItems'] > $schema['maxItems'])
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path, 'reason' => 'invalid_items_range']);
        if (array_key_exists('uniqueItems', $schema) && ( ! $is_array || ! is_bool($schema['uniqueItems'])))
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.uniqueItems', 'reason' => 'invalid_unique_items']);
    }

    private static function assert_numeric_keywords(array $schema, string $path, bool $is_number): void
    {
        foreach (['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum'] as $key)
        {
            if (array_key_exists($key, $schema) && ( ! $is_number
                || (! is_int($schema[$key]) && ! is_float($schema[$key]))
                || (is_float($schema[$key]) && ! is_finite($schema[$key]))))
            {
                throw new Prx406_Error('invalid_schema', 400, ['field' => $path.'.'.$key, 'reason' => 'invalid_numeric_limit']);
            }
        }
        if (isset($schema['minimum'], $schema['maximum']) && $schema['minimum'] > $schema['maximum'])
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path, 'reason' => 'invalid_numeric_range']);
        if (isset($schema['exclusiveMinimum'], $schema['exclusiveMaximum'])
            && $schema['exclusiveMinimum'] >= $schema['exclusiveMaximum'])
            throw new Prx406_Error('invalid_schema', 400, ['field' => $path, 'reason' => 'invalid_exclusive_range']);
    }

    private static function contains(array $values, $data): bool
    {
        foreach ($values as $value) if (self::same_json($value, $data)) return TRUE;
        return FALSE;
    }

    private static function same_json($left, $right): bool
    {
        return self::json_key($left) === self::json_key($right);
    }

    private static function canonical_json_value($value)
    {
        if (is_object($value))
        {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);
            $object = new stdClass;
            foreach ($properties as $key => $child) $object->{$key} = self::canonical_json_value($child);
            return $object;
        }
        if (is_array($value))
        {
            if (array_is_list($value)) return array_map([self::class, 'canonical_json_value'], $value);
            ksort($value, SORT_STRING);
            foreach ($value as $key => $child) $value[$key] = self::canonical_json_value($child);
            return $value;
        }
        // JSON numbers are mathematically equal across `1` and `1.0`; normalize
        // negative zero as well before enum/const/uniqueItems comparisons.
        if (is_float($value) && $value == 0.0) return 0;
        return $value;
    }

    public static function json_key($value): string
    {
        return json_encode(
            self::canonical_json_value($value),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }
}
