<?php

namespace Inly\CoreWeb\Tests\Feature\ContentSync;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint as Table;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inly\CoreWeb\StaffSignIn\StaffAccounts;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Auth\Eloquent\User as EloquentUser;
use Statamic\Auth\Eloquent\UserRepository;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Eloquent\Revisions\RevisionModel;
use Statamic\Eloquent\ServiceProvider;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Facades\YAML;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

/** Staff accounts and drafts kept in the database, as on Laravel Cloud. */
class StaffDraftsDatabaseTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;
    use SyncsContent;

    protected array $features = ['content_sync', 'drafts', 'staff_sign_in'];

    private const ANNA = ['sub' => 'staff:01anna', 'email' => 'anna@inly.se', 'name' => 'Anna Inly'];

    private const BO = ['sub' => 'staff:02bo', 'email' => 'bo@inly.se', 'name' => 'Bo Inly'];

    private string $scratch;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), ServiceProvider::class];
    }

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('statamic.eloquent-driver.revisions', ['driver' => 'eloquent', 'model' => RevisionModel::class]);
    }

    /** After Statamic's own test case, which puts users in files. */
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('statamic.users.repository', 'eloquent');
        $app['config']->set('auth.providers.users', ['driver' => 'statamic', 'model' => UuidUser::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createUsers(fn (Table $table) => $table->uuid('id')->primary());
        (require __DIR__.'/../../../database/cloud-migrations/2024_03_07_100000_create_revisions_table.php')->up();

        Storage::fake('local');
        $this->scratch = sys_get_temp_dir().'/core-web-staff-drafts-database-'.uniqid();
        config([
            'core-web.content_sync.tokens.disk' => 'local',
            'core-web.drafts.collections' => ['pages' => []],
            'statamic.revisions.enabled' => true,
        ]);
        Site::setSites(['default' => ['name' => 'Default', 'url' => 'http://default.test/', 'locale' => 'sv_SE']]);
        Blueprint::setDirectory($this->scratch.'/blueprints');
        Collection::make('pages')->sites(['default'])->revisionsEnabled(true)->save();
        Blueprint::make('page')->setNamespace('collections.pages')->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]])->save();
        Entry::make()->id('about')->collection('pages')->locale('default')->slug('about')->data(['title' => 'About'])->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);

        parent::tearDown();
    }

    private function createUsers(callable $id): void
    {
        foreach (['role_user', 'group_user'] as $pivot) {
            Schema::dropIfExists($pivot);
            Schema::create($pivot, function (Table $table) use ($pivot): void {
                $table->string('user_id');
                $table->string($pivot === 'role_user' ? 'role_id' : 'group_id');
            });
        }

        Schema::dropIfExists('users');
        Schema::create('users', function (Table $table) use ($id): void {
            $id($table);
            $table->string('email');
            $table->string('name')->nullable();
            $table->string('password')->nullable();
            $table->boolean('super')->default(false);
            $table->string(StaffAccounts::MARKER)->nullable();
            $table->unsignedBigInteger(StaffAccounts::SIGNED_IN_AT)->nullable();
            $table->timestamps();
        });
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

    private function push(UserContract $user, string $title, ?string $draft, array $options = []): TestResponse
    {
        return $this->withToken($this->tokenFor($user))->postJson('/!/core-web/sync/push', [
            'items' => [array_filter(['path' => 'collections/pages/about.md', 'contents' => "---\n".YAML::dump(['id' => 'about', 'title' => $title])."---\n", 'draft' => $draft])],
            ...$options,
        ])->assertOk();
    }

    public function test_the_same_person_still_holds_their_draft_after_their_account_was_deleted_and_made_again(): void
    {
        $this->assertInstanceOf(EloquentUser::class, $this->signIn(self::ANNA));
        $anna = $this->signIn(self::ANNA)->id();
        $this->assertTrue(Str::isUuid($anna));
        $draft = $this->push(User::find($anna), 'About us', null, ['force' => true])->assertJsonPath('results.0.status', 'working_copy')->json('results.0.draft');

        $this->pruneAfterADay();
        $this->assertNull(User::find($anna));

        $this->assertSame($anna, $this->signIn(self::ANNA)->id());
        $this->push(User::find($anna), 'About all of us', $draft)->assertJsonPath('results.0.status', 'working_copy');
    }

    public function test_a_draft_a_push_left_is_taken_over_when_asked(): void
    {
        $draft = $this->push($this->signIn(self::ANNA), 'About us', null, ['force' => true])->json('results.0.draft');
        $this->pruneAfterADay();
        $bo = $this->signIn(self::BO);

        $this->push($bo, 'Mine', $draft)->assertJsonPath('results.0.error', 'held')
            ->assertJsonPath('results.0.message', fn (string $message) => str_contains($message, '--take-over'));
        $this->push($bo, 'Mine', $draft, ['take_over' => true])->assertJsonPath('results.0.took_over', 'anna@inly.se');
        $this->assertSame($bo->id(), Entry::find('about')->workingCopy()->user()->id());
    }

    public function test_a_table_that_numbers_its_users_keeps_doing_so(): void
    {
        $this->createUsers(fn (Table $table) => $table->id());
        User::swap(new UserRepository([...config('statamic.users'), 'model' => AuthUser::class]));

        $this->assertSame(1, $this->signIn(self::ANNA)->id());
    }

    public function test_a_uuid_in_a_second_column_is_not_taken_for_the_id(): void
    {
        $this->createUsers(function (Table $table): void {
            $table->id();
            $table->uuid('uuid');
        });
        User::swap(new UserRepository([...config('statamic.users'), 'model' => SecondUuidUser::class]));

        $this->assertSame(1, $this->signIn(self::ANNA)->id());
    }

    public function test_a_table_of_ulids_keeps_giving_ulids(): void
    {
        $this->createUsers(fn (Table $table) => $table->ulid('id')->primary());
        User::swap(new UserRepository([...config('statamic.users'), 'model' => UlidUser::class]));

        $this->assertTrue(Str::isUlid($this->signIn(self::ANNA)->id()));
    }
}

class UlidUser extends AuthUser
{
    use HasUlids;

    protected $table = 'users';

    protected $guarded = [];
}

class SecondUuidUser extends AuthUser
{
    use HasUuids;

    protected $table = 'users';

    protected $guarded = [];

    public function uniqueIds(): array
    {
        return ['uuid'];
    }
}

class UuidUser extends AuthUser
{
    use HasUuids;

    protected $table = 'users';

    protected $guarded = [];
}
