<?php

use PHPUnit\Framework\TestCase;

/**
 * Пример модуля: подключение, два общих маршрута, права и валидация в живом Kohana.
 * Контракт сервиса без БД проверяет tests/Contracts/prx412_example.php,
 * HTML-страницу — tests/E2e/http_smoke.py.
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

    public function test_generic_routes_point_to_module_controllers(): void
    {
        $match = static fn (string $route, string $uri) => Route::get($route)->matches(Request::factory($uri)) ?: [];

        $index = $match('prx412_example', '/prx412_example');
        $this->assertSame('Prx412', $index['directory'] ?? NULL);
        $this->assertSame('Page', $index['controller'] ?? NULL);
        $this->assertSame('index', $index['action'] ?? NULL);

        $delete = $match('prx412_example', '/prx412_example/delete/15');
        $this->assertSame('Page', $delete['controller'] ?? NULL);
        $this->assertSame('delete', $delete['action'] ?? NULL);
        $this->assertSame('15', $delete['id'] ?? NULL);
        $this->assertSame([], $match('prx412_example', '/prx412_example/delete/0'));

        $api = $match('prx412_example_api', '/prx412_example/api');
        $this->assertSame('Api', $api['controller'] ?? NULL);
        $this->assertSame('index', $api['action'] ?? NULL);
    }

    public function test_guest_is_denied_before_any_sql(): void
    {
        $service = new Service_Prx412_Example;
        $this->assertSame([], $service->list_for(Prx_Actor::guest()));

        try
        {
            $service->add(Prx_Actor::guest(), 'заметка');
            $this->fail('Гость не должен создавать заметки');
        }
        catch (HTTP_Exception $e)
        {
            $this->assertSame(403, $e->getCode());
        }
    }

    public function test_invalid_notes_are_rejected_with_domain_error_before_any_sql(): void
    {
        $service = new Service_Prx412_Example;
        $admin = new Prx_Actor(1, ['admin']);

        foreach ([
            ["\x80\x81", 400, 'invalid_utf8'],
            ["  \n ", 400, 'empty_note'],
            [str_repeat('a', Service_Prx412_Example::MAX_NOTE_CHARS + 1), 413, 'note_too_long'],
        ] as [$input, $status, $code])
        {
            try
            {
                $service->add($admin, $input);
                $this->fail('Ожидалась ошибка '.$code);
            }
            catch (Prx412_Error $e)
            {
                $this->assertTrue($e instanceof Prx_DomainError);
                $this->assertSame($status, $e->getCode());
                $this->assertSame($code, $e->getMessage());
            }
        }
    }
}
