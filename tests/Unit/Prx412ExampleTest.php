<?php

use PHPUnit\Framework\TestCase;

/**
 * Пример модуля: подключение, маршруты, права и политика в живом Kohana.
 * Логику страницы и API проверяет tests/Contracts/prx412_example.php без БД.
 *
 * Запуск: php tests/Support/mini_runner.php Prx412Example
 */
class Prx412ExampleTest extends TestCase
{
    public function test_module_is_connected_with_manifest_and_acl(): void
    {
        $this->assertArrayHasKey('prx412_example', Kohana::modules());

        $manifest = Manifest::all()['prx412_example'];
        $this->assertSame(412, $manifest['id']);
        $this->assertSame('/prx412_example', $manifest['href']);
        $this->assertSame('prx412.view', $manifest['acl']);

        $this->assertFalse(Prx_Actor::guest()->can('prx412.view'));
        $this->assertTrue((new Prx_Actor(1, ['admin']))->can('prx412.manage'));
    }

    public function test_routes_point_to_module_controllers(): void
    {
        $match = static fn (string $route, string $uri) => Route::get($route)->matches(Request::factory($uri)) ?: [];

        $index = $match('prx412_example', '/prx412_example');
        $this->assertSame('Prx412', $index['directory'] ?? NULL);
        $this->assertSame('Page', $index['controller'] ?? NULL);

        $api = $match('prx412_example_api', '/prx412_example/api');
        $this->assertSame('Api', $api['controller'] ?? NULL);

        $delete = $match('prx412_example_delete', '/prx412_example/delete/15');
        $this->assertSame('delete', $delete['action'] ?? NULL);
        $this->assertSame([], $match('prx412_example_delete', '/prx412_example/delete/0'));
    }

    public function test_policy_allows_only_author_and_admin(): void
    {
        $policy = new Policy_Prx412_Example;
        $row = ['id' => 3, 'created_by' => 7];

        $this->assertFalse($policy->view(Prx_Actor::guest(), $row));
        $this->assertFalse($policy->delete(new Prx_Actor(8, ['login']), $row));
        $this->assertTrue($policy->delete(new Prx_Actor(7, ['login']), $row));
        $this->assertTrue($policy->view(new Prx_Actor(9, ['admin']), $row));
    }

    public function test_empty_note_is_rejected_before_any_sql(): void
    {
        try
        {
            (new Service_Prx412_Example)->add(new Prx_Actor(1, ['admin']), "  \n ");
            $this->fail('Пустая заметка должна быть отклонена');
        }
        catch (Prx412_Error $e)
        {
            $this->assertSame(400, $e->getCode());
        }
    }
}
