<?php defined('SYSPATH') or die('No direct script access.');

/**
 * HTTP-клиент Presidio Analyzer: POST /analyze, GET /health.
 *
 * Контракт контейнера (Presidio v2.x):
 *   запрос  {text, language, entities, ad_hoc_recognizers}
 *   ответ   [{entity_type, start, end, score, analysis_explanation}, …]
 * start/end — смещения в символах Unicode внутри переданного текста.
 *
 * Фрагменты уходят параллельно (curl_multi, окно `concurrency`). Анализ
 * fail-closed: отказ хотя бы одного фрагмента — ошибка всего запроса, потому
 * что «ничего не найдено» по непроверенной части хуже явной ошибки.
 * Потребителю не отдаются адрес контейнера, его HTML и тексты ошибок.
 */
class Service_Prx451_Presidio
{
    /**
     * @param string[] $texts фрагменты
     * @return list<list<array{entity_type: string, start: int, end: int, score: float}>>
     */
    public static function analyze_many(array $config, array $texts, array $request): array
    {
        $url = self::_url($config, (string) $config['analyze_path']);
        $deadline = microtime(TRUE) + (int) $config['total_timeout'];
        $max_bytes = (int) $config['max_response_bytes'];
        $window = max(1, (int) $config['concurrency']);

        $results = [];
        $queue = array_keys($texts);
        $multi = curl_multi_init();
        $active = [];

        try
        {
            while ($queue OR $active)
            {
                while ($queue AND count($active) < $window)
                {
                    $index = array_shift($queue);
                    $body = json_encode(['text' => $texts[$index]] + $request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                    if ($body === FALSE)
                    {
                        throw new Prx451_Error('invalid_text', 422);
                    }

                    $state = (object) ['index' => $index, 'body' => '', 'oversized' => FALSE];
                    $handle = self::_handle($config, $url, $body, $state, $max_bytes);
                    curl_multi_add_handle($multi, $handle);
                    $active[(int) spl_object_id($handle)] = [$handle, $state];
                }

                do
                {
                    $code = curl_multi_exec($multi, $running);
                }
                while ($code === CURLM_CALL_MULTI_PERFORM);

                if ($code !== CURLM_OK)
                {
                    throw new Prx451_Error('presidio_unavailable', 503);
                }

                while ($info = curl_multi_info_read($multi))
                {
                    $handle = $info['handle'];
                    $key = (int) spl_object_id($handle);
                    [, $state] = $active[$key];
                    unset($active[$key]);

                    $errno = (int) $info['result'];
                    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                    curl_multi_remove_handle($multi, $handle);
                    curl_close($handle);

                    if ($state->oversized)
                    {
                        throw new Prx451_Error('presidio_invalid_response', 502, ['reason' => 'response_too_large']);
                    }

                    self::_transport_error($errno);
                    $results[$state->index] = self::parse($status, $state->body, mb_strlen($texts[$state->index], 'UTF-8'));
                }

                if (microtime(TRUE) > $deadline)
                {
                    throw new Prx451_Error('presidio_timeout', 504);
                }

                if ($active)
                {
                    curl_multi_select($multi, 0.5);
                }
            }
        }
        finally
        {
            foreach ($active as [$handle])
            {
                curl_multi_remove_handle($multi, $handle);
                curl_close($handle);
            }
            curl_multi_close($multi);
        }

        ksort($results);

        return array_values($results);
    }

    /** Короткая проверка доступности контейнера для страницы. */
    public static function health(array $config): array
    {
        $started = microtime(TRUE);

        try
        {
            $url = self::_url($config, (string) $config['health_path']);
        }
        catch (Prx451_Error $e)
        {
            return ['ok' => FALSE, 'code' => $e->getMessage(), 'ms' => 0];
        }

        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => TRUE,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_FOLLOWLOCATION => FALSE,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => (bool) $config['verify_tls'],
            CURLOPT_SSL_VERIFYHOST => $config['verify_tls'] ? 2 : 0,
            CURLOPT_HTTPHEADER => self::_headers($config, 'text/plain'),
            CURLOPT_USERAGENT => 'PRX-DataDetection/1.0',
        ]);
        curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        $ms = (int) round((microtime(TRUE) - $started) * 1000);

        if ($errno !== 0)
        {
            return ['ok' => FALSE, 'code' => $errno === CURLE_OPERATION_TIMEDOUT ? 'presidio_timeout' : 'presidio_unavailable', 'ms' => $ms];
        }

        return ['ok' => $status === 200, 'code' => $status === 200 ? 'ok' : 'presidio_http_'.$status, 'ms' => $ms];
    }

    /**
     * Ответ /analyze → проверенный список сущностей.
     * Неожиданный формат или смещения за пределами фрагмента — 502.
     */
    public static function parse(int $status, string $body, int $text_length): array
    {
        if (in_array($status, [401, 403], TRUE))
        {
            // Это настройка доступа к контейнеру, не ключ потребителя.
            throw new Prx451_Error('presidio_auth', 503);
        }

        if ($status === 413)
        {
            throw new Prx451_Error('presidio_rejected', 502, ['reason' => 'payload_too_large']);
        }

        if ($status >= 400)
        {
            // Presidio отвечает 500 и на неподдерживаемый язык, и на сбой модели.
            throw new Prx451_Error('presidio_error', 502, ['upstream_status' => $status]);
        }

        $json = json_decode($body, TRUE);

        if ($status < 200 OR $status >= 300 OR ! is_array($json) OR ! array_is_list($json))
        {
            throw new Prx451_Error('presidio_invalid_response', 502, ['upstream_status' => $status]);
        }

        $out = [];
        foreach ($json as $item)
        {
            if ( ! is_array($item) OR ! isset($item['entity_type'], $item['start'], $item['end'])
                OR ! is_string($item['entity_type']) OR ! is_int($item['start']) OR ! is_int($item['end'])
                OR ! (is_int($item['score'] ?? NULL) OR is_float($item['score'] ?? NULL)))
            {
                throw new Prx451_Error('presidio_invalid_response', 502);
            }

            if ($item['start'] < 0 OR $item['end'] <= $item['start'] OR $item['end'] > $text_length)
            {
                throw new Prx451_Error('presidio_invalid_response', 502, ['reason' => 'offset_out_of_range']);
            }

            $out[] = [
                'entity_type' => mb_substr($item['entity_type'], 0, 64),
                'start' => $item['start'],
                'end' => $item['end'],
                'score' => max(0.0, min(1.0, (float) $item['score'])),
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------------

    protected static function _url(array $config, string $path): string
    {
        $url = rtrim((string) $config['base_url'], '/').$path;

        if ( ! preg_match('#\Ahttps?://[^/?\#\s]+#i', $url))
        {
            throw new Prx451_Error('presidio_config', 503);
        }

        return $url;
    }

    protected static function _headers(array $config, string $accept = 'application/json'): array
    {
        $headers = ['Accept: '.$accept, 'Expect:'];

        if ((string) $config['api_key'] !== '')
        {
            $scheme = trim((string) $config['auth_scheme']);
            $headers[] = $config['auth_header'].': '.($scheme !== '' ? $scheme.' ' : '').$config['api_key'];
        }

        return $headers;
    }

    /** @return resource|\CurlHandle */
    protected static function _handle(array $config, string $url, string $body, object $state, int $max_bytes)
    {
        $handle = curl_init($url);

        if ($handle === FALSE)
        {
            throw new Prx451_Error('presidio_unavailable', 503);
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => TRUE,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => FALSE,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($state, $max_bytes): int {
                if (strlen($state->body) + strlen($chunk) > $max_bytes)
                {
                    $state->oversized = TRUE;
                    return 0;
                }
                $state->body .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_HEADER => FALSE,
            CURLOPT_TIMEOUT => (int) $config['timeout'],
            CURLOPT_CONNECTTIMEOUT => (int) $config['connect_timeout'],
            CURLOPT_FOLLOWLOCATION => FALSE,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => (bool) $config['verify_tls'],
            CURLOPT_SSL_VERIFYHOST => $config['verify_tls'] ? 2 : 0,
            CURLOPT_HTTPHEADER => array_merge(self::_headers($config), ['Content-Type: application/json; charset=utf-8']),
            CURLOPT_USERAGENT => 'PRX-DataDetection/1.0',
        ]);

        return $handle;
    }

    protected static function _transport_error(int $errno): void
    {
        if ($errno === 0 OR $errno === CURLE_WRITE_ERROR)
        {
            // CURLE_WRITE_ERROR — это наш обрыв по лимиту, разобран выше.
            return;
        }

        if ($errno === CURLE_OPERATION_TIMEDOUT)
        {
            throw new Prx451_Error('presidio_timeout', 504);
        }

        throw new Prx451_Error('presidio_unavailable', 503);
    }
}
