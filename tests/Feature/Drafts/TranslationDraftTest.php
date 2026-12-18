<?php

namespace Inly\CoreWeb\Tests\Feature\Drafts;

use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Inly\CoreWeb\Drafts\DraftAuthor;
use Inly\CoreWeb\Drafts\DraftBase;
use Inly\CoreWeb\Drafts\DraftProvenance;
use Inly\CoreWeb\Drafts\DraftWriter;
use Inly\CoreWeb\Drafts\StoredValues;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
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

        Collection::make('pages')->sites(['default', 'other'])->revisionsEnabled(true)->routes('{slug}')->save();
        Blueprint::make('page')->setNamespace('collections.pages')->setContents(['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text', 'validate' => ['required']]],
            ['handle' => 'lead', 'field' => ['type' => 'text']],
            ['handle' => 'intro', 'field' => ['type' => 'text']],
        ]])->save();

        Entry::make()->collection('pages')->locale('default')->id('origin')->slug('bandstal')->data(['title' => 'Bandstål', 'lead' => 'Svensk', 'intro' => 'Svensk ingress'])->published(true)->save();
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
