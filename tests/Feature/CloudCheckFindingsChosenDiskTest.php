<?php

namespace Inly\CoreWeb\Tests\Feature;

use Inly\CoreWeb\Tests\TestCase;

class CloudCheckFindingsChosenDiskTest extends TestCase
{
    protected array $features = ['cloud', 'checks'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('core-web.cloud.detected', true);
        $app['config']->set('filesystems.disks.private', ['driver' => 's3', 'bucket' => 'fls-private']);
        $app['config']->set('filesystems.disks.reports', ['driver' => 's3', 'bucket' => 'reports']);
        $app['config']->set('core-web.checks', ['disk' => 'reports']);
    }

    public function test_a_disk_the_site_chose_is_kept(): void
    {
        $this->assertSame('reports', config('core-web.checks.disk'));
    }
}
