<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Поиск чувствительных данных — публичный фасад модуля prx451.
 *
 * Находит персональные данные, пароли, токены, API-ключи, финансовые и сетевые
 * идентификаторы в тексте, коде, JSON, XML, HTML и Markdown. Контент не
 * маскируется, не изменяется и не сохраняется: ответ возвращает найденные
 * значения с координатами (смещения в символах Unicode, конец не включается).
 *
 *   $result = Service_Prx451_Detector::analyze($bytes, ['input_type' => 'code'], $actor->id());
 *
 * Другие модули вызывают только этот класс; Input/Chunker/Presidio/Normalizer —
 * внутренняя структура.
 */
class Service_Prx451_Detector
{
    public const MODULE = 'prx451';
    public const SCOPE = 'prx451.analyze';

    /**
     * Анализ строки (байты в UTF-8, ASCII или ISO-8859-1).
     *
     * @param array $options input_type, language, encoding, categories, min_score
     * @param string|null $filename исходное имя файла (не логируется и не возвращается)
     * @return array {status, input_type, input_length, encoding, language, found_count,
     *                truncated, categories, details[]}
     */
    public static function analyze(string $bytes, array $options = [], ?int $initiator_id = NULL, ?int $api_client_id = NULL, ?string $filename = NULL): array
    {
        // $filename — содержимое пришло файлом: тип по расширению и суффикс `_file`.
        return self::_run($bytes, $options, $filename, $initiator_id, $api_client_id);
    }

    /** Анализ загруженного файла (`$_FILES['file']`), до limits.max_text_bytes. */
    public static function analyze_upload($upload, array $options = [], ?int $initiator_id = NULL, ?int $api_client_id = NULL): array
    {
        $config = self::config();
        $file = Service_Prx451_Input::read_upload($upload, (int) $config['limits']['max_text_bytes']);

        return self::_run($file['bytes'], $options, $file['name'], $initiator_id, $api_client_id);
    }

    /** PHP отбрасывает тело больше post_max_size ещё до контроллера. */
    public static function assert_request_size(int $length, string $post_max, int $max_body = 0): void
    {
        $value = trim($post_max);
        $limit = (int) $value;
        $unit = strtolower(substr($value, -1));
        if (in_array($unit, ['k', 'm', 'g'], TRUE)) $limit *= 1024 ** (strpos('kmg', $unit) + 1);
        if ($max_body > 0 AND ($limit <= 0 OR $max_body < $limit)) $limit = $max_body;
        if ($limit > 0 AND $length > $limit) throw new Prx451_Error('text_too_large', 413, ['limit_bytes' => $limit]);
    }

    /** Настройки для страницы проверки: адрес без секрета, лимиты, правила. */
    public static function summary(): array
    {
        $config = self::config();
        $rules = Service_Prx451_Rules::all();
        $by_category = array_fill_keys($config['categories'], []);

        foreach ($rules as $rule)
        {
            $by_category[$rule['category']][] = $rule['id'];
        }
        foreach ($config['presidio_entities'] as $entity => $map)
        {
            $by_category[$map['category']][] = 'presidio:'.$entity;
        }

        return [
            'base_url' => (string) $config['presidio']['base_url'],
            'timeout' => (int) $config['presidio']['timeout'],
            'total_timeout' => (int) $config['presidio']['total_timeout'],
            'concurrency' => (int) $config['presidio']['concurrency'],
            'has_key' => (string) $config['presidio']['api_key'] !== '',
            'languages' => $config['languages'],
            'max_bytes' => (int) $config['limits']['max_text_bytes'],
            'chunk_bytes' => (int) $config['limits']['chunk_bytes'],
            'min_score' => (float) $config['min_score'],
            'categories' => $config['categories'],
            'rules' => $by_category,
            'rule_count' => count($rules),
            'input_types' => Service_Prx451_Input::INPUT_TYPES,
            'preview_chars' => (int) $config['limits']['preview_chars'],
        ];
    }

    /** Доступность контейнера Presidio (GET /health, 3 с). */
    public static function health(): array
    {
        return Service_Prx451_Presidio::health(self::config()['presidio']);
    }

    public static function config(): array
    {
        return Kohana::$config->load('prx451_data_detection')->as_array();
    }

    /**
     * Проверенные параметры запроса. Неизвестные ключи игнорируются,
     * известные с неверным значением — 422 с именем поля.
     */
    public static function options(array $input, array $config): array
    {
        foreach (['language', 'categories', 'min_score', 'input_type', 'encoding'] as $field)
        {
            if (isset($input[$field]) AND ! is_scalar($input[$field]) AND ! ($field === 'categories' AND is_array($input[$field])))
            {
                throw new Prx451_Error('invalid_option', 422, ['field' => $field]);
            }
        }

        $language = strtolower(trim((string) ($input['language'] ?? '')));
        $languages = (array) $config['languages'];
        if ($language === '')
        {
            $language = (string) ($languages[0] ?? 'en');
        }
        elseif ( ! in_array($language, $languages, TRUE))
        {
            throw new Prx451_Error('invalid_option', 422, ['field' => 'language', 'allowed' => $languages]);
        }

        $categories = NULL;
        if (isset($input['categories']) AND $input['categories'] !== '' AND $input['categories'] !== [])
        {
            $list = is_array($input['categories']) ? $input['categories'] : explode(',', (string) $input['categories']);
            $categories = [];
            foreach ($list as $category)
            {
                $category = is_scalar($category) ? trim((string) $category) : '';
                if ( ! in_array($category, $config['categories'], TRUE))
                {
                    throw new Prx451_Error('invalid_option', 422, ['field' => 'categories', 'allowed' => $config['categories']]);
                }
                $categories[] = $category;
            }
            $categories = array_values(array_unique($categories));
        }

        $min_score = (float) $config['min_score'];
        if (isset($input['min_score']) AND $input['min_score'] !== '')
        {
            $value = filter_var($input['min_score'], FILTER_VALIDATE_FLOAT);
            if ($value === FALSE OR $value < 0 OR $value > 1)
            {
                throw new Prx451_Error('invalid_option', 422, ['field' => 'min_score']);
            }
            $min_score = (float) $value;
        }

        return [
            'language' => $language,
            'categories' => $categories,
            'min_score' => $min_score,
            'input_type' => Service_Prx451_Input::input_type_option($input['input_type'] ?? NULL),
            'encoding' => Service_Prx451_Input::encoding_option($input['encoding'] ?? NULL),
        ];
    }

    /** Тело запроса к Presidio без текста: язык, сущности, кастомные правила. */
    public static function presidio_request(array $config, array $rules, string $language, ?array $categories): array
    {
        $ad_hoc = Service_Prx451_Rules::ad_hoc($language, $categories, $rules);
        $entities = array_column($ad_hoc, 'supported_entity');

        foreach ($config['presidio_entities'] as $entity => $map)
        {
            if ($categories === NULL OR in_array($map['category'], $categories, TRUE))
            {
                $entities[] = $entity;
            }
        }

        return [
            'language' => $language,
            'entities' => array_values(array_unique($entities)),
            'ad_hoc_recognizers' => $ad_hoc,
            'return_decision_process' => FALSE,
        ];
    }

    // ---------------------------------------------------------------------

    protected static function _run(string $bytes, array $input, ?string $filename, ?int $initiator_id, ?int $api_client_id): array
    {
        $config = self::config();
        $options = self::options($input, $config);

        if ($bytes === '')
        {
            throw new Prx451_Error('text_required', 400);
        }

        if (strlen($bytes) > (int) $config['limits']['max_text_bytes'])
        {
            throw new Prx451_Error('text_too_large', 413, ['limit_bytes' => (int) $config['limits']['max_text_bytes']]);
        }

        $decoded = Service_Prx451_Input::decode($bytes, $options['encoding']);
        $text = $decoded['text'];
        unset($bytes);

        if (strlen($text) > (int) $config['limits']['max_text_bytes'])
        {
            // ISO-8859-1 → UTF-8 может удвоить размер.
            throw new Prx451_Error('text_too_large', 413, ['limit_bytes' => (int) $config['limits']['max_text_bytes']]);
        }

        $input_type = Service_Prx451_Input::input_type($text, $options['input_type'], $filename, $filename !== NULL, (array) $config['extensions']);
        $length = mb_strlen($text, 'UTF-8');
        $started = microtime(TRUE);

        $details = [];
        $chunks = [];

        if (trim($text) !== '')
        {
            $rules = Service_Prx451_Rules::all();
            $request = self::presidio_request($config, $rules, $options['language'], $options['categories']);
            $chunks = Service_Prx451_Chunker::split($text, (int) $config['limits']['chunk_bytes'], (int) $config['limits']['chunk_overlap_bytes']);
            $responses = Service_Prx451_Presidio::analyze_many($config['presidio'], array_column($chunks, 'text'), $request);
            $details = Service_Prx451_Normalizer::details($chunks, $responses, $config, $rules, $options);
        }

        $total = count($details);
        $summary = Service_Prx451_Normalizer::summary($details, $config['categories']);
        $truncated = $total > (int) $config['limits']['max_findings'];
        if ($truncated)
        {
            $details = array_slice($details, 0, (int) $config['limits']['max_findings']);
        }

        $details = Service_Prx451_Normalizer::add_lines($text, $details);
        $ms = (int) round((microtime(TRUE) - $started) * 1000);

        // Только размеры и счётчики: ни текста, ни найденных значений, ни имени файла.
        Log_Plain::event(Log::INFO, 'prx451 analyzed chars=:chars chunks=:chunks found=:found type=:type ms=:ms', [
            ':chars' => $length, ':chunks' => count($chunks), ':found' => $total, ':type' => $input_type, ':ms' => $ms,
        ]);
        Event::publish('prx451.content.analyzed', [
            'api_client_id' => $api_client_id,
            'input_type' => $input_type,
            'input_length' => $length,
            'found_count' => $total,
            'chunks' => count($chunks),
            'duration_ms' => $ms,
            'categories' => $summary,
        ], $initiator_id);

        return [
            'status' => 'success',
            'input_type' => $input_type,
            'input_length' => $length,
            'encoding' => $decoded['encoding'],
            'language' => $options['language'],
            'found_count' => $total,
            'truncated' => $truncated,
            'categories' => $summary,
            'details' => array_map(static function (array $d): array {
                return [
                    'type' => $d['type'],
                    'category' => $d['category'],
                    'start_index' => $d['start_index'],
                    'end_index' => $d['end_index'],
                    'original_value' => $d['original_value'],
                    'score' => $d['score'],
                    'rule' => $d['rule'],
                    'line' => $d['line'],
                ];
            }, $details),
        ];
    }
}
