<?php

namespace Inly\CoreWeb\Tests\Feature\Drafts;

use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Inly\CoreWeb\Drafts\DraftAuthor;
use Inly\CoreWeb\Drafts\DraftBase;
use Inly\CoreWeb\Drafts\DraftProvenance;
use Inly\CoreWeb\Drafts\DraftWriter;
use Inly\CoreWeb\Drafts\EntryFields;
use Inly\CoreWeb\Drafts\StoredValues;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

/** A translation that keeps its origin's title, drafted with the values a content:push sends. */
class TranslationDraftTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected array $features = ['drafts'];

    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scratch = sys_get_temp_dir().'/core-web-translation-'.uniqid();
        config([
            'statamic.system.multisite' => true,
            'statamic.revisions.enabled' => true,
            'statamic.revisions.path' => $this->scratch.'/revisions',
            'core-web.drafts.collections' => ['pages' => []],
        ]);
        Blueprint::setDirectory($this->scratch.'/blueprints');
        Site::setSites([
            'default' => ['name' => 'Default', 'url' => 'http://default.test/', 'locale' => 'sv_SE'],
            'other' => ['name' => 'Other', 'url' => 'http://other.test/', 'locale' => 'en_GB'],
            'third' => ['name' => 'Third', 'url' => 'http://third.test/', 'locale' => 'de_DE'],
        ]);

        Collection::make('pages')->sites(['default', 'other', 'third'])->revisionsEnabled(true)->routes('{slug}')->save();
        Blueprint::make('page')->setNamespace('collections.pages')->setContents(['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text', 'validate' => ['required']]],
            ['handle' => 'lead', 'field' => ['type' => 'text']],
            ['handle' => 'intro', 'field' => ['type' => 'text']],
            ['handle' => 'show_cta', 'field' => ['type' => 'toggle']],
            ['handle' => 'cta', 'field' => ['type' => 'text', 'if' => ['show_cta' => 'equals true']]],
        ]])->save();

        Entry::make()->collection('pages')->locale('default')->id('origin')->slug('bandstal')->data(['title' => 'Bandstål', 'lead' => 'Svensk', 'intro' => 'Svensk ingress', 'show_cta' => true])->published(true)->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);

        parent::tearDown();
    }

    private function translation(array $data = ['lead' => 'English'], bool $published = true): void
    {
        // The pusher's own unpublished entry, as a checkout's earlier push leaves it.
        Entry::make()->collection('pages')->locale('other')->id('translation')->origin('origin')->slug('bandstal')->data($data)->published($published)->updateLastModified($this->user())->save();
    }

    private function user(): UserContract
    {
        if ($user = User::findByEmail('ann@example.com')) {
            return $user;
        }

        $user = User::make()->email('ann@example.com')->makeSuper();
        $user->save();

        return $user;
    }

    private function write(array $fields, bool $dryRun = false, string $id = 'translation'): array
    {
        return app(DraftWriter::class)->write(
            new DraftAuthor($this->user(), 'Ann', DraftProvenance::make('test'), 'Drafted by a test'),
            ['collection' => 'pages', 'entry_id' => $id, 'site' => 'other', 'fields' => $fields, 'dry_run' => $dryRun, 'base_hash' => app(DraftBase::class)->hash(Entry::find($id))],
            new StoredValues,
        );
    }

    public function test_a_live_translation_gets_a_working_copy_without_the_title_it_inherits(): void
    {
        $this->translation();

        $this->assertSame(['lead'], $this->write(['lead' => 'Changed'], dryRun: true)['changed_fields']);
        $this->assertSame(DraftWriter::STATUS_WORKING_COPY, $this->write(['lead' => 'Changed'])['status']);

        $draft = Entry::find('translation')->fromWorkingCopy();
        $this->assertSame('Changed', $draft->get('lead'));
        $this->assertFalse($draft->data()->has('title'), 'The title stays the origin\'s, not a copy of it.');
        $this->assertSame('Bandstål', $draft->value('title'));
    }

    public function test_an_unpublished_translation_is_drafted_in_place_and_its_draft_published(): void
    {
        $this->translation(published: false);

        $this->assertSame(DraftWriter::STATUS_DRAFT_ENTRY, $this->write(['lead' => 'Changed'])['status']);
        $entry = Entry::find('translation');
        $this->assertSame('Changed', $entry->get('lead'));
        $this->assertFalse($entry->data()->has('title'));

        app(DraftWriter::class)->publish(new DraftAuthor($this->user(), 'Ann', DraftProvenance::make('test'), 'Published by a test'), 'translation');
        $this->assertTrue(Entry::find('translation')->published());
    }

    public function test_a_working_copy_of_a_translation_is_published_without_its_own_title(): void
    {
        $this->translation();
        $this->write(['lead' => 'Changed']);

        app(DraftWriter::class)->publish(new DraftAuthor($this->user(), 'Ann', DraftProvenance::make('test'), 'Published by a test'), 'translation');

        $live = Entry::find('translation');
        $this->assertSame('Changed', $live->get('lead'));
        $this->assertFalse($live->hasWorkingCopy());
    }

    public function test_field_conditions_see_the_values_a_translation_inherits(): void
    {
        $this->translation();

        $result = $this->write(['cta' => 'Buy'], dryRun: true);

        $this->assertSame(['cta'], $result['changed_fields']);
        $this->assertSame([], $result['ignored_fields']);
    }

    public function test_published_with_counts_a_value_the_translation_inherits(): void
    {
        config(['core-web.drafts.collections' => ['pages' => ['published_with' => ['intro']]]]);
        $this->translation();
        $this->write(['lead' => 'Changed']);

        app(DraftWriter::class)->publish(new DraftAuthor($this->user(), 'Ann', DraftProvenance::make('test'), 'Published by a test'), 'translation');

        $this->assertFalse(Entry::find('translation')->hasWorkingCopy());
    }

    public function test_a_translation_of_a_translation_inherits_from_the_nearest_value(): void
    {
        $this->translation(['lead' => 'English', 'title' => 'Bandstål EN']);
        Entry::make()->collection('pages')->locale('third')->id('nested')->origin('translation')->slug('bandstal')->data(['lead' => 'Deutsch'])->published(true)->updateLastModified($this->user())->save();

        $inherited = EntryFields::inherited(Entry::find('nested'));
        ksort($inherited);

        $this->assertSame(['intro' => 'Svensk ingress', 'lead' => 'English', 'show_cta' => true, 'title' => 'Bandstål EN'], $inherited);
    }

    public function test_a_value_the_translation_inherits_meets_every_rule(): void
    {
        $blueprint = Blueprint::find('collections.pages.page');
        $contents = $blueprint->contents();
        $contents['tabs']['main']['sections'][0]['fields'][0]['field']['validate'] = ['required', 'max:3'];
        $blueprint->setContents($contents)->save();
        $this->translation();

        try {
            $this->write(['lead' => 'Changed']);
            $this->fail('The origin\'s title over the rule was taken.');
        } catch (ValidationException $e) {
            $this->assertSame(['fields.title'], array_keys($e->errors()));
            $this->assertStringContainsString('greater than 3', $e->errors()['fields.title'][0], 'Refused by the rule, not as missing.');
        }
    }

    public function test_a_roots_null_is_no_value_and_a_translations_null_is_kept(): void
    {
        Entry::find('origin')->set('lead', null)->save();
        $this->translation(['title' => 'Bandstål EN', 'intro' => null]);
        Entry::make()->collection('pages')->locale('third')->id('nested')->origin('translation')->slug('bandstal')->data([])->published(true)->updateLastModified($this->user())->save();

        $inherited = EntryFields::inherited(Entry::find('nested'));

        $this->assertArrayNotHasKey('lead', $inherited);
        $this->assertArrayHasKey('intro', $inherited);
        $this->assertNull($inherited['intro']);
    }

    public function test_a_field_the_translation_holds_empty_stays_empty(): void
    {
        $this->translation(['lead' => 'English', 'intro' => null]);

        $this->write(['lead' => 'Changed', 'intro' => null]);

        $draft = Entry::find('translation')->fromWorkingCopy();
        $this->assertTrue($draft->data()->has('intro'));
        $this->assertNull($draft->value('intro'), 'Cleared in this language, not the origin\'s.');
    }

    public function test_a_required_field_the_translation_holds_empty_is_refused(): void
    {
        $this->translation(['title' => null, 'lead' => 'English']);

        try {
            $this->write(['title' => null, 'lead' => 'Changed']);
            $this->fail('A translation that cleared its required title was drafted.');
        } catch (ValidationException $e) {
            $this->assertSame(['fields.title'], array_keys($e->errors()));
        }
    }

    public function test_an_entry_without_an_origin_still_needs_its_own_title(): void
    {
        Entry::make()->collection('pages')->locale('other')->id('untitled')->slug('untitled')->data(['lead' => 'x'])->published(true)->save();

        try {
            $this->write(['lead' => 'y'], id: 'untitled');
            $this->fail('An entry with no origin and no title was drafted.');
        } catch (ValidationException $e) {
            $this->assertSame(['fields.title'], array_keys($e->errors()));
        }
    }
}
