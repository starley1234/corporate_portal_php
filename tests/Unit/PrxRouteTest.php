<?php
use PHPUnit\Framework\TestCase;

/** Canonical PRX UI URLs, safe legacy aliases, and API/worker boundary guards. */
class PrxRouteTest extends TestCase
{
    public function test_known_legacy_ui_hrefs_normalize_and_keep_query_and_fragment(): void
    {
        $cases = [
            '/services?group=tools#catalog' => '/prx110_catalog?group=tools#catalog',
            '/favorites' => '/prx113_favorites',
            '/portal-plan/approve' => '/prx112_portal_plan/approve',
            '/tasks/job123' => '/prx120_jobs/tasks/job123',
            '/employee/colleague/42' => '/prx300_employee/colleague/42',
            '/inbox/retry/42' => '/prx390_intake/retry/42',
            '/analysis/accept/42' => '/prx392_analysis/accept/42',
            '/sla/route/42' => '/prx393_workflow/route/42',
            '/account/security' => '/prx599_account',
            '/architecture/guide' => '/prx101_architecture/guide',
            '/migrate_pg' => '/prx111_migrations',
            '/dashboard' => '/prx103_platform/dashboard',
            '/prx100/logs' => '/prx103_platform/logs',
            '/prx120/monitor' => '/prx120_jobs/monitor',
            '/prx115' => '/prx115_semantic',
            '/prx560?q=policy' => '/prx560_knowledge?q=policy',
            '/prx595/admin/activity' => '/prx595_useradmin/admin/activity',
            '/prx597/admin?tab=queue' => '/prx597_notifications/admin?tab=queue',
            '/prx218/index/details/110' => '/prx218_module_manager/index/details/110',
            '/prx212_storage/file/42' => '/prx212_file_storage/file/42',
            '/documents/42' => '/prx391_documents/42',
            '/document-extract/42' => '/prx395_document_extract/42',
        ];

        foreach ($cases as $legacy => $canonical)
        {
            $this->assertSame($canonical, Prx_Route::canonical_ui_href($legacy), $legacy);
        }
    }

    public function test_api_worker_and_external_urls_are_not_rewritten(): void
    {
        foreach ([
            '/employee/api/me',
            '/architecture/data.json',
            '/migrate_pg/api/status',
            '/prx115/api/stats',
            '/prx218/api/modules',
            '/prx597/api/unread',
            '/prx597/hook/telegram',
            '/prx597/unsub',
            '/prx120/api/stats',
            'https://example.test/services',
            '//example.test/favorites',
        ] as $url)
        {
            $this->assertSame($url, Prx_Route::canonical_ui_href($url), $url);
        }

        $malformed = "/bad\r\nLocation: evil";
        $this->assertSame($malformed, Prx_Route::canonical_ui_href($malformed));
    }

    public function test_legacy_get_redirects_but_post_keeps_the_original_action(): void
    {
        $route = Route::get('prx110_catalog_page_legacy');
        $get = $route->matches(Request::factory('/services')->method(Request::GET));
        $this->assertSame('Prx_CanonicalRedirect', $get['controller']);
        $this->assertSame('/prx110_catalog', $get['canonical_uri']);

        $post = $route->matches(Request::factory('/services')->method(Request::POST));
        $this->assertSame('Prx110_Catalog', $post['controller']);
        $this->assertSame('index', $post['action']);

        $directory_route = Route::get('prx101_architecture_legacy')
            ->matches(Request::factory('/architecture')->method(Request::GET));
        $this->assertSame('Prx_CanonicalRedirect', $directory_route['controller']);
        $this->assertArrayNotHasKey('directory', $directory_route);

        $api = Route::get('prx110_catalog_api')->matches(Request::factory('/prx110/api/favorites'));
        $this->assertSame('Prx110_Api', $api['controller']);

        $legacy_api = Route::set('prx_route_test_api_exclusion', 'legacy-path(/<action>)')
            ->defaults(['controller' => 'Legacy_Controller', 'action' => 'index'])
            ->filter(Prx_Route::legacy_ui_alias('/legacy-path', '/prx999_example', [
                'except' => ['/legacy-path/api'],
            ]));
        $excluded = $legacy_api->matches(Request::factory('/legacy-path/api')->method(Request::GET));
        $this->assertSame('Legacy_Controller', $excluded['controller']);

        $exact = Route::set('prx_route_test_exact_only', 'legacy-exact(/<action>)')
            ->defaults(['controller' => 'Legacy_Controller', 'action' => 'index'])
            ->filter(Prx_Route::legacy_ui_alias('/legacy-exact', '/prx999_example', ['exact_only' => TRUE]));
        $this->assertSame('Legacy_Controller', $exact->matches(
            Request::factory('/legacy-exact/extra')->method(Request::GET))['controller']);
        $this->assertSame('/prx999_example', $exact->matches(
            Request::factory('/legacy-exact')->method(Request::GET))['canonical_uri']);
    }
}
