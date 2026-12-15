<?php

namespace Inly\CoreWeb\Tests\Unit;

use Inly\CoreWeb\Cloud\CoreDomains;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Without a Laravel application, as a site's config file is read by config:cache. */
class CoreDomainsTest extends TestCase
{
    private const KEYS = ['SITE_URL_SHOP', 'CORE_DOMAIN_SHOP'];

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
        putenv('SITE_URL_SHOP=http://shop.test/');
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
        putenv('SITE_URL_SHOP=');

        $this->assertSame('http://shop.test', CoreDomains::url('shop', 'http://shop.test/'));
        $this->assertNull(CoreDomains::url('shop'));
        $this->assertNull(CoreDomains::url('shop', ''));
    }

    public function test_another_app_s_url_variable_is_not_read(): void
    {
        putenv('CORE_DOMAIN_SHOP');
        putenv('SHOP_URL=http://elsewhere.test');

        try {
            $this->assertSame('http://shop.test', CoreDomains::url('shop', 'http://shop.test'));
        } finally {
            putenv('SHOP_URL');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function surfacesCoreCloudCouldNotName(): iterable
    {
        yield 'a hyphen' => ['my-shop'];
        yield 'upper case' => ['Shop'];
        yield 'a leading digit' => ['1shop'];
        yield 'over 32 characters' => [str_repeat('s', 33)];
        yield 'a trailing newline' => ["shop\n"];
    }

    #[DataProvider('surfacesCoreCloudCouldNotName')]
    public function test_a_surface_core_cloud_could_not_name_is_refused(string $surface): void
    {
        $this->expectException(InvalidArgumentException::class);

        CoreDomains::url($surface);
    }

    public function test_a_surface_of_32_characters_is_read(): void
    {
        $this->assertSame('http://shop.test', CoreDomains::url(str_repeat('s', 32), 'http://shop.test'));
    }
}
