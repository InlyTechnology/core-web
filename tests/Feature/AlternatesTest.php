<?php

namespace Inly\CoreWeb\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Inly\CoreWeb\Seo\Seo;
use Inly\CoreWeb\Support\Alternates;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Facades\Cascade;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Structures\Page;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

class AlternatesTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected array $features = ['seo'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['statamic.system.multisite' => true]);

        // Two companies on two hosts, each in Swedish and English.
        Site::setSites([
            'one' => ['name' => 'One', 'url' => 'http://one.test/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'one']],
            'one_en' => ['name' => 'One (EN)', 'url' => 'http://one.test/en/', 'locale' => 'en_GB', 'lang' => 'en', 'attributes' => ['identifier' => 'one']],
            'two' => ['name' => 'Two', 'url' => 'http://two.test/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'two']],
            'two_en' => ['name' => 'Two (EN)', 'url' => 'http://two.test/en/', 'locale' => 'en_GB', 'attributes' => ['identifier' => 'two']],
        ]);
        Site::setCurrent('one');

        Collection::make('pages')->sites(['one', 'one_en', 'two', 'two_en'])->routes('/{slug}')->save();

        $about = Entry::make()->id('about')->collection('pages')->locale('one')->slug('om-oss')->data(['title' => 'Om oss']);
        $about->save();
        $about->makeLocalization('one_en')->id('about-en')->slug('about-us')->data(['title' => 'About us'])->save();
        $about->makeLocalization('two')->id('about-two')->slug('om-oss')->save();

        $contact = Entry::make()->id('contact')->collection('pages')->locale('one')->slug('kontakt')->data(['title' => 'Kontakt']);
        $contact->save();
        $contact->makeLocalization('one_en')->id('contact-en')->slug('contact')->published(false)->save();
    }

    public function test_a_switcher_lists_the_sites_of_the_current_group_with_the_page_in_each(): void
    {
        $this->assertSame([
            ['handle' => 'one', 'name' => 'One', 'lang' => 'sv', 'locale' => 'sv_SE', 'url' => 'http://one.test/om-oss', 'localized' => true, 'current' => true],
            ['handle' => 'one_en', 'name' => 'One (EN)', 'lang' => 'en', 'locale' => 'en_GB', 'url' => 'http://one.test/en/about-us', 'localized' => true, 'current' => false],
        ], Alternates::for(Entry::find('about')));
    }

    public function test_a_site_without_a_published_localization_links_its_home(): void
    {
        $targets = Alternates::for(Entry::find('contact'));

        $this->assertSame(['http://one.test/kontakt', 'http://one.test/en'], array_column($targets, 'url'));
        $this->assertSame([true, false], array_column($targets, 'localized'));
    }

    public function test_without_an_entry_every_site_links_its_home(): void
    {
        $this->assertSame(['http://one.test', 'http://one.test/en'], array_column(Alternates::for(), 'url'));
        $this->assertSame(['http://one.test', 'http://one.test/en'], array_column(Alternates::for('not a page'), 'url'));
    }

    public function test_the_cascade_s_page_and_a_structure_page_are_read_as_their_entry(): void
    {
        Cascade::set('page', Entry::find('about'));
        $this->assertSame('http://one.test/en/about-us', Alternates::for()[1]['url']);

        $page = (new Page)->setEntry(Entry::find('about'));
        $this->assertSame('http://one.test/en/about-us', Alternates::for($page)[1]['url']);
    }

    public function test_the_group_is_the_current_site_s(): void
    {
        Site::setCurrent('two_en');

        $targets = Alternates::for(Entry::find('about-two'));

        $this->assertSame(['two', 'two_en'], array_column($targets, 'handle'));
        $this->assertSame(['http://two.test/om-oss', 'http://two.test/en'], array_column($targets, 'url'));
        $this->assertSame([false, true], array_column($targets, 'current'));
    }

    public function test_sites_without_an_identifier_are_one_group_and_a_single_site_is_its_own(): void
    {
        Site::setSites([
            'sv' => ['name' => 'Svenska', 'url' => 'http://default.test/', 'locale' => 'sv_SE'],
            'en' => ['name' => 'English', 'url' => 'http://default.test/en/', 'locale' => 'en_GB'],
            'other' => ['name' => 'Other', 'url' => 'http://other.test/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'other']],
        ]);
        Site::setCurrent('en');

        $this->assertSame(['sv', 'en'], Alternates::sites()->map->handle()->all());

        Site::setSites(['default' => ['name' => 'Default', 'url' => 'http://default.test/', 'locale' => 'sv_SE']]);

        $this->assertSame(['default'], array_column(Alternates::for(), 'handle'));
    }

    public function test_hreflang_lists_the_same_localizations_without_homes_or_noindexed_ones(): void
    {
        $this->assertSame([
            ['hreflang' => 'sv-SE', 'href' => 'http://one.test/om-oss'],
            ['hreflang' => 'en-GB', 'href' => 'http://one.test/en/about-us'],
        ], Seo::hreflang(Entry::find('about')));

        // The switcher links the English home; hreflang leaves the unpublished translation out.
        $this->assertSame([['hreflang' => 'sv-SE', 'href' => 'http://one.test/kontakt']], Seo::hreflang(Entry::find('contact')));

        Entry::find('about-en')->set('seo_noindex', 'noindex')->save();

        $this->assertSame([['hreflang' => 'sv-SE', 'href' => 'http://one.test/om-oss']], Seo::hreflang(Entry::find('about')));
        $this->assertTrue(Alternates::for(Entry::find('about'))[1]['localized']);
    }

    public function test_a_translation_its_dates_keep_private_is_not_a_version(): void
    {
        Collection::make('news')->sites(['one', 'one_en'])->routes('/news/{slug}')->dated(true)->futureDateBehavior('private')->save();
        $news = Entry::make()->id('news')->collection('news')->locale('one')->slug('nyhet')->date('2026-01-01');
        $news->save();
        $news->makeLocalization('one_en')->id('news-en')->slug('news')->date(now()->addWeek()->format('Y-m-d'))->save();

        $this->assertSame([true, false], array_column(Alternates::for(Entry::find('news')), 'localized'));
        $this->assertSame(['http://one.test/news/nyhet'], array_column(Seo::hreflang(Entry::find('news')), 'href'));
    }

    public function test_the_head_links_hreflang_only_at_the_entry_s_own_url(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $set = GlobalSet::make('seo')->title('SEO')->sites(['one' => null, 'one_en' => null, 'two' => null, 'two_en' => null]);
        $set->save();
        $set->in('one')->data(['hreflang_auto' => true])->save();
        $head = fn () => Blade::render('<x-core-web::seo.head :page="$page" />', ['page' => Entry::find('about')]);

        $this->app['url']->setRequest(Request::create('http://one.test/om-oss'));
        $html = $head();

        $this->assertStringContainsString('<link rel="alternate" hreflang="sv-SE" href="http://one.test/om-oss">', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="en-GB" href="http://one.test/en/about-us">', $html);

        $this->app['url']->setRequest(Request::create('http://one.test/om-oss?page=2'));
        $this->assertStringContainsString('hreflang="en-GB"', $head());

        $this->app['url']->setRequest(Request::create('http://one.test/somewhere-else'));
        $this->assertStringNotContainsString('hreflang', $head());
    }

    public function test_the_sitemap_lists_the_alternates_of_the_entry_s_group(): void
    {
        $set = GlobalSet::make('seo')->title('SEO')->sites(['one' => null, 'one_en' => null, 'two' => null, 'two_en' => null]);
        $set->save();
        $set->in('one')->data(['sitemap_collections' => ['pages']])->save();

        $xml = $this->get('http://one.test/sitemap.xml')->assertOk()->getContent();

        $this->assertStringContainsString('<xhtml:link rel="alternate" hreflang="en-GB" href="http://one.test/en/about-us"/>', $xml);
        $this->assertStringNotContainsString('two.test', $xml);
    }
}
