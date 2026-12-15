<?php

namespace Inly\CoreWeb\Tests\Feature;

use Inly\CoreWeb\Tests\TestCase;
use Statamic\Facades\Site;

class RedirectHostVariantsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // A site's config that names only the switch and where it runs.
        $app['config']->set('core-web.hosts', ['redirect_variants' => true, 'environments' => ['testing']]);
    }

    protected function defineRoutes($router): void
    {
        $router->any('{any?}', fn () => 'served')->where('any', '.*');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Site::setSites([
            'shop' => ['name' => 'Shop', 'url' => 'https://shop.test/', 'locale' => 'sv_SE'],
            'shop_en' => ['name' => 'Shop (EN)', 'url' => 'https://shop.test/en/', 'locale' => 'en_GB'],
            'brand' => ['name' => 'Brand', 'url' => 'https://www.brand.test/', 'locale' => 'sv_SE'],
        ]);
    }

    public function test_the_www_variant_of_a_site_s_host_goes_to_it_with_its_path_and_query(): void
    {
        $this->get('http://www.shop.test/en/about?x=1&y=2')
            ->assertStatus(301)
            ->assertRedirect('https://shop.test/en/about?x=1&y=2');
    }

    public function test_the_bare_variant_goes_to_a_www_host(): void
    {
        $this->get('http://brand.test/news')->assertStatus(301)->assertRedirect('https://www.brand.test/news');
        $this->call('HEAD', 'http://brand.test/')->assertStatus(301)->assertRedirect('https://www.brand.test/');
    }

    public function test_a_site_s_own_host_and_a_host_no_site_has_are_served(): void
    {
        $this->get('https://shop.test/en/about')->assertOk()->assertSee('served');
        $this->get('https://www.brand.test/')->assertOk();
        $this->get('http://elsewhere.test/')->assertOk();
    }

    public function test_a_host_whose_variant_is_also_a_site_s_is_served(): void
    {
        Site::setSites([
            'bare' => ['name' => 'Bare', 'url' => 'https://brand.test/', 'locale' => 'sv_SE'],
            'www' => ['name' => 'Www', 'url' => 'https://www.brand.test/', 'locale' => 'sv_SE'],
        ]);

        $this->get('https://brand.test/')->assertOk();
        $this->get('https://www.brand.test/')->assertOk();
    }

    public function test_only_get_and_head_are_redirected(): void
    {
        $this->post('http://www.shop.test/form')->assertOk();
    }

    public function test_the_control_panel_action_routes_and_api_are_left_alone(): void
    {
        $this->get('http://www.shop.test/'.config('statamic.cp.route'))->assertOk();
        $this->get('http://www.shop.test/'.config('statamic.cp.route').'/collections')->assertOk();
        $this->get('http://www.shop.test/!/core-web/live/quote')->assertOk();
        $this->get('http://www.shop.test/api/core/objects')->assertOk();
        $this->get('http://www.shop.test/apiary')->assertStatus(301);
    }

    public function test_it_runs_only_in_the_environments_listed(): void
    {
        config(['core-web.hosts.environments' => ['production']]);
        $this->get('http://www.shop.test/')->assertOk();

        // Unlisted, it runs everywhere but local and testing.
        config(['core-web.hosts.environments' => null]);
        $this->get('http://www.shop.test/')->assertOk();

        $this->app->detectEnvironment(fn () => 'production');
        $this->get('http://www.shop.test/')->assertStatus(301);
    }

    public function test_the_site_keeps_the_default_paths_it_does_not_name(): void
    {
        $this->assertSame(['api/*'], config('core-web.hosts.except'));
    }
}
