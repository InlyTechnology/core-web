<?php

namespace Inly\CoreWeb\Tests\Feature;

use Inly\CoreWeb\Tests\TestCase;

class CloudCheckFindingsDiskTest extends TestCase
{
    protected array $features = ['cloud', 'checks'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('core-web.cloud.detected', true);
        $app['config']->set('filesystems.disks.private', ['driver' => 's3', 'bucket' => 'fls-private']);
        // As a site's published config sets it: Laravel replaces the package's whole `checks` key with this.
        $app['config']->set('core-web.checks', ['schedule' => '0 4 * * *']);
    }

    public function test_a_cloud_site_keeps_its_check_findings_in_the_private_bucket(): void
    {
        $this->assertSame('private', config('core-web.checks.disk'));
    }

    public function test_a_checks_block_naming_one_key_keeps_the_package_defaults(): void
    {
        $this->assertSame('0 4 * * *', config('core-web.checks.schedule'));
        $this->assertCount(4, config('core-web.checks.checks'));
        $this->assertSame('seo_title', config('core-web.checks.seo.title'));
        $this->assertSame('core-web/checks', config('core-web.checks.path'));
    }
}
