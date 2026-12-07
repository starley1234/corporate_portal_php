<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Внешний справочник НСИ (НСИ ERP) — только чтение.
 *
 * Контракт (README модуля, «Внешний НСИ»):
 *   POST {url}            PRX400_CATALOG_URL — полный адрес эндпоинта поиска
 *   Content-Type: application/json
 *   {"search": "<текст>"} → массив найденных позиций, не больше 15 шт:
 *   [{nsi_erp_okb_id, nsi_erp_okb_code, nsi_erp_okb_desc, nsi_erp_okb_unit,
 *     nsi_erp_okb_delete, …}]
 * Код позиции — nsi_erp_okb_code (идентичность в любом источнике), наименование —
 * nsi_erp_okb_desc (фолбэк — nsi_erp_okb_name), единица — nsi_erp_okb_unit;
 * записи с nsi_erp_okb_delete = "1" пропускаются. Отдельного эндпоинта
 * «позиция по коду» нет — by_code ищет код и берёт точное совпадение.
 * Авторизация — Authorization: Bearer PRX400_CATALOG_TOKEN (если задан).
 *
 * Сбой источника — доменная ошибка catalog_unavailable (503), а не «пустой
 * справочник»: разбор не должен молча пометить все позиции «новыми».
 * Ответы кешируются на время запроса (одна партия строк — один разбор) и в
 * БД (prx_400_catalog_cache): свежий ответ — cache_ttl секунд, при сбое
 * источника — ответ не старше stale_ttl (stale-if-error); сколько раз так
 * выручил кеш, отдаёт take_stale() — разбор помечается catalog_stale.
 */
final class Prx400_Catalog_Http implements Prx400_Catalog_Provider
{
    private const MAX_RESPONSE_BYTES = 2097152;
    /** Справочник отдаёт не больше 15 позиций на запрос — больше и не просим. */
    private const RESULT_LIMIT = 15;

    /** @var array<string, array> */
    private array $memo = [];
    private string $url;
    private string $token;
    private int $timeout_ms;
    private int $cache_ttl;
    private int $stale_ttl;
    private int $stale = 0;
    /** @var callable|null тестовый транспорт: fn(string $url, string $body): array{0: int, 1: string} */
    private $transport;

    public function __construct(array $config, ?callable $transport = NULL)
    {
        $this->url = rtrim((string) ($config['url'] ?? ''), '/');
        $this->token = (string) ($config['token'] ?? '');
        $this->timeout_ms = max(200, (int) ($config['timeout_ms'] ?? 3000));
        $this->cache_ttl = max(0, (int) ($config['cache_ttl'] ?? 0));
        $this->stale_ttl = max(0, (int) ($config['stale_ttl'] ?? 0));
        $this->transport = $transport;
        if ( ! preg_match('~\Ahttps?://[^\s/?#]+~i', $this->url)) throw new Prx400_Error('catalog_config', 503);
    }

    public function name(): string
    {
        return 'http';
    }

    public function writable(): bool
    {
        return FALSE;
    }

    public function count(): ?int
    {
        return NULL;
    }

    public function batch(): callable
    {
        $limit = Service_Prx400_Limits::match()['candidates'];

        return fn (string $query): array => $this->search($query, $limit);
    }

    public function search(string $query, int $limit): array
    {
        $query = mb_substr(trim($query), 0, 500);
        if ($query === '') return [];
        $limit = max(1, min(self::RESULT_LIMIT, $limit));
        // Ответ справочника от limit не зависит — кеш и memo один на запрос.
        $key = 's:'.$query;
        if ( ! isset($this->memo[$key]))
        {
            $this->memo[$key] = $this->cached($key, function () use ($query): array {
                return ['items' => $this->fetch($query)];
            })['items'];
        }

        return array_slice($this->memo[$key], 0, $limit);
    }

    public function by_code(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') return NULL;
        // Эндпоинта «позиция по коду» нет: ищем код и требуем точного совпадения.
        $key = 'c:'.$code;
        if ( ! array_key_exists($key, $this->memo))
        {
            $this->memo[$key] = $this->cached($key, function () use ($code): array {
                foreach ($this->fetch($code) as $item)
                {
                    if ($item['code'] === $code) return ['item' => $item];
                }

                return ['item' => NULL];
            })['item'];
        }

        return $this->memo[$key];
    }

    /** Сколько ответов с прошлого вызова пришло из устаревшего кеша (сбой источника); счётчик обнуляется. */
    public function take_stale(): int
    {
        $n = $this->stale;
        $this->stale = 0;

        return $n;
    }

    /**
     * Поисковый запрос к справочнику → нормализованные позиции (≤15).
     * Не-200 и не-массив (HTML вместо JSON, объект вместо списка) — тоже
     * catalog_unavailable: это сбой источника, а не «ничего не найдено».
     *
     * @return array<int, array>
     */
    private function fetch(string $query): array
    {
        [$status, $body] = $this->post(['search' => $query]);
        if ($status !== 200 OR ! is_array($body) OR ! array_is_list($body)) throw new Prx400_Error('catalog_unavailable', 503);

        return array_slice(array_values(array_filter(array_map([self::class, 'item'], $body))), 0, self::RESULT_LIMIT);
    }

    /**
     * Ответ через кеш БД: свежий — без запроса; иначе запрос, а при сбое
     * источника — ответ не старше stale_ttl. Сбой самого кеша (нет таблицы,
     * БД занята) не мешает работе с источником.
     */
    private function cached(string $key, callable $fetch): array
    {
        if ($this->cache_ttl <= 0 AND $this->stale_ttl <= 0) return $fetch();
        $db_key = hash('sha256', $this->url."\0".$key);
        $hit = NULL;
        try {
            $hit = Model_Prx400_CatalogCache::get($db_key);
        } catch (Throwable $e) {
            Log_Plain::event(Log::WARNING, 'prx400 stage=catalog_cache op=get error_type=:t', [':t' => get_class($e)]);
        }
        if ($hit !== NULL AND $hit['age'] < $this->cache_ttl) return $hit['payload'];

        try {
            $payload = $fetch();
        } catch (Prx400_Error $e) {
            if ($e->getMessage() !== 'catalog_unavailable' OR $hit === NULL OR $hit['age'] >= $this->stale_ttl) throw $e;
            $this->stale++;

            return $hit['payload'];
        }
        if ($this->cache_ttl > 0 OR $this->stale_ttl > 0)
        {
            try {
                Model_Prx400_CatalogCache::put($db_key, $payload);
            } catch (Throwable $e) {
                Log_Plain::event(Log::WARNING, 'prx400 stage=catalog_cache op=put error_type=:t', [':t' => get_class($e)]);
            }
        }

        return $payload;
    }

    /**
     * Позиция внешнего ответа (nsi_erp_okb_*) → позиция prx400; без кода или
     * наименования — NULL; удалённая в НСИ (delete = "1") не выдаётся.
     */
    public static function item($raw): ?array
    {
        if ( ! is_array($raw)) return NULL;
        if (trim((string) ($raw['nsi_erp_okb_delete'] ?? '0')) === '1') return NULL;
        $text = static fn ($v, int $max): string => is_string($v) || is_int($v) ? mb_substr(trim((string) $v), 0, $max) : '';
        $code = $text($raw['nsi_erp_okb_code'] ?? '', 64);
        // desc обычно несёт обозначение и полное наименование — основной текст
        // для матчинга; name — фолбэк, когда desc не заполнен.
        $name = $text($raw['nsi_erp_okb_desc'] ?? '', 4000) ?: $text($raw['nsi_erp_okb_name'] ?? '', 4000);
        if ($code === '' OR $name === '') return NULL;
        // Обозначение/наименование отдельными полями — в ключевые слова для скоринга.
        $keywords = mb_substr(trim(implode(' ', array_filter([
            $text($raw['nsi_erp_okb_designation'] ?? '', 255),
            $text($raw['nsi_erp_okb_designation_full'] ?? '', 255),
            $text($raw['nsi_erp_okb_name'] ?? '', 4000),
        ]))), 0, 500);

        return [
            'id' => 0, 'code' => $code, 'name' => $name,
            'unit' => $text($raw['nsi_erp_okb_unit'] ?? '', 16),
            'okei_code' => '',
            'keywords' => $keywords,
        ];
    }

    /** @return array{0: int, 1: mixed} HTTP-статус и разобранный JSON (NULL — не JSON) */
    private function post(array $payload): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if ($this->transport !== NULL)
        {
            [$status, $raw] = ($this->transport)($this->url, $body);
            return [(int) $status, json_decode((string) $raw, TRUE)];
        }

        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($this->token !== '') $headers[] = 'Authorization: Bearer '.$this->token;
        $raw = '';
        $ch = curl_init($this->url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POST => TRUE,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT_MS => $this->timeout_ms,
            CURLOPT_CONNECTTIMEOUT_MS => min(2000, $this->timeout_ms),
            CURLOPT_FOLLOWLOCATION => FALSE,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$raw): int {
                $raw .= $chunk;
                return strlen($raw) > self::MAX_RESPONSE_BYTES ? 0 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        if ($ok === FALSE OR $errno !== 0)
        {
            Log_Plain::event(Log::WARNING, 'prx400 stage=catalog_http errno=:e status=:s', [':e' => $errno, ':s' => $status]);
            throw new Prx400_Error('catalog_unavailable', 503);
        }

        return [$status, json_decode($raw, TRUE)];
    }
}
