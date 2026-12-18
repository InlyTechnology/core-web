<?php

namespace Inly\CoreWeb\Tests\Feature\Drafts;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inly\CoreWeb\Drafts\DraftAuthor;
use Inly\CoreWeb\Drafts\DraftProvenance;
use Inly\CoreWeb\Proposals\Proposals;
use Inly\CoreWeb\Proposals\Targets\NavTarget;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Nav;
use Statamic\Facades\User;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

class NavProposalAcrossSitesTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected array $features = ['drafts'];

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
}
