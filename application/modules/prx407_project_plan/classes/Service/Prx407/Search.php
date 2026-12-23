<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Гибридный поиск: ключевые слова (BM25 по основам слов) + косинус эмбеддингов.
 * Векторов может не быть — тогда работают одни слова. Одинаковый вход даёт одинаковый порядок.
 */
final class Service_Prx407_Search
{
    private const K1 = 1.2;
    private const B = 0.6;
    private const VECTOR_WEIGHT = 0.5;
    /** Ниже — совпадение случайное: строка остаётся без источников и LLM не вызывается. */
    private const MIN_COVERAGE = 0.34;
    private const MIN_COSINE = 0.62;

    private array $docs = [];
    private array $df = [];
    private float $average = 1.0;

    /** @param array<string, array{text:string, vector:?string, model:?string}> $docs */
    public function __construct(array $docs)
    {
        $total = 0;
        foreach ($docs as $id => $doc)
        {
            $words = Prx407_Text::words($doc['text']);
            foreach ($words as $w) $this->df[$w] = ($this->df[$w] ?? 0) + 1;
            $total += count($words);
            $this->docs[$id] = ['words' => array_flip($words), 'size' => count($words),
                'vector' => self::unpack($doc['vector'] ?? NULL), 'model' => $doc['model'] ?? NULL];
        }
        $this->average = max(1.0, $total / max(1, count($docs)));
    }

    /**
     * @param string   $title  название строки: доля его слов в тексте решает, есть ли совпадение
     * @param string[] $extra  синонимы и названия связанных работ
     * @return array<string, float> id → оценка, по убыванию
     */
    public function rank(string $title, array $extra = [], ?string $vector = NULL, ?string $model = NULL, int $limit = 6): array
    {
        $main = Prx407_Text::words($title);
        $phrases = array_filter(array_map([Prx407_Text::class, 'words'], $extra));
        $query = self::unpack($vector);
        $n = count($this->docs);
        $scores = [];
        foreach ($this->docs as $id => $doc)
        {
            $coverage = $this->coverage($main, $doc['words']);
            foreach ($phrases as $phrase) $coverage = max($coverage, 0.95 * $this->coverage($phrase, $doc['words']));
            $cosine = $query !== NULL && $doc['vector'] !== NULL && $doc['model'] === $model ? self::cosine($query, $doc['vector']) : 0.0;
            if ($coverage < self::MIN_COVERAGE && $cosine < self::MIN_COSINE) continue;

            $bm25 = 0.0;
            foreach ($main as $w)
            {
                if ( ! isset($doc['words'][$w])) continue;
                $idf = log(1 + ($n - $this->df[$w] + 0.5) / ($this->df[$w] + 0.5));
                $bm25 += $idf * (self::K1 + 1) / (1 + self::K1 * (1 - self::B + self::B * $doc['size'] / $this->average));
            }
            $scores[(string) $id] = round($coverage + $bm25 / (4 + $bm25) + self::VECTOR_WEIGHT * max(0.0, $cosine), 6);
        }
        uksort($scores, static fn ($a, $b) => ($scores[$b] <=> $scores[$a]) ?: strnatcmp((string) $a, (string) $b));
        return array_slice($scores, 0, $limit, TRUE);
    }

    /** Доля слов запроса в документе с весом редкости: «испытания» весят меньше, чем «обледенение». */
    private function coverage(array $words, array $doc): float
    {
        $all = $hit = 0.0;
        $n = count($this->docs);
        foreach ($words as $w)
        {
            $weight = log(1 + $n / (1 + ($this->df[$w] ?? 0))) + 0.1;
            $all += $weight;
            if (isset($doc[$w])) $hit += $weight;
        }
        return $all > 0 ? $hit / $all : 0.0;
    }

    /** @param float[] $vector */
    public static function pack(array $vector): string
    {
        return base64_encode(pack('g*', ...array_map('floatval', $vector)));
    }

    /** @return float[]|null */
    private static function unpack(?string $vector): ?array
    {
        if ($vector === NULL || $vector === '') return NULL;
        $bytes = base64_decode($vector, TRUE);
        if ($bytes === FALSE || $bytes === '' || strlen($bytes) % 4 !== 0) return NULL;
        $vector = array_values(unpack('g*', $bytes));
        $norm = 0.0;
        foreach ($vector as $x) $norm += $x * $x;
        if ( ! is_finite($norm) || $norm <= 0) return NULL;
        $norm = sqrt($norm);
        foreach ($vector as $i => $x) $vector[$i] = $x / $norm;
        return $vector;
    }

    /** Векторы уже нормированы. */
    private static function cosine(array $a, array $b): float
    {
        if (count($a) !== count($b)) return 0.0;
        $dot = 0.0;
        foreach ($a as $i => $x) $dot += $x * $b[$i];
        return $dot;
    }
}
