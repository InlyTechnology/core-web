<?php

namespace Inly\CoreWeb\Tests\Feature\ContentSync;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inly\CoreWeb\ContentSync\LocalContent;
use Inly\CoreWeb\ContentSync\RemoteSite;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

/** A content:push of a translation that inherits its origin's title, answered by this app's own sync routes. */
class ContentPushTranslationTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;
    use SyncsContent;

    protected array $features = ['content_sync', 'drafts'];

    private string $scratch;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->scratch = sys_get_temp_dir().'/core-web-push-translation-'.uniqid();
        $this->root = $this->scratch.'/content';
        File::ensureDirectoryExists($this->root);

        config([
            'statamic.system.multisite' => true,
            'core-web.content_sync.tokens.disk' => 'local',
            'core-web.content_sync.remote_url' => 'https://remote.test',
            'core-web.drafts.collections' => ['pages' => []],
            'core-web.drafts.proposals.disk' => 'local',
            'statamic.revisions.enabled' => true,
            'statamic.revisions.path' => $this->scratch.'/revisions',
        ]);
        Blueprint::setDirectory($this->scratch.'/blueprints');

        $this->app->instance(LocalContent::class, new class($this->root, $this->scratch.'/content.lock') extends LocalContent
        {
            public function refreshStache(): void {}
        });

        Collection::make('pages')->sites(['default', 'other'])->revisionsEnabled(true)->routes('{slug}')->save();
        Blueprint::make('page')->setNamespace('collections.pages')->setContents(['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text', 'validate' => ['required']]],
            ['handle' => 'lead', 'field' => ['type' => 'text']],
        ]])->save();

        Entry::make()->collection('pages')->locale('default')->id('home')->slug('home')->data(['title' => 'Hem', 'lead' => 'Svensk'])->published(true)->save();
        Entry::make()->collection('pages')->locale('other')->id('home-other')->origin('home')->slug('home')->data(['lead' => 'English'])->published(true)->save();

        RemoteSite::store('https://remote.test', $this->tokenFor($this->cmsUser('boss@example.com', super: true)), ['name' => 'Boss', 'email' => 'boss@example.com'], now()->addDays(30)->toIso8601String());

        Http::fake(function (Request $request) {
            $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];

            if ($request->hasHeader('Authorization')) {
                $server['HTTP_AUTHORIZATION'] = $request->header('Authorization')[0];
            }

            $response = $this->call($request->method(), $request->url(), [], [], [], $server, $request->body());

            return Http::response($response->getContent(), $response->getStatusCode(), $response->headers->all());
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);
        RemoteSite::forget();

        parent::tearDown();
    }

    public function test_a_translation_that_inherits_its_title_is_pushed_and_keeps_inheriting_it(): void
    {
        $this->artisan('content:pull', ['--no-interaction' => true])->assertSuccessful();
        $file = $this->root.'/collections/pages/other/home.md';
        $this->assertStringNotContainsString('title:', file_get_contents($file));
        file_put_contents($file, str_replace('lead: English', 'lead: Changed', file_get_contents($file)));

        $this->artisan('content:push', ['--no-interaction' => true])->expectsOutputToContain('working_copy')->assertSuccessful();

        $draft = Entry::find('home-other')->fromWorkingCopy();
        $this->assertSame('Changed', $draft->get('lead'));
        $this->assertFalse($draft->data()->has('title'));
        $this->assertSame('Hem', $draft->value('title'));
    }
}
