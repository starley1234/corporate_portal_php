<?php

use PHPUnit\Framework\TestCase;

/**
 * Самопроверка: подключение, реестр проверок, права и политика в живом Kohana.
 * Прогон на настоящей БД проверяется вручную на стенде (docs/QUICK-CHECK.md),
 * контракт реестра без БД — tests/Contracts/prx413_selfcheck.php.
 *
 * Запуск: php tests/Support/mini_runner.php Prx413Selfcheck
 */
class Prx413SelfcheckTest extends TestCase
{
    public function test_module_is_connected_with_manifest_and_acl(): void
    {
        $this->assertArrayHasKey('prx413_selfcheck', Kohana::modules());

        $manifest = Manifest::all()['prx413_selfcheck'];
        $this->assertSame(413, $manifest['id']);
        $this->assertSame('/prx413_selfcheck', $manifest['href']);
        $this->assertSame('admin', $manifest['audience']);

        $this->assertFalse(Prx_Actor::guest()->can('prx413.view'));
        $this->assertTrue((new Prx_Actor(1, ['login']))->can('prx413.view') === FALSE);
        $this->assertTrue((new Prx_Actor(1, ['admin']))->can('prx413.run'));
    }

    public function test_registry_only_references_connected_modules(): void
    {
        $registry = Service_Prx413_Catalog::registry();
        $this->assertNotEmpty($registry);

        $connected = Manifest::all();
        foreach ($registry as $name => $entry)
        {
            $this->assertArrayHasKey($name, $connected, 'Реестр ссылается на неподключённый модуль '.$name);
            $this->assertNotEmpty($entry['checks'] ?? [], 'У модуля '.$name.' нет проверок');
        }
    }

    public function test_generic_checks_cover_manifest_route_and_acl(): void
    {
        $manifest = Manifest::all()['prx413_selfcheck'];
        $checks = Service_Prx413_Probe::generic_checks('prx413_selfcheck', $manifest);

        $keys = array_column($checks, 'key');
        $this->assertContains('manifest', $keys);
        $this->assertContains('route', $keys);
        $this->assertContains('acl', $keys);
    }

    public function test_catalog_marks_defaults_and_lists_only_cards(): void
    {
        $snapshot = Service_Prx413_Catalog::snapshot();
        $this->assertArrayHasKey('modules', $snapshot);

        $by_name = array_column($snapshot['modules'], NULL, 'name');
        $this->assertArrayHasKey('prx413_selfcheck', $by_name);
        $this->assertArrayNotHasKey('llm', $by_name, 'Библиотеки не проверяются как модули');
        $this->assertTrue($by_name['prx413_selfcheck']['enabled']);
    }

    public function test_policy_denies_foreign_run(): void
    {
        $policy = new Policy_Prx413_Run;
        $row = ['id' => 5, 'started_by' => 7];

        $this->assertFalse($policy->view(Prx_Actor::guest(), $row));
        $this->assertFalse($policy->view(new Prx_Actor(8, ['login']), $row));
        $this->assertTrue($policy->view(new Prx_Actor(7, ['admin']), $row));
    }
}
