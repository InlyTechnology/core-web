<?php

namespace Inly\CoreWeb\Tests\Unit;

use Inly\CoreWeb\Cloud\CoreDomains;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Without a Laravel application, as a site's config file is read by config:cache. */
class CoreDomainsTest extends TestCase
{
    private const KEYS = ['SHOP_URL', 'CORE_DOMAIN_SHOP'];

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }

        parent::tearDown();
    }

    public function test_the_site_s_own_url_comes_first(): void
    {
        putenv('SHOP_URL=http://shop.test/');
        putenv('CORE_DOMAIN_SHOP=shop.example');

        $this->assertSame('http://shop.test', CoreDomains::url('shop', 'https://app.example'));
    }

    public function test_core_cloud_s_domain_for_the_surface_is_served_over_https(): void
    {
        putenv('CORE_DOMAIN_SHOP=www.shop.example');

        $this->assertSame('https://www.shop.example', CoreDomains::url('shop', 'https://app.example'));
    }

    public function test_the_fallback_is_last_and_nothing_is_null(): void
    {
        putenv('SHOP_URL=');

        $this->assertSame('http://shop.test', CoreDomains::url('shop', 'http://shop.test/'));
        $this->assertNull(CoreDomains::url('shop'));
        $this->assertNull(CoreDomains::url('shop', ''));
    }

    public function test_a_surface_core_cloud_could_not_name_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CoreDomains::url('my-shop');
    }
}
