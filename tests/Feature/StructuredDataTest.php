<?php

namespace Inly\CoreWeb\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Inly\CoreWeb\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Cascade;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Facades\User;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

class StructuredDataTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected array $features = ['seo'];

    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scratch = sys_get_temp_dir().'/core-web-structured-data-'.uniqid();
        config(['statamic.system.multisite' => true]);
        Site::setSites([
            'acme' => ['name' => 'Acme', 'url' => 'http://acme.test/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'acme']],
            'acme_en' => ['name' => 'Acme (EN)', 'url' => 'http://acme.test/en/', 'locale' => 'en_GB', 'attributes' => ['identifier' => 'acme']],
            'steel' => ['name' => 'Steel', 'url' => 'http://steel.test/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'steel']],
            'steel_en' => ['name' => 'Steel (EN)', 'url' => 'http://steel.test/en/', 'locale' => 'en_GB', 'attributes' => ['identifier' => 'steel']],
        ]);
        Site::setCurrent('acme');

        Collection::make('pages')->routes('{parent_uri}/{slug}')->sites(['acme', 'acme_en', 'steel', 'steel_en'])->structureContents(['root' => true])->save();
        Collection::make('articles')->routes('/news/{slug}')->sites(['acme', 'acme_en'])->dated(true)->save();
        config(['core-web.seo.social.collections' => ['articles' => ['image' => 'image', 'type' => 'article']]]);

        $this->values('seo', ['acme' => ['site_name' => 'Acme', 'breadcrumbs' => true], 'acme_en' => ['site_name' => 'Acme', 'breadcrumbs' => true], 'steel' => ['site_name' => 'Steel'], 'steel_en' => ['site_name' => 'Steel']]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);

        parent::tearDown();
    }

    /** @param  array<string, array<string, mixed>>  $values  by site */
    private function values(string $handle, array $values): void
    {
        $set = GlobalSet::make($handle)->title($handle)->sites(array_fill_keys(array_keys($values), null));
        $set->save();

        foreach ($values as $site => $data) {
            $set->in($site)->data($data)->save();
        }
    }

    /** @param  array<string, mixed>  $config */
    private function enable(array $config = []): void
    {
        foreach (['enabled' => true, ...$config] as $key => $value) {
            config(["core-web.seo.structured_data.{$key}" => $value]);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function entry(string $collection, string $site, string $slug, array $data = [], ?string $date = null): EntryContract
    {
        $entry = Entry::make()->collection($collection)->locale($site)->slug($slug)->data(['title' => ucfirst($slug), ...$data]);

        if ($date !== null) {
            $entry->date($date);
        }

        $entry->save();

        return $entry;
    }

    /** @return array<string, array<string, mixed>> the graph's nodes by type */
    private function nodes(?EntryContract $page = null, string $attributes = ''): array
    {
        $html = Blade::render('<x-core-web::seo.head :page="$page" '.$attributes.' />', ['page' => $page]);
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $scripts);
        $graphs = collect($scripts[1])->map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR))->whereNotNull('@graph');

        return collect($graphs->first()['@graph'] ?? [])->keyBy('@type')->all();
    }

    public function test_nothing_is_added_until_a_site_switches_it_on(): void
    {
        $html = Blade::render('<x-core-web::seo.head :page="$page" />', ['page' => $this->entry('articles', 'acme', 'first', date: '2026-02-03')]);

        $this->assertStringNotContainsString('ld+json', $html);
    }

    public function test_the_company_is_described_from_the_named_fields(): void
    {
        $this->values('configuration', ['acme' => ['company_name' => 'Acme AB', 'phone' => '0580-888 80', 'address' => "Box 118\n714 22 Kopparberg", 'vat' => '']]);
        $this->values('social_media', ['acme' => ['social_media' => [
            ['type' => 'facebook', 'prefix' => 'https://www.facebook.com/', 'handle' => 'acme', 'enabled' => true],
            ['type' => 'instagram', 'prefix' => 'https://www.instagram.com/', 'handle' => 'acme', 'enabled' => false],
            ['type' => 'linkedin', 'prefix' => 'https://www.linkedin.com/', 'handle' => ''],
            ['type' => 'email', 'prefix' => 'mailto:', 'handle' => 'hi@acme.test'],
            ['type' => 'custom', 'url' => 'https://example.com/acme'],
        ]]]);
        $this->enable([
            'type' => 'LocalBusiness',
            'properties' => ['name' => 'configuration.phone', 'legalName' => 'configuration.company_name', 'telephone' => 'configuration.phone', 'vatID' => 'configuration.vat', 'email' => 'nowhere.email'],
            'address' => 'configuration.address',
            'country' => 'SE',
            'same_as' => 'social_media.social_media',
        ]);

        $this->assertSame([
            '@type' => 'LocalBusiness',
            '@id' => 'http://acme.test/#organization',
            'name' => 'Acme',
            'url' => 'http://acme.test/',
            'legalName' => 'Acme AB',
            'telephone' => '0580-888 80',
            'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'Box 118', 'postalCode' => '714 22', 'addressLocality' => 'Kopparberg', 'addressCountry' => 'SE'],
            'sameAs' => ['https://www.facebook.com/acme', 'https://example.com/acme'],
        ], $this->nodes()['LocalBusiness']);
    }

    /** @return array<string, array{string, array<string, string>|string|null}> */
    public static function addresses(): array
    {
        $postal = fn (string $street, string $code, string $city) => ['@type' => 'PostalAddress', 'streetAddress' => $street, 'postalCode' => $code, 'addressLocality' => $city];

        return [
            'one line' => ['Storgatan 1, vån 3, 111 22 Stockholm', $postal('Storgatan 1, vån 3', '111 22', 'Stockholm')],
            'break tags' => ['Box 118<br />714 22 Kopparberg', $postal('Box 118', '714 22', 'Kopparberg')],
            'paragraphs' => ['<p>Box 118</p><p>714 22 Kopparberg</p>', $postal('Box 118', '714 22', 'Kopparberg')],
            'country prefix' => ["Box 118\r\nSE-714 22 Kopparberg", $postal('Box 118', 'SE-714 22', 'Kopparberg')],
            'a house number, not a postal code' => ["Suite 5\n1200 Main Street", 'Suite 5, 1200 Main Street'],
            'two addresses' => ["Box 118\n714 22 Kopparberg\nStorgatan 1\n111 22 Stockholm", 'Box 118, 714 22 Kopparberg, Storgatan 1, 111 22 Stockholm'],
            'no postal code' => ["Hamnen\nMarstrand", 'Hamnen, Marstrand'],
            'a city line alone' => ['714 22 Kopparberg', '714 22 Kopparberg'],
            'empty' => ["  \n ", null],
        ];
    }

    #[DataProvider('addresses')]
    public function test_an_address_kept_as_lines_is_split_where_it_can_be(string $stored, array|string|null $expected): void
    {
        $this->values('configuration', ['acme' => ['address' => $stored]]);
        $this->enable(['address' => 'configuration.address']);

        $this->assertSame($expected, $this->nodes()['Organization']['address'] ?? null);
    }

    public function test_an_address_can_have_a_field_per_part(): void
    {
        $this->values('configuration', ['acme' => ['street' => 'Storgatan 1', 'city' => 'Stockholm']]);
        $this->enable(['address' => ['streetAddress' => 'configuration.street', 'postalCode' => 'configuration.code', 'addressLocality' => 'configuration.city'], 'country' => 'SE']);

        $this->assertSame(['@type' => 'PostalAddress', 'streetAddress' => 'Storgatan 1', 'addressLocality' => 'Stockholm', 'addressCountry' => 'SE'], $this->nodes()['Organization']['address']);

        $this->enable(['address' => ['streetAddress' => 'configuration.nothing']]);

        $this->assertArrayNotHasKey('address', $this->nodes()['Organization']);
    }

    public function test_the_logo_is_the_favicon_while_that_feature_is_on(): void
    {
        File::ensureDirectoryExists($this->scratch.'/files');
        File::copy(__DIR__.'/../fixtures/pixel.png', $this->scratch.'/files/icon.png');
        config(['filesystems.disks.favicons' => ['driver' => 'local', 'root' => $this->scratch.'/files', 'url' => 'https://cdn.inlycore.com/client/site/favicons']]);
        AssetContainer::make('favicons')->disk('favicons')->save();
        Blueprint::setDirectory($this->scratch.'/blueprints');
        Blueprint::make('favicons')->setNamespace('globals')->setContents(['fields' => [['handle' => 'favicon', 'field' => ['type' => 'assets', 'container' => 'favicons', 'max_files' => 1]]]])->save();
        $this->values('favicons', ['acme' => ['favicon' => 'icon.png']]);
        $this->enable();

        $this->assertArrayNotHasKey('logo', $this->nodes()['Organization']);

        config(['core-web.features.favicons' => true]);

        $this->assertStringContainsString('icon.png', $this->nodes()['Organization']['logo']);
    }

    public function test_both_languages_are_one_company_and_only_the_domain_s_home_page_names_the_website(): void
    {
        $this->enable();
        $home = $this->entry('pages', 'acme', 'home');
        $about = $this->entry('pages', 'acme', 'about');
        $english = $this->entry('pages', 'acme_en', 'start');
        Collection::find('pages')->structure()->in('acme')->tree([['entry' => $home->id()], ['entry' => $about->id()]])->save();
        Collection::find('pages')->structure()->in('acme_en')->tree([['entry' => $english->id()]])->save();

        $this->assertSame(['@type' => 'WebSite', '@id' => 'http://acme.test/#website', 'name' => 'Acme', 'url' => 'http://acme.test/', 'publisher' => ['@id' => 'http://acme.test/#organization']], $this->nodes($home)['WebSite']);
        $this->assertArrayNotHasKey('WebSite', $this->nodes($about));

        Site::setCurrent('acme_en');
        $nodes = $this->nodes($english);

        $this->assertStringStartsWith('http://acme.test/en', $english->absoluteUrl());
        $this->assertArrayNotHasKey('WebSite', $nodes);
        $this->assertSame('http://acme.test/#organization', $nodes['Organization']['@id']);
    }

    public function test_a_home_page_outside_the_cascade_names_the_website(): void
    {
        $this->enable();

        $this->assertArrayHasKey('WebSite', $this->nodes(attributes: 'title="Home" url="http://acme.test/"'));
        $this->assertArrayNotHasKey('WebSite', $this->nodes(attributes: 'title="A vehicle" url="http://acme.test/vehicles/1"'));
    }

    public function test_the_companies_of_one_install_name_their_parent_and_the_parent_names_them(): void
    {
        $this->enable(['parent' => 'acme']);

        $acme = $this->nodes()['Organization'];
        $this->assertSame([['@type' => 'Organization', '@id' => 'http://steel.test/#organization', 'name' => 'Steel', 'url' => 'http://steel.test/']], $acme['subOrganization']);
        $this->assertArrayNotHasKey('parentOrganization', $acme);

        foreach (['steel', 'steel_en'] as $site) {
            Site::setCurrent($site);
            $steel = $this->nodes()['Organization'];

            $this->assertSame('http://acme.test/#organization', $steel['parentOrganization']['@id']);
            $this->assertArrayNotHasKey('subOrganization', $steel);
        }
    }

    public function test_a_parent_elsewhere_is_named_by_name_and_address(): void
    {
        $this->enable(['parent' => ['name' => 'Group', 'url' => 'https://group.example/']]);
        $this->assertSame(['@type' => 'Organization', 'name' => 'Group', 'url' => 'https://group.example/'], $this->nodes()['Organization']['parentOrganization']);

        $this->enable(['parent' => 'nobody']);
        $this->assertArrayNotHasKey('parentOrganization', $this->nodes()['Organization']);
    }

    public function test_an_article_is_dated_illustrated_and_published_by_the_company(): void
    {
        $this->enable();
        $entry = $this->entry('articles', 'acme', 'first', ['title' => 'First & <em>best</em>', 'image' => 'https://images.example.com/first.jpg', 'og_image' => 'https://images.example.com/card.jpg'], '2026-02-03');

        $article = $this->nodes($entry)['Article'];

        $this->assertSame('First & best', $article['headline']);
        $this->assertSame('https://images.example.com/first.jpg', $article['image']);
        $this->assertSame('2026-02-03', $article['datePublished']);
        $this->assertSame('sv-SE', $article['inLanguage']);
        $this->assertSame('http://acme.test/news/first', $article['mainEntityOfPage']);
        $this->assertSame(['@type' => 'Organization', '@id' => 'http://acme.test/#organization', 'name' => 'Acme', 'url' => 'http://acme.test/'], $article['publisher']);
        $this->assertSame($article['publisher'], $article['author']);
    }

    public function test_an_article_without_a_date_of_its_own_claims_none(): void
    {
        $this->enable();

        $this->assertArrayNotHasKey('datePublished', $this->nodes($this->entry('articles', 'acme', 'undated'))['Article']);
    }

    public function test_an_article_s_byline_names_its_authors(): void
    {
        $this->enable();
        Blueprint::setDirectory($this->scratch.'/blueprints');
        Blueprint::make('article')->setNamespace('collections.articles')->setContents(['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text']],
            ['handle' => 'byline', 'field' => ['type' => 'text']],
            ['handle' => 'writers', 'field' => ['type' => 'entries']],
            ['handle' => 'names', 'field' => ['type' => 'terms', 'taxonomies' => ['names']]],
            ['handle' => 'staff', 'field' => ['type' => 'users']],
        ]])->save();
        Taxonomy::make('names')->sites(['acme'])->save();
        Term::make()->taxonomy('names')->slug('cia')->dataForLocale('acme', ['title' => 'Cia'])->save();
        $user = User::make()->id('dan')->email('dan@acme.test')->set('name', 'Dan');
        $user->save();
        $signed = $this->entry('articles', 'acme', 'signed', ['byline' => 'Ann Berg', 'names' => ['cia'], 'staff' => ['dan'], 'writers' => [$this->entry('pages', 'acme', 'ann')->id(), $this->entry('pages', 'acme', 'bo')->id()]]);

        config(['core-web.seo.social.collections.articles.author' => 'byline']);
        $this->assertSame(['@type' => 'Person', 'name' => 'Ann Berg'], $this->nodes($signed)['Article']['author']);
        $this->assertSame('Organization', $this->nodes($this->entry('articles', 'acme', 'unsigned'))['Article']['author']['@type']);

        foreach (['names' => 'Cia', 'staff' => 'Dan'] as $field => $name) {
            config(['core-web.seo.social.collections.articles.author' => $field]);
            $this->assertSame(['@type' => 'Person', 'name' => $name], $this->nodes($signed)['Article']['author']);
        }

        config(['core-web.seo.social.collections.articles.author' => 'writers']);
        $article = $this->nodes($signed)['Article'];

        $this->assertSame([['@type' => 'Person', 'name' => 'Ann'], ['@type' => 'Person', 'name' => 'Bo']], $article['author']);
        $this->assertSame('Organization', $article['publisher']['@type']);
    }

    public function test_a_company_can_have_several_types(): void
    {
        $this->enable(['type' => ['Organization', 'LocalBusiness']]);

        $this->assertStringContainsString('"@type":["Organization","LocalBusiness"],"@id"', Blade::render('<x-core-web::seo.head title="Home" />'));
    }

    public function test_sites_on_one_domain_are_one_company(): void
    {
        Site::setSites([
            'acme' => ['name' => 'Acme', 'url' => 'http://acme.test/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'acme']],
            'steel' => ['name' => 'Steel', 'url' => 'http://acme.test/steel/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'steel']],
        ]);
        $this->enable(['parent' => 'acme']);

        foreach (['acme', 'steel'] as $site) {
            Site::setCurrent($site);
            $this->assertSame([], array_intersect(['parentOrganization', 'subOrganization'], array_keys($this->nodes()['Organization'])));
        }

        Site::setSites([
            'acme' => ['name' => 'Acme', 'url' => 'http://acme.test/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'acme']],
            'steel' => ['name' => 'Steel', 'url' => 'http://steel.test/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'steel']],
            'pipes' => ['name' => 'Pipes', 'url' => 'http://steel.test/pipes/', 'locale' => 'sv_SE', 'attributes' => ['identifier' => 'pipes']],
        ]);
        Site::setCurrent('acme');
        $this->assertSame(['http://steel.test/#organization'], array_column($this->nodes()['Organization']['subOrganization'], '@id'));
    }

    public function test_only_collections_typed_as_articles_have_one(): void
    {
        $this->enable();
        $this->assertArrayNotHasKey('Article', $this->nodes($this->entry('pages', 'acme', 'about')));

        config(['core-web.seo.social.collections' => ['articles' => ['image' => 'image']]]);
        $this->assertArrayNotHasKey('Article', $this->nodes($this->entry('articles', 'acme', 'first', date: '2026-02-03')));
    }

    public function test_an_error_page_has_no_graph(): void
    {
        $this->enable();
        Cascade::instance()->set('response_code', 404);

        $this->assertSame([], $this->nodes($this->entry('pages', 'acme', 'lost')));
    }

    public function test_a_value_cannot_close_the_script(): void
    {
        $this->values('configuration', ['acme' => ['company_name' => 'A < B </ScRiPt ><!-- å']]);
        $this->enable(['properties' => ['legalName' => 'configuration.company_name']]);
        $entry = $this->entry('articles', 'acme', 'first', ['title' => '1 < 2 & 3 > 2']);

        $html = Blade::render('<x-core-web::seo.head :page="$page" />', ['page' => $entry]);
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $script);

        $this->assertStringNotContainsString('<', $script[1]);
        $this->assertSame('1 < 2 & 3 > 2', $this->nodes($entry)['Article']['headline']);
    }

    public function test_a_breadcrumb_needs_two_steps(): void
    {
        $home = $this->entry('pages', 'acme_en', 'start');
        $about = $this->entry('pages', 'acme_en', 'about');
        Collection::find('pages')->structure()->in('acme_en')->tree([['entry' => $home->id()], ['entry' => $about->id()]])->save();

        File::ensureDirectoryExists($this->scratch.'/views');
        File::put($this->scratch.'/views/default.blade.php', '<x-core-web::seo.head :page="$page" />');
        View::addLocation($this->scratch.'/views');
        Site::setCurrent('acme_en');

        $this->assertStringNotContainsString('BreadcrumbList', $this->get('http://acme.test/en')->assertOk()->getContent());

        $html = $this->get('http://acme.test/en/about')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~"position":1,"name":"Start","item":"http://acme.test/en/?"~', $html);
        $this->assertStringContainsString('"position":2,"name":"About","item":"http://acme.test/en/about"', $html);
    }

    /** As a site's published config sets it, before the package merges its defaults. */
    protected function nameOneKey($app): void
    {
        $app['config']->set('core-web.seo', ['structured_data' => ['enabled' => true]]);
    }

    #[DefineEnvironment('nameOneKey')]
    public function test_a_site_naming_some_keys_keeps_the_others(): void
    {
        $this->assertSame('Organization', config('core-web.seo.structured_data.type'));
        $this->assertTrue(config('core-web.seo.structured_data.enabled'));
    }
}
