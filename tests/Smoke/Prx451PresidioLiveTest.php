<?php
use PHPUnit\Framework\TestCase;

/**
 * prx451 против настоящего контейнера Presidio Analyzer v2.x.
 *
 * Пропускается, если PRX451_LIVE_URL не задан: обычный прогон внешних сервисов
 * не вызывает. Запуск:
 *   PRX451_LIVE_URL=http://127.0.0.1:4000 php tests/Support/mini_runner.php Prx451PresidioLive
 *
 * Проверяет то, чего не видит фейк: ad_hoc_recognizers принимаются настоящим
 * Presidio (Python `regex`), смещения в кодовых точках совпадают с mb_substr,
 * встроенные распознаватели дают email/карту/IBAN/IP/URL/телефон.
 */
class Prx451PresidioLiveTest extends TestCase
{
    private function analyze(string $text, array $options = []): array
    {
        $url = (string) getenv('PRX451_LIVE_URL');
        if ($url === '') $this->markTestSkipped('PRX451_LIVE_URL не задан');

        $config = Service_Prx451_Detector::config();
        $config['presidio'] = array_replace($config['presidio'], ['base_url' => rtrim($url, '/'), 'api_key' => '', 'timeout' => 60]);
        $rules = Service_Prx451_Rules::all();
        $options = Service_Prx451_Detector::options($options, $config);
        $request = Service_Prx451_Detector::presidio_request($config, $rules, $options['language'], $options['categories']);
        $chunks = Service_Prx451_Chunker::split($text, (int) $config['limits']['chunk_bytes'], (int) $config['limits']['chunk_overlap_bytes']);
        $responses = Service_Prx451_Presidio::analyze_many($config['presidio'], array_column($chunks, 'text'), $request);

        return Service_Prx451_Normalizer::details($chunks, $responses, $config, $rules, $options);
    }

    public function test_health(): void
    {
        $url = (string) getenv('PRX451_LIVE_URL');
        if ($url === '') $this->markTestSkipped('PRX451_LIVE_URL не задан');
        $config = Service_Prx451_Detector::config()['presidio'];
        $this->assertTrue(Service_Prx451_Presidio::health(array_replace($config, ['base_url' => rtrim($url, '/')]))['ok']);
    }

    public function test_custom_rules_and_builtins_on_real_presidio(): void
    {
        $text = "<?php\n// Конфиг: пароль и ключи\n\$password = 'admin123';\nstripe.api_key = 'sk_live_abc123xyz456';\n"
            ."AWS_ACCESS_KEY_ID=AKIAIOSFODNN7EXAMPLE\ntoken = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjMifQ.dBjftJeZ4CVPmB92K27uhbUJU1p1r_wW1gFWFOEjXk'\n"
            ."// Связь: user@example.com, тел. 212-555-5555, ip 10.1.2.3, https://corp.example.ru/x\n"
            ."// Оплата: 4111 1111 1111 1111, IBAN DE89370400440532013000, SWIFT DEUTDEFF, дата рождения 12.05.1985\n";
        $details = $this->analyze($text);
        $found = [];
        foreach ($details as $d)
        {
            $this->assertSame($d['original_value'], mb_substr($text, $d['start_index'], $d['end_index'] - $d['start_index']), 'смещения в символах');
            $found[$d['type']][] = $d['original_value'];
        }

        $this->assertContains("password = 'admin123'", $found['password_pattern'] ?? []);
        $this->assertContains('sk_live_abc123xyz456', $found['api_key'] ?? []);
        $this->assertContains('AKIAIOSFODNN7EXAMPLE', $found['api_key'] ?? []);
        $this->assertContains('eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjMifQ.dBjftJeZ4CVPmB92K27uhbUJU1p1r_wW1gFWFOEjXk', $found['jwt'] ?? []);
        $this->assertContains('user@example.com', $found['email'] ?? []);
        $this->assertContains('4111 1111 1111 1111', $found['credit_card'] ?? []);
        $this->assertContains('DE89370400440532013000', $found['iban'] ?? []);
        $this->assertContains('DEUTDEFF', $found['swift_bic'] ?? []);
        $this->assertContains('10.1.2.3', $found['ip_address'] ?? []);
        $this->assertContains('https://corp.example.ru/x', $found['url'] ?? []);
        $this->assertContains('212-555-5555', $found['phone'] ?? []);
        // Как password_pattern, дата рождения возвращается вместе с подписью поля.
        $this->assertContains('дата рождения 12.05.1985', $found['birth_date'] ?? []);
        $this->assertArrayNotHasKey('domain', $found, 'домен внутри email и URL подавлен');
    }

    public function test_category_filter_is_applied_by_presidio_entities(): void
    {
        $details = $this->analyze("mail user@example.com password = 'x1y2z3w4'", ['categories' => ['credentials']]);
        $this->assertSame(['credentials'], array_values(array_unique(array_column($details, 'category'))));
    }

    /** PRX451_LIVE_BIG=1: файл 10 МиБ целиком — нарезка, параллельные запросы, координаты. */
    public function test_ten_mebibytes_on_real_presidio(): void
    {
        if ( ! getenv('PRX451_LIVE_BIG')) $this->markTestSkipped('PRX451_LIVE_BIG не задан');
        $block = str_repeat("    \$value = compute(\$input, 42); // обычная строка кода без секретов\n", 300);
        $text = '';
        $expect = [];
        while (strlen($text) < 10 * 1024 * 1024 - 50000)
        {
            $text .= $block;
            $expect[] = mb_strlen($text) + mb_strlen("\$apiKey = '");
            $text .= "\$apiKey = 'ghp_1234567890abcdefghijklmnopqrstuvwxyz';\n";
        }
        $started = microtime(TRUE);
        $details = $this->analyze($text, ['categories' => ['api_keys']]);
        fwrite(STDERR, sprintf("  live 10 MiB: %d находок за %.1f с\n", count($details), microtime(TRUE) - $started));
        $this->assertSame($expect, array_column($details, 'start_index'));
    }
}
