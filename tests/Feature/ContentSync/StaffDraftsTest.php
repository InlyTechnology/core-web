<?php

namespace Inly\CoreWeb\Tests\Feature\ContentSync;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inly\CoreWeb\ContentSync\ContentPush;
use Inly\CoreWeb\Drafts\DraftAuthor;
use Inly\CoreWeb\Drafts\DraftBase;
use Inly\CoreWeb\Drafts\DraftProvenance;
use Inly\CoreWeb\Proposals\Proposals;
use Inly\CoreWeb\Proposals\ProposalTargets;
use Inly\CoreWeb\StaffSignIn\StaffAccounts;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Revision as RevisionFacade;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Facades\YAML;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

/** Whose a pushed draft is once the staff account that pushed it was deleted for sitting idle. */
class StaffDraftsTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;
    use SyncsContent;

    protected array $features = ['content_sync', 'drafts', 'staff_sign_in'];

    private const ANNA = ['sub' => 'staff:01anna', 'email' => 'anna@inly.se', 'name' => 'Anna Inly'];

    private const BO = ['sub' => 'staff:02bo', 'email' => 'bo@inly.se', 'name' => 'Bo Inly'];

    private const PATH = 'collections/pages/about.md';

    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();

        Storage::fake('local');
        $this->scratch = sys_get_temp_dir().'/core-web-staff-drafts-'.uniqid();

        config([
            'core-web.content_sync.tokens.disk' => 'local',
            'core-web.drafts.collections' => ['pages' => []],
            'core-web.drafts.proposals.disk' => 'local',
            'statamic.revisions.enabled' => true,
            'statamic.revisions.path' => $this->scratch.'/revisions',
        ]);
        Site::setSites(['default' => ['name' => 'Default', 'url' => 'http://default.test/', 'locale' => 'sv_SE']]);
        Blueprint::setDirectory($this->scratch.'/blueprints');
        Collection::make('pages')->sites(['default'])->revisionsEnabled(true)->save();
        Blueprint::make('page')->setNamespace('collections.pages')->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']], ['handle' => 'lead', 'field' => ['type' => 'text']]]])->save();
        Entry::make()->id('about')->collection('pages')->locale('default')->slug('about')->data(['title' => 'About'])->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);

        parent::tearDown();
    }

    /** @param  array{sub: string, email: string, name: string}  $person */
    private function signIn(array $person): UserContract
    {
        return app(StaffAccounts::class)->accountFor($person);
    }

    private function pruneAfterADay(): void
    {
        $this->travel(25)->hours();
        $this->artisan('core-web:prune-staff-accounts')->assertSuccessful();
    }

    /** One file pushed as the person, `draft` being the hash their checkout's last push of it left. */
    private function push(UserContract $user, array $data, ?string $draft = null, array $options = []): TestResponse
    {
        return $this->withToken($this->tokenFor($user))->postJson('/!/core-web/sync/push', [
            'items' => [array_filter(['path' => self::PATH, 'contents' => "---\n".YAML::dump(['id' => 'about', ...$data])."---\n", 'draft' => $draft])],
            ...$options,
        ])->assertOk();
    }

    public function test_the_same_person_still_holds_their_draft_after_their_account_was_deleted_and_made_again(): void
    {
        $draft = $this->push($this->signIn(self::ANNA), ['title' => 'About us'], options: ['force' => true])
            ->assertJsonPath('results.0.status', 'working_copy')->json('results.0.draft');

        $this->pruneAfterADay();

        $this->push($this->signIn(self::ANNA), ['title' => 'About all of us'], $draft)->assertJsonPath('results.0.status', 'working_copy');
        $this->assertSame('About all of us', Entry::find('about')->fromWorkingCopy()->get('title'));
    }

    /** The last push's draft hash, with the account that pushed it deleted since. */
    private function leftByAnna(string $email = 'anna@old.test'): string
    {
        $anna = $this->cmsUser($email, super: true);
        $draft = $this->push($anna, ['title' => 'About us'], options: ['force' => true])->json('results.0.draft');
        $anna->delete();

        return $draft;
    }

    private function base(): string
    {
        return ContentPush::hash('entries', Entry::find('about'))['hash'];
    }

    public function test_another_staff_person_does_not_get_the_draft_by_signing_in(): void
    {
        $draft = $this->push($this->signIn(self::ANNA), ['title' => 'About us'], options: ['force' => true])->json('results.0.draft');

        $this->pruneAfterADay();

        $this->push($this->signIn(self::BO), ['title' => 'Mine'], $draft)->assertJsonPath('results.0.error', 'held');
    }

    public function test_an_account_made_again_gets_the_id_it_had_and_keeps_an_older_random_one(): void
    {
        $first = $this->signIn(self::ANNA)->id();
        $this->assertTrue(Str::isUuid($first));
        $this->assertNotSame($first, $this->signIn(self::BO)->id());

        $this->pruneAfterADay();
        $this->assertNull(User::find($first));
        $this->assertSame($first, $this->signIn(self::ANNA)->id());

        // An account made before ids followed the person stays the one it is until it is deleted.
        User::find($first)->delete();
        $older = $this->cmsUser('anna@inly.se', super: true);
        $older->set(StaffAccounts::MARKER, self::ANNA['sub'])->save();
        $this->assertSame($older->id(), $this->signIn(self::ANNA)->id());
    }

    public function test_on_solo_the_same_person_still_holds_their_proposal(): void
    {
        config(['statamic.editions.pro' => false]);

        $this->propose($this->signIn(self::ANNA), '456')->assertJsonPath('results.0.status', 'proposal');
        $this->pruneAfterADay();
        $this->assertCount(0, User::all());

        $this->propose($this->signIn(self::ANNA), '789')->assertJsonPath('results.0.status', 'proposal')->assertJsonMissingPath('results.0.took_over');
    }

    private function propose(UserContract $user, string $phone, array $options = []): TestResponse
    {
        if (GlobalSet::find('settings') === null) {
            $set = GlobalSet::make('settings')->title('Settings');
            $set->save();
            $set->in('default')->data(['phone' => '123'])->save();
            Blueprint::make('settings')->setNamespace('globals')->setContents(['fields' => [['handle' => 'phone', 'field' => ['type' => 'text']]]])->save();
        }

        $current = ContentPush::hash('globals', GlobalSet::find('settings')->in('default'));

        return $this->withToken($this->tokenFor($user))->postJson('/!/core-web/sync/push', [
            'items' => [['path' => $current['path'], 'contents' => YAML::dump(['phone' => $phone]), 'base' => $current['hash']]],
            ...$options,
        ])->assertOk();
    }

    public function test_a_draft_a_push_left_is_taken_over_only_when_asked(): void
    {
        $draft = $this->leftByAnna();
        $bo = $this->signIn(self::BO);

        $this->push($bo, ['title' => 'About us all'], $draft)
            ->assertJsonPath('results.0.error', 'held')->assertJsonPath('results.0.held_by', null)
            ->assertJsonPath('results.0.message', fn (string $message) => str_contains($message, 'anna@old.test pushed') && str_contains($message, '--take-over'));

        $this->push($bo, ['title' => 'About us all'], $draft, ['take_over' => true, 'dry_run' => true])->assertJsonPath('results.0.took_over', 'anna@old.test');
        $this->assertSame('About us', Entry::find('about')->fromWorkingCopy()->get('title'));

        $taken = $this->push($bo, ['title' => 'About us all'], $draft, ['take_over' => true])
            ->assertJsonPath('results.0.status', 'working_copy')->assertJsonPath('results.0.took_over', 'anna@old.test')->json('results.0.draft');
        $this->assertSame($bo->id(), Entry::find('about')->workingCopy()->user()->id());

        $this->push($bo, ['title' => 'Mine now'], $taken)->assertJsonPath('results.0.status', 'working_copy')->assertJsonMissingPath('results.0.took_over');
    }

    public function test_a_checkout_without_the_draft_does_not_take_it_over_unless_it_holds_the_same(): void
    {
        $this->leftByAnna();
        $bo = $this->signIn(self::BO);
        $options = ['take_over' => true];

        $this->pushBased($bo, ['title' => 'Mine'], $options)->assertJsonPath('results.0.error', 'working_copy');
        $this->pushBased($bo, ['title' => 'About us'])->assertJsonPath('results.0.error', 'held');
        $this->pushBased($bo, ['title' => 'About us'], $options)->assertJsonPath('results.0.took_over', 'anna@old.test');
    }

    private function pushBased(UserContract $user, array $data, array $options = []): TestResponse
    {
        return $this->withToken($this->tokenFor($user))->postJson('/!/core-web/sync/push', [
            'items' => [['path' => self::PATH, 'contents' => "---\n".YAML::dump(['id' => 'about', ...$data])."---\n", 'base' => $this->base()]],
            ...$options,
        ])->assertOk();
    }

    public function test_a_draft_whose_holder_exists_is_never_taken_over(): void
    {
        $anna = $this->signIn(self::ANNA);
        $draft = $this->push($anna, ['title' => 'About us'], options: ['force' => true])->json('results.0.draft');

        $this->push($this->signIn(self::BO), ['title' => 'Mine'], $draft, ['take_over' => true])
            ->assertJsonPath('results.0.error', 'held')->assertJsonPath('results.0.held_by.email', 'anna@inly.se')
            ->assertJsonPath('results.0.message', fn (string $message) => ! str_contains($message, '--take-over'));
    }

    public function test_a_draft_an_editor_made_or_changed_is_never_taken_over(): void
    {
        // Made in the CP by an editor whose account is gone since.
        $editor = $this->cmsUser('eva@client.test', super: true);
        $entry = Entry::find('about');
        $entry->set('title', 'Eva wrote this')->makeWorkingCopy()->user($editor)->save();
        $editor->delete();
        $bo = $this->signIn(self::BO);

        $draft = app(DraftBase::class)->hash(Entry::find('about'));
        $this->push($bo, ['title' => 'Mine'], $draft, ['take_over' => true])->assertJsonPath('results.0.error', 'held')
            ->assertJsonPath('results.0.message', fn (string $message) => ! str_contains($message, '--take-over'));

        // Pushed, then changed in the CP: the checkout no longer has it as it is, whoever's account is gone.
        Entry::find('about')->deleteWorkingCopy();
        $draft = $this->leftByAnna();
        $editor = $this->cmsUser('eva@client.test', super: true);
        $copy = Entry::find('about')->fromWorkingCopy();
        $copy->set('title', 'Eva changed this')->makeWorkingCopy()->user($editor)->save();

        $this->push($bo, ['title' => 'Mine'], $draft, ['take_over' => true])->assertJsonPath('results.0.status', 'refused');
        $editor->delete();
        $this->push($bo, ['title' => 'Mine'], $draft, ['take_over' => true])->assertJsonPath('results.0.status', 'refused');
        $this->pushBased($bo, ['title' => 'Mine'], ['take_over' => true])->assertJsonPath('results.0.status', 'refused');
        $this->assertSame('Eva changed this', Entry::find('about')->fromWorkingCopy()->get('title'));
    }

    public function test_a_pushed_draft_an_editor_saved_unchanged_is_never_taken_over(): void
    {
        $draft = $this->leftByAnna();
        $eva = $this->cmsUser('eva@client.test', super: true);
        Entry::find('about')->fromWorkingCopy()->makeWorkingCopy()->user($eva)->save();
        $eva->delete();

        $this->push($this->signIn(self::BO), ['title' => 'Mine'], $draft, ['take_over' => true])->assertJsonPath('results.0.error', 'held')
            ->assertJsonPath('results.0.message', fn (string $message) => ! str_contains($message, 'anna@old.test'));
        $this->assertSame('About us', Entry::find('about')->fromWorkingCopy()->get('title'));
    }

    public function test_a_draft_its_pusher_saved_in_the_cp_is_still_the_pushs(): void
    {
        $anna = $this->cmsUser('anna@old.test', super: true);
        $draft = $this->push($anna, ['title' => 'About us'], options: ['force' => true])->json('results.0.draft');
        Entry::find('about')->fromWorkingCopy()->makeWorkingCopy()->user($anna)->save();
        $anna->delete();

        $this->push($this->signIn(self::BO), ['title' => 'Mine'], $draft, ['take_over' => true])->assertJsonPath('results.0.took_over', 'anna@old.test');
    }

    public function test_only_the_file_taken_over_says_so(): void
    {
        Entry::make()->id('home')->collection('pages')->locale('default')->slug('home')->data(['title' => 'Home'])->save();
        $draft = $this->leftByAnna();
        $home = ContentPush::hash('entries', Entry::find('home'))['hash'];

        $results = $this->withToken($this->tokenFor($this->signIn(self::BO)))->postJson('/!/core-web/sync/push', ['take_over' => true, 'items' => [
            ['path' => self::PATH, 'contents' => "---\nid: about\ntitle: Mine\n---\n", 'draft' => $draft],
            ['path' => 'collections/pages/home.md', 'contents' => "---\nid: home\ntitle: Welcome\n---\n", 'base' => $home],
        ]])->assertOk()->json('results');

        $this->assertSame(['anna@old.test', null], array_map(fn (array $result) => $result['took_over'] ?? null, $results));
    }

    public function test_an_id_already_in_use_is_never_given_again(): void
    {
        $first = $this->signIn(self::ANNA);
        // The same id without the marker is someone else's account now.
        $first->remove(StaffAccounts::MARKER);
        $first->email('client@example.com')->save();

        $again = $this->signIn(self::ANNA);
        $this->assertNotSame($first->id(), $again->id());
        $this->assertSame('client@example.com', User::find($first->id())->email());
    }

    public function test_a_pushed_revision_an_editor_restored_is_never_taken_over(): void
    {
        $draft = $this->leftByAnna();
        $pushed = RevisionFacade::findWorkingCopyByKey(Entry::find('about')->workingCopy()->key());
        Entry::find('about')->deleteWorkingCopy();

        // As RestoreEntryRevisionController: the restored copy keeps the pushed revision's user and provenance.
        $this->actingAs($this->cmsUser('eva@client.test', super: true));
        $pushed->date(now())->action('working')->save();
        $this->assertSame('content-push', DraftProvenance::via(Entry::find('about')->workingCopy()));

        $this->push($this->signIn(self::BO), ['title' => 'Mine'], $draft, ['take_over' => true])->assertJsonPath('results.0.error', 'held');
    }

    public function test_an_unpublished_entry_its_pusher_saved_over_an_editors_change_is_not_taken_over(): void
    {
        $anna = $this->cmsUser('anna@old.test', super: true);
        $item = ['path' => 'collections/pages/new.md', 'contents' => "---\nid: new\npublished: false\ntitle: New\n---\n"];
        $this->withToken($this->tokenFor($anna))->postJson('/!/core-web/sync/push', ['items' => [$item]])->assertJsonPath('results.0.status', 'draft_entry');

        $this->travel(1)->minutes();
        Entry::find('new')->set('lead', 'Eva wrote this')->updateLastModified($this->cmsUser('eva@client.test', super: true))->save();
        Entry::find('new')->updateLastModified($anna)->save();
        $anna->delete();

        $this->withToken($this->tokenFor($this->signIn(self::BO)))->postJson('/!/core-web/sync/push', [
            'items' => [[...$item, 'base' => ContentPush::hash('entries', Entry::find('new'))['hash']]], 'take_over' => true,
        ])->assertJsonPath('results.0.error', 'held');
        $this->assertSame('Eva wrote this', Entry::find('new')->get('lead'));
    }

    public function test_force_is_suggested_only_over_a_draft_of_ones_own(): void
    {
        $this->leftByAnna();
        $bo = $this->signIn(self::BO);
        $this->pushBased($bo, ['title' => 'Mine'])->assertJsonPath('results.0.error', 'working_copy')
            ->assertJsonPath('results.0.message', fn (string $message) => ! str_contains($message, '--force'));

        Entry::find('about')->fromWorkingCopy()->makeWorkingCopy()->user($bo)->save();
        $this->pushBased($bo, ['title' => 'Mine'])->assertJsonPath('results.0.error', 'working_copy')
            ->assertJsonPath('results.0.message', fn (string $message) => str_contains($message, '--force'));
    }

    public function test_a_proposal_whose_pusher_only_changed_address_is_never_taken_over(): void
    {
        $anna = $this->cmsUser('anna@inly.se', super: true);
        $this->propose($anna, '456');
        $anna->email('anna.new@inly.se')->save();

        $this->propose($this->signIn(self::ANNA), '789', ['take_over' => true])->assertJsonPath('results.0.error', 'held')->assertJsonPath('results.0.held_by.email', 'anna.new@inly.se');
    }

    public function test_a_draft_saved_without_a_user_is_never_taken_over(): void
    {
        $draft = $this->leftByAnna();
        // As one saved again without a user before drafts were marked as edited.
        $copy = RevisionFacade::findWorkingCopyByKey(Entry::find('about')->workingCopy()->key());
        Auth::forgetGuards();
        $copy->user(false)->save();
        $this->assertArrayNotHasKey(DraftProvenance::EDITED, DraftProvenance::of(Entry::find('about')->workingCopy()));

        $this->push($this->signIn(self::BO), ['title' => 'Mine'], $draft, ['take_over' => true])->assertJsonPath('results.0.error', 'held');
    }

    public function test_another_sources_proposal_is_never_taken_over(): void
    {
        $this->propose($this->cmsUser('boss@example.com', super: true), '1');
        $proposals = app(Proposals::class);
        $proposals->discard($proposals->open()[0]->id, User::findByEmail('boss@example.com'));

        $anna = $this->cmsUser('anna@inly.se', super: true);
        $target = ProposalTargets::resolve('global:settings:default');
        $proposals->propose(new DraftAuthor($anna, 'Anna', DraftProvenance::make('core-ai', ['by' => 'anna@inly.se']), 'Drafted'), $target, ['phone' => '456'], Proposals::base($target));
        $anna->delete();

        $this->propose($this->signIn(self::ANNA), '789', ['take_over' => true])->assertJsonPath('results.0.error', 'held');
    }

    public function test_an_unpublished_entry_a_push_left_is_taken_over_unless_an_editor_saved_it_since(): void
    {
        $anna = $this->cmsUser('anna@old.test', super: true);
        $push = fn (UserContract $user, string $title, ?string $draft, array $options = []) => $this->withToken($this->tokenFor($user))->postJson('/!/core-web/sync/push', [
            'items' => [array_filter(['path' => 'collections/pages/new.md', 'contents' => "---\nid: new\npublished: false\ntitle: {$title}\n---\n", 'draft' => $draft])],
            ...$options,
        ])->assertOk();
        $draft = $push($anna, 'New', null)->assertJsonPath('results.0.status', 'draft_entry')->json('results.0.draft');
        $anna->delete();
        $bo = $this->signIn(self::BO);

        $push($bo, 'Newer', $draft)->assertJsonPath('results.0.error', 'held')->assertJsonPath('results.0.message', fn (string $message) => str_contains($message, '--take-over'));
        $draft = $push($bo, 'Newer', $draft, ['take_over' => true])->assertJsonPath('results.0.took_over', 'anna@old.test')->json('results.0.draft');
        $bo->delete();

        // An editor's CP save of an unpublished entry writes no revision, so the push's stays the latest.
        $eva = $this->cmsUser('eva@client.test', super: true);
        Entry::find('new')->updateLastModified($eva)->save();
        $eva->delete();

        $push($this->signIn(self::ANNA), 'Mine', $draft, ['take_over' => true])->assertJsonPath('results.0.error', 'held')
            ->assertJsonPath('results.0.message', fn (string $message) => ! str_contains($message, '--take-over'));
    }

    public function test_a_proposal_is_replaced_only_by_the_same_address_whose_account_is_gone(): void
    {
        $anna = $this->cmsUser('anna@inly.se', super: true);
        $this->propose($anna, '456');
        $this->propose($this->signIn(self::BO), '789', ['take_over' => true])->assertJsonPath('results.0.error', 'held');

        $anna->delete();
        $this->propose($this->signIn(self::BO), '789', ['take_over' => true])->assertJsonPath('results.0.error', 'held')
            ->assertJsonPath('results.0.message', fn (string $message) => ! str_contains($message, '--take-over'));

        $again = $this->signIn(self::ANNA);
        $this->propose($again, '789')->assertJsonPath('results.0.error', 'held')->assertJsonPath('results.0.message', fn (string $message) => str_contains($message, '--take-over'));
        $this->propose($again, '789', ['take_over' => true])->assertJsonPath('results.0.status', 'proposal')->assertJsonPath('results.0.took_over', 'anna@inly.se');
        $this->assertCount(1, app(Proposals::class)->open());
        $this->assertSame((string) $again->id(), app(Proposals::class)->open()[0]->userId);
    }

    public function test_taking_over_and_force_do_not_go_together(): void
    {
        $this->withToken($this->tokenFor($this->signIn(self::BO)))->postJson('/!/core-web/sync/push', [
            'items' => [['path' => self::PATH, 'contents' => 'x']], 'force' => true, 'take_over' => true,
        ])->assertStatus(422)->assertJsonPath('error', 'take_over_force');
    }
}
