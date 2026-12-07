<?php

use PHPUnit\Framework\TestCase;

/**
 * Поиск чувствительных данных: подключение в Kohana, scope API, маршруты, ACL.
 * Логику правил, нарезки и разбора Presidio проверяет tests/Contracts/prx451_detection.php.
 *
 * Запуск: php tests/Support/mini_runner.php Prx451Detection
 */
class Prx451DetectionTest extends TestCase
{
    public function test_config_loads_through_kohana(): void
    {
        $config = Kohana::$config->load('prx451_data_detection')->as_array();

        $this->assertSame(['credentials', 'tokens', 'api_keys', 'personal_data', 'financial', 'network'], $config['categories']);
        $this->assertSame('/analyze', $config['presidio']['analyze_path']);
        $this->assertSame(10485760, $config['limits']['max_text_bytes']);
        $this->assertContains('en', $config['languages']);
        foreach ($config['presidio_entities'] as $map)
        {
            $this->assertContains($map['category'], $config['categories']);
        }
    }

    public function test_rules_are_found_through_the_cascade(): void
    {
        $rules = Service_Prx451_Rules::all();

        $this->assertGreaterThanOrEqual(30, count($rules));
        $this->assertSame('credentials', $rules['PRX451_PASSWORD_ASSIGNMENT']['category']);
        // Свои правила есть во всех шести категориях: паспорт РФ и СНИЛС, BIC/SWIFT, host:port.
        $categories = array_unique(array_column($rules, 'category'));
        sort($categories);
        $this->assertSame(['api_keys', 'credentials', 'financial', 'network', 'personal_data', 'tokens'], $categories);
    }

    public function test_scope_is_declared_for_api_hub(): void
    {
        $scopes = Service_Prx150_Services::scopes();

        $this->assertArrayHasKey('prx451.analyze', $scopes);
        $this->assertSame('prx451_data_detection', $scopes['prx451.analyze']['module']);
        $this->assertGreaterThan(0, $scopes['prx451.analyze']['rate_limit']);
    }

    public function test_routes_and_acl(): void
    {
        $api = Route::get('prx451_data_detection_api');
        $this->assertSame(['controller' => 'Prx451_Api', 'action' => 'analyze'], array_intersect_key($api->matches(Request::factory('api/v1/data-detection/analyze')) ?: [], ['controller' => 1, 'action' => 1]));
        $page = Route::get('prx451_data_detection');
        $this->assertSame('Prx451_Page', ($page->matches(Request::factory('prx451_data_detection')) ?: [])['controller'] ?? NULL);

        $this->assertTrue(Prx_Acl::check(['admin'], 'prx451.view'));
        $this->assertTrue(Prx_Acl::check(['login'], 'prx451.view'));
        $this->assertFalse(Prx_Acl::check([], 'prx451.view'));
        $this->assertFalse(Prx_Acl::check(['login'], 'prx150.admin'));
    }
}
