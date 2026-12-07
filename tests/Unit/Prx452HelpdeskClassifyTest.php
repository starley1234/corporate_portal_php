<?php

use PHPUnit\Framework\TestCase;

/**
 * Классификация заявок: подключение в Kohana, лимиты, scope API, маршруты, ACL.
 * Логику входа и сборки ответа проверяет tests/Contracts/prx452_helpdesk_classify.php,
 * приём результата воркера — tests/Smoke/Prx452ClassifyResultTest.php.
 *
 * Запуск: php tests/Support/mini_runner.php Prx452HelpdeskClassify
 */
class Prx452HelpdeskClassifyTest extends TestCase
{
    public function test_limits_and_default_slices_load_through_kohana(): void
    {
        $limits = Service_Prx452_Limits::all();
        $this->assertSame(20000, $limits['max_content_chars']);
        $this->assertSame(100, $limits['max_slices']);
        $this->assertSame(50, $limits['max_categories']);
        $this->assertSame(200, $limits['max_label_chars']);
        $this->assertGreaterThan(20000 * 4, Service_Prx452_Limits::max_body_bytes());

        $slices = Service_Prx452_Limits::default_slices();
        $this->assertCount(41, $slices);
        $this->assertSame(['id' => 30, 'name' => 'Тип ПО/системы'], array_intersect_key($slices[29], ['id' => 1, 'name' => 1]));
    }

    public function test_scope_and_channel(): void
    {
        $scopes = Service_Prx150_Services::scopes();
        $this->assertArrayHasKey(Service_Prx452_Classification::SCOPE, $scopes);
        $this->assertSame('prx452_helpdesk_classify', $scopes['prx452.classify']['module']);
        $this->assertSame('helpdesk.classify', Service_Prx452_Classification::CHANNEL);
        $this->assertContains('classification_incomplete', Service_Prx452_Classification::FAILED_CODES);
    }

    public function test_routes_and_acl(): void
    {
        $match = static fn (string $route, string $uri) => Route::get($route)->matches(Request::factory($uri)) ?: [];

        $this->assertSame('Prx452_Api', $match('prx452_helpdesk_api', 'api/v1/helpdesk-classifications')['controller'] ?? NULL);
        $this->assertSame('17', $match('prx452_helpdesk_api', 'api/v1/helpdesk-classifications/17')['id'] ?? NULL);
        $this->assertSame('slices', $match('prx452_helpdesk_slices', 'api/v1/helpdesk-classifications/default-slices')['action'] ?? NULL);
        $this->assertSame('Prx452_Page', $match('prx452_helpdesk_classify', 'prx452_helpdesk_classify')['controller'] ?? NULL);
        $this->assertSame('input', $match('prx452_worker', 'prx452_helpdesk_classify/worker/5/input')['action'] ?? NULL);

        $this->assertTrue(Prx_Acl::check(['admin'], 'prx452.ui'));
        $this->assertTrue(Prx_Acl::check(['login'], 'prx452.ui'));
        $this->assertFalse(Prx_Acl::check([], 'prx452.ui'));
    }
}
