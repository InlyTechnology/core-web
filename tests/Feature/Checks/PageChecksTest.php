<?php

namespace Inly\CoreWeb\Tests\Feature\Checks;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Inly\CoreWeb\Checks\ContentChecks;
use Inly\CoreWeb\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

class PageChecksTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected array $features = ['checks'];

    private const HERO = ['type' => 'hero', 'heading' => 'Integritetspolicy', 'image' => 'hero.jpg', 'layout' => 'left'];

    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->scratch = sys_get_temp_dir().'/core-web-page-checks-'.uniqid();
        Blueprint::setDirectory($this->scratch.'/blueprints');
        config(['statamic.system.multisite' => true]);

        $field = fn (string $handle, string $type, array $config = []) => ['handle' => $handle, 'field' => ['type' => $type, ...$config]];
        $lead = ['lead' => ['fields' => [$field('text', 'textarea')]]];
        $button = [$field('label', 'text'), $field('entry', 'entries'), $field('query_string', 'text')];
        $sets = [
            'hero' => ['fields' => [$field('heading', 'text'), $field('subtitle', 'bard'), $field('image', 'assets'), $field('layout', 'select'), $field('facts', 'grid', ['fields' => [$field('label', 'text')]]), $field('buttons', 'grid', ['fields' => $button]), $field('cta', 'group', ['fields' => $button]), $field('parts', 'replicator', ['sets' => ['main' => ['sets' => [
                'search' => ['fields' => []],
                'form' => ['fields' => [$field('intro', 'textarea')]],
                'button' => ['fields' => $button],
            ]]]])]],
            'columns' => ['fields' => [$field('heading', 'text'), $field('items', 'replicator', ['sets' => ['main' => ['sets' => ['item' => ['fields' => [$field('title', 'text'), $field('body', 'textarea')]]]]]])]],
            'text' => ['fields' => [$field('heading', 'text'), $field('text', 'bard', ['sets' => $lead]), $field('align', 'button_group')]],
            'gallery' => ['fields' => [$field('images', 'assets')]],
            'numbers' => ['fields' => [$field('items', 'grid', ['fields' => [$field('label', 'text'), $field('note', 'textarea')]])]],
            'news' => ['fields' => [$field('heading', 'text'), $field('limit', 'integer')]],
            'form' => ['fields' => [$field('intro', 'textarea')]],
        ];

        Blueprint::make('page')->setNamespace('collections.pages')->setContents(['fields' => [
            $field('title', 'text'),
            $field('author', 'entries'),
            $field('phone', 'text'),
            $field('page_builder', 'replicator', ['sets' => ['main' => ['sets' => $sets]]]),
            $field('content', 'markdown'),
            $field('seo_description', 'textarea'),
            $field('og_image', 'assets'),
        ]])->save();
        Collection::make('pages')->sites(['default', 'other'])->routes('/{slug}')->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);

        parent::tearDown();
    }

    /** @param  array<string, mixed>  $data */
    private function page(string $slug, array $data, string $site = 'default'): EntryContract
    {
        $entry = Entry::make()->id($slug)->collection('pages')->locale($site)->slug($slug)->data(['title' => ucfirst($slug), ...$data]);
        $entry->save();

        return $entry;
    }

    /** @return list<string> the ids of the pages a check names */
    private function found(string $check): array
    {
        $result = app(ContentChecks::class)->run(app(ContentChecks::class)->get($check));
        $this->assertArrayNotHasKey('error', $result);

        return collect($result['findings'])->map(fn (array $finding) => substr($finding['subject'], 6))->sort()->values()->all();
    }

    private static function paragraph(string $text): array
    {
        return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    private static function heading(int $level, string $text = 'Rubrik'): array
    {
        return ['type' => 'heading', 'attrs' => ['level' => $level], 'content' => [['type' => 'text', 'text' => $text]]];
    }

    public function test_pages_with_one_and_the_same_description_are_named(): void
    {
        $this->page('one', ['seo_description' => 'We sell carts.']);
        $this->page('two', ['seo_description' => " we sell\ncarts. "]);
        $this->page('three', ['seo_description' => 'We sell steel.']);
        $this->page('thanks', ['seo_description' => 'We sell carts.', 'seo_noindex' => 'noindex']);
        $this->page('none', []);
        $this->page('none-either', []);

        $this->assertSame(['one', 'two'], $this->found('shared-descriptions'));

        $finding = app(ContentChecks::class)->latest('shared-descriptions')['findings'][0];
        $this->assertSame('seo_description', $finding['path']);
        $this->assertSame('The same meta description as 1 other page, such as /two.', $finding['message']);
        $this->assertSame(['two'], $finding['details']['shared_with']);
    }

    public function test_a_translation_does_not_share_its_own_original_s_description(): void
    {
        $origin = $this->page('one', ['seo_description' => 'We sell carts.']);
        $origin->makeLocalization('other')->id('one-other')->slug('one')->data([])->save();

        $this->assertSame([], $this->found('shared-descriptions'));

        $this->page('two', ['seo_description' => 'We sell carts.'], 'other');

        $this->assertSame(['one', 'one-other', 'two'], $this->found('shared-descriptions'));

        $messages = collect(app(ContentChecks::class)->latest('shared-descriptions')['findings'])->pluck('message', 'subject');
        $this->assertSame('The same meta description as 1 other page, such as /one.', $messages['entry:two']);
    }

    public function test_a_finding_lists_only_a_few_of_the_pages_it_shares_with(): void
    {
        foreach (range(1, 9) as $number) {
            $this->page("page-{$number}", ['seo_description' => 'We sell carts.']);
        }

        $this->assertCount(9, $this->found('shared-descriptions'));

        foreach (app(ContentChecks::class)->latest('shared-descriptions')['findings'] as $finding) {
            $this->assertStringContainsString('8 other pages', $finding['message']);
            $this->assertCount(5, $finding['details']['shared_with']);
            $this->assertNotContains(substr($finding['subject'], 6), $finding['details']['shared_with']);
        }
    }

    /** @return array<string, array{array<string, mixed>, bool}> the page's fields, and whether it is empty */
    public static function pages(): array
    {
        $text = fn (array $nodes, array $more = []) => ['page_builder' => [self::HERO, ['type' => 'text', 'text' => $nodes, ...$more]]];

        return [
            'no blocks' => [[], true],
            'a hero and an unfilled text' => [['page_builder' => [self::HERO, ['type' => 'text', 'align' => 'left']]], true],
            'a text with a heading alone' => [$text([self::heading(2)], ['heading' => 'Policy']), true],
            'an empty paragraph' => [$text([['type' => 'paragraph'], self::paragraph(' ')]), true],
            'only search fields, an author and a share image' => [['seo_description' => 'About us.', 'og_image' => 'card.jpg', 'author' => ['ann']], true],
            'a hidden text' => [$text([self::paragraph('Hej')], ['enabled' => false]), true],
            'an empty gallery' => [['page_builder' => [['type' => 'gallery', 'images' => []]]], true],
            'empty markup' => [['content' => "# Policy\n\n<p>&nbsp;</p><h2>More</h2>"], true],
            'a text' => [$text([self::heading(2), self::paragraph('Hej')]), false],
            'a set in a text' => [$text([['type' => 'set', 'attrs' => ['id' => 'a', 'values' => ['type' => 'lead', 'text' => 'Hej']]]]), false],
            'an empty set in a text' => [$text([['type' => 'set', 'attrs' => ['id' => 'a', 'values' => ['type' => 'lead', 'text' => '']]]]), true],
            'saved as HTML' => [['page_builder' => [['type' => 'text', 'text' => '<p>Hej</p>']]], false],
            'a hero with a text of its own' => [['page_builder' => [[...self::HERO, 'subtitle' => [self::paragraph('Hej')]]]], false],
            'a gallery' => [['page_builder' => [['type' => 'gallery', 'images' => ['a.jpg']]]], false],
            'a hero with buttons' => [['page_builder' => [[...self::HERO, 'buttons' => [['label' => 'Contact', 'entry' => ['a']]], 'cta' => ['label' => 'More', 'entry' => ['b']]]]], true],
            'a hero with a button without a link' => [['page_builder' => [[...self::HERO, 'buttons' => [['label' => 'Fri frakt', 'entry' => null]]]]], false],
            'a hero with a linked item of two lines' => [['page_builder' => [[...self::HERO, 'cta' => ['label' => 'Frakt', 'query_string' => 'Fri i hela landet', 'entry' => ['b']]]]], false],
            'a hero with a button among its parts' => [['page_builder' => [[...self::HERO, 'parts' => [['type' => 'button', 'label' => 'More', 'entry' => ['b']]]]]], true],
            'a hero with a search box' => [['page_builder' => [[...self::HERO, 'parts' => [['type' => 'search']]]]], false],
            'a hero with facts' => [['page_builder' => [[...self::HERO, 'facts' => [['label' => '100 år']]]]], false],
            'a list of titled items' => [['page_builder' => [['type' => 'columns', 'items' => [['type' => 'item', 'title' => 'Mån-fre 8-17', 'body' => '']]]]], false],
            'a list without items' => [['page_builder' => [['type' => 'columns', 'heading' => 'Öppettider', 'items' => []]]], true],
            'a video in a text' => [$text([['type' => 'video', 'attrs' => ['src' => 'https://youtu.be/a']]]), false],
            'a fact beside the blocks' => [['phone' => '0580-888 80'], false],
            'a list of labels' => [['page_builder' => [['type' => 'numbers', 'items' => [['label' => '100 år']]]]], false],
            'a block that fetches its content' => [['page_builder' => [self::HERO, ['type' => 'news', 'limit' => 3]]], false],
            'a block the blueprint no longer has' => [['page_builder' => [['type' => 'gone']]], false],
            'content beside the blocks' => [['content' => 'Hej'], false],
            'a template of its own' => [['template' => 'contact'], false],
            'a redirect' => [['redirect' => 'https://example.com'], false],
        ];
    }

    #[DataProvider('pages')]
    public function test_a_page_with_nothing_but_a_title_is_named(array $data, bool $empty): void
    {
        $this->page('policy', $data);

        $this->assertSame($empty ? ['policy'] : [], $this->found('empty-pages'));
    }

    public function test_a_site_names_the_blocks_that_bring_their_own_content_and_its_heroes(): void
    {
        $this->page('contact', ['page_builder' => [['type' => 'form', 'intro' => '']]]);
        $this->page('picture', ['page_builder' => [self::HERO]]);
        $this->page('form-in-hero', ['page_builder' => [[...self::HERO, 'parts' => [['type' => 'form', 'intro' => '']]]]]);

        $this->assertSame(['contact', 'form-in-hero', 'picture'], $this->found('empty-pages'));

        config(['core-web.checks.body.own_content' => ['form']]);

        $this->assertSame(['picture'], $this->found('empty-pages'));

        config(['core-web.checks.body.own_content' => ['form'], 'core-web.checks.body.heroes' => []]);

        $this->assertSame([], $this->found('empty-pages'));
    }

    public function test_pages_nobody_reads_as_a_page_are_left_out(): void
    {
        $this->page('news', []);
        $this->page('lost', [])->makeLocalization('other')->id('lost-other')->slug('lost')->data([])->save();
        $draft = $this->page('draft', []);
        $draft->published(false)->save();
        Collection::make('articles')->sites(['default'])->mount('news')->routes('/news/{slug}')->save();
        $set = GlobalSet::make('configuration')->title('Configuration')->sites(['default' => null, 'other' => null]);
        $set->save();
        $set->in('default')->data(['error_404_entry' => ['lost']])->save();

        $this->assertSame([], $this->found('empty-pages'));
    }

    public function test_a_collection_without_a_body_field_is_its_template_s(): void
    {
        Blueprint::make('person')->setNamespace('collections.people')->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']], ['handle' => 'bio', 'field' => ['type' => 'textarea']]]])->save();
        Collection::make('people')->sites(['default'])->routes('/people/{slug}')->save();
        Entry::make()->id('ann')->collection('people')->locale('default')->slug('ann')->data(['title' => 'Ann'])->save();

        $this->assertSame([], $this->found('empty-pages'));
    }

    public function test_an_inherited_text_is_a_translation_s_own_content(): void
    {
        $origin = $this->page('policy', ['content' => 'Hej']);
        $origin->makeLocalization('other')->id('policy-other')->slug('policy')->data(['title' => 'Policy'])->save();

        $this->assertSame([], $this->found('empty-pages'));
    }

    public function test_pages_without_a_main_heading_are_named_once_the_site_says_which_blocks_have_one(): void
    {
        $this->page('opens-with-text', ['page_builder' => [['type' => 'text', 'text' => [self::heading(2), self::paragraph('Hej')]]]]);
        $this->page('hidden-hero', ['page_builder' => [[...self::HERO, 'enabled' => false]]]);
        $this->page('untitled-hero', ['page_builder' => [['type' => 'hero', 'heading' => '']]]);
        $this->page('hero', ['page_builder' => [self::HERO]]);
        $this->page('level-one', ['page_builder' => [['type' => 'text', 'text' => [self::heading(1)]]]]);
        $this->page('markup', ['content' => '<h1 class="big">Hej</h1>']);
        $this->page('markdown', ['content' => "Hej\n# Rubrik"]);
        $this->page('own-template', ['template' => 'contact']);

        $this->assertSame([], $this->found('missing-headings'));

        config(['core-web.checks.headings.blocks' => ['hero' => 'heading']]);
        $this->assertSame(['hidden-hero', 'opens-with-text', 'untitled-hero'], $this->found('missing-headings'));

        config(['core-web.checks.headings.blocks' => ['hero']]);
        $this->assertSame(['hidden-hero', 'opens-with-text'], $this->found('missing-headings'));

        config(['core-web.checks.headings.blocks' => ['banner']]);
        $this->assertSame([], $this->found('missing-headings'), 'No page can hold the block, so their templates print the heading.');
    }

    public function test_each_check_reads_only_its_named_collections(): void
    {
        $this->page('one', ['seo_description' => 'We sell carts.', 'page_builder' => [['type' => 'text']]]);
        $this->page('two', ['seo_description' => 'We sell carts.', 'page_builder' => [['type' => 'text']]]);
        config(['core-web.checks.headings.blocks' => ['hero']]);

        foreach (['shared-descriptions' => 'descriptions', 'empty-pages' => 'body', 'missing-headings' => 'headings'] as $check => $group) {
            $this->assertCount(2, $this->found($check));
            config(["core-web.checks.{$group}.collections" => ['articles']]);
            $this->assertSame([], $this->found($check));
        }
    }
}
