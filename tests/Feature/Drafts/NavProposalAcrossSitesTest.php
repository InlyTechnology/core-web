<?php

namespace Inly\CoreWeb\Tests\Feature\Drafts;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inly\CoreWeb\Checks\ContentChecks;
use Inly\CoreWeb\Drafts\DraftAuthor;
use Inly\CoreWeb\Drafts\DraftProvenance;
use Inly\CoreWeb\Proposals\Proposals;
use Inly\CoreWeb\Proposals\Targets\CollectionTreeTarget;
use Inly\CoreWeb\Proposals\Targets\NavTarget;
use Inly\CoreWeb\Proposals\Targets\TreeTarget;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Nav;
use Statamic\Facades\User;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

class NavProposalAcrossSitesTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected array $features = ['drafts', 'checks'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['statamic.system.multisite' => true]);
        Collection::make('pages')->sites(['default', 'other'])->routes('{slug}')->save();
        Entry::make()->collection('pages')->locale('default')->id('about')->slug('om-oss')->published(true)->save();
        Entry::make()->collection('pages')->locale('other')->id('elsewhere')->slug('borta')->published(true)->save();
        $nav = Nav::make('group')->title('Group')->collections(['pages'])->maxDepth(1);
        $nav->save();
        $nav->makeTree('default', [])->save();
    }

    public function test_a_nav_holds_another_sites_page_only_where_it_selects_across_sites(): void
    {
        $tree = [['entry' => 'about'], ['entry' => 'elsewhere']];
        $user = User::make()->email('ann@example.com')->makeSuper();
        $user->save();
        $author = new DraftAuthor($user, 'Ann', DraftProvenance::make('test'), 'Built by a test');
        $proposals = app(Proposals::class);

        $target = NavTarget::make('group', 'default');

        try {
            $proposals->propose($author, $target, $tree, Proposals::base($target));
            $this->fail('A nav that keeps to its site took another site\'s page.');
        } catch (ValidationException $e) {
            $this->assertSame(['value.1.entry'], array_keys($e->errors()));
        }

        Nav::find('group')->canSelectAcrossSites(true)->save();
        $target = NavTarget::make('group', 'default');
        $result = $proposals->propose($author, $target, $tree, Proposals::base($target));
        $proposals->apply($result['id'], $user);

        $this->assertSame(['about', 'elsewhere'], array_column(Nav::find('group')->in('default')->tree(), 'entry'));
    }

    public function test_across_sites_a_nav_still_keeps_to_its_collections_and_a_page_tree_to_its_site(): void
    {
        Collection::make('news')->sites(['default', 'other'])->routes('/news/{slug}')->save();
        Entry::make()->collection('news')->locale('other')->id('story')->slug('story')->published(true)->save();
        Collection::find('pages')->structureContents(['root' => false])->save();
        Collection::find('pages')->structure()->makeTree('default', [['entry' => 'about']])->save();
        Nav::find('group')->canSelectAcrossSites(true)->save();

        $nav = NavTarget::make('group', 'default');
        $this->assertSame(['value.0.entry'], array_keys($this->refusal($nav, [['entry' => 'story']])));

        $pages = CollectionTreeTarget::make('pages', 'default');
        $this->assertArrayHasKey('value.1.entry', $this->refusal($pages, [['entry' => 'about'], ['entry' => 'elsewhere']]));
    }

    public function test_the_own_url_links_check_offers_another_sites_page_only_where_the_nav_can_hold_it(): void
    {
        Nav::find('group')->in('default')->tree([['url' => 'http://other.test/borta', 'title' => 'Borta']])->save();
        $findings = fn () => collect(app(ContentChecks::class)->run(app(ContentChecks::class)->get('own-url-links'))['findings'])->where('subject', 'nav:group:default');

        $this->assertCount(0, $findings(), 'A nav that keeps to its site cannot hold the page, so there is nothing to fix.');

        Nav::find('group')->canSelectAcrossSites(true)->save();
        $this->assertTrue($findings()->first()['fixable']);
        $this->assertSame('elsewhere', $findings()->first()['details']['entry_id']);
    }

    /** @return array<string, mixed> the validation errors a proposal of the tree gets */
    private function refusal(TreeTarget $target, array $tree): array
    {
        try {
            $target->validate($tree);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('The tree was accepted.');
    }
}
