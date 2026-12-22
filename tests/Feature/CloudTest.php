<?php

namespace Inly\CoreWeb\Tests\Feature;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\QueueRoutes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Inly\CoreWeb\Cloud\CloudDefaults;
use Inly\CoreWeb\Cloud\ImportContentCommand;
use Inly\CoreWeb\CoreWebServiceProvider;
use Inly\CoreWeb\Seo\Seo;
use Inly\CoreWeb\StaticCaching\StaticCacheDefaults;
use Inly\CoreWeb\Tests\TestCase;
use LogicException;
use Redis;
use ReflectionClass;
use Statamic\Contracts\Globals\GlobalVariablesRepository as GlobalVariablesRepositoryContract;
use Statamic\Eloquent\Commands\ImportGlobals;
use Statamic\Eloquent\Entries\UuidEntryModel;
use Statamic\Eloquent\Globals\GlobalVariablesRepository;
use Statamic\Eloquent\Globals\VariablesModel;
use Statamic\Eloquent\Jobs\UpdateCollectionEntryOrder;
use Statamic\Eloquent\ServiceProvider as EloquentDriver;
use Statamic\Events\UserDeleted;
use Statamic\Facades\Search;
use Statamic\Facades\Stache;
use Statamic\Facades\User;
use Statamic\Search\InsertMultipleJob;
use Statamic\Search\Null\NullIndex;
use Statamic\Search\UpdateItemIndexes;
use Statamic\Statamic;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Throwable;

class CloudTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected array $features = ['cloud'];

    /** @var array<string, string|false> env values a test changed, as they were before */
    private array $originalEnv = [];

    private ?string $globalsDirectory = null;

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            $this->setEnv($key, $value === false ? null : $value);
        }

        if ($this->globalsDirectory !== null) {
            File::deleteDirectory($this->globalsDirectory);
        }

        parent::tearDown();
    }

    /** In an app the config is loaded before providers register, where a test's defineEnvironment comes after. */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('core-web.features.cloud', true);
        $app['config']->set('core-web.cloud.detected', true);
        // As a site's published config/statamic/eloquent-driver.php names its models.
        $app['config']->set('statamic.eloquent-driver.entries', ['driver' => 'file', 'model' => UuidEntryModel::class]);
    }

    private function setEnv(string $key, ?string $value): void
    {
        $this->originalEnv[$key] ??= getenv($key);

        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    public function test_on_cloud_what_outlives_a_deploy_is_in_the_database(): void
    {
        // phpunit.xml sets SESSION_DRIVER, and Statamic's AddonTestCase puts users on the file repository after providers register.
        $this->setEnv('SESSION_DRIVER', null);
        CloudDefaults::apply($this->app);

        $this->assertSame('eloquent', config('statamic.eloquent-driver.entries.driver'));
        $this->assertSame('eloquent', config('statamic.eloquent-driver.collection_trees.driver'));
        $this->assertSame('eloquent', config('statamic.eloquent-driver.assets.driver'));
        $this->assertSame('eloquent', config('statamic.users.repository'));
        $this->assertSame('database', config('session.driver'));
        $this->assertSame('database', config('core-web.snapshots.store_driver'));
        $this->assertSame('database', config('core-web.content_sync.tokens.driver'));
        $this->assertFalse(config('statamic.git.enabled'));
        $this->assertTrue(config('statamic.revisions.enabled'));
        $this->assertTrue(config('statamic.editions.pro'));
        $this->assertFalse(config('statamic.stache.watcher'));
        $this->assertSame('file', config('statamic.stache.cache_store'));
        $this->assertSame('file', config('cache.stores.outpost.driver'), 'the build runs artisan before the cache table exists');
        $this->assertTrue(CloudDefaults::contentInDatabase());
    }

    public function test_a_file_static_cache_store_gives_way_to_the_shared_default(): void
    {
        config(['cache.stores.static_cache' => ['driver' => 'file', 'path' => '/tmp/static']]);
        CloudDefaults::apply($this->app);

        $this->assertNull(config('cache.stores.static_cache'));
        $this->assertNotNull(config('cache.stores.file'), 'only the static cache store goes');

        config(['cache.stores.static_cache' => ['driver' => 'redis']]);
        CloudDefaults::apply($this->app);

        $this->assertSame('redis', config('cache.stores.static_cache.driver'), 'a shared store the site chose is kept');
    }

    public function test_a_built_site_keeps_its_static_cache_on_the_database_store_per_build(): void
    {
        $this->setEnv('CACHE_STORE', 'database');
        $manifest = public_path('core-web-test-build/manifest.json');
        @mkdir(dirname($manifest), 0777, true);
        file_put_contents($manifest, '{}');

        try {
            config(['cache.stores.static_cache' => ['driver' => 'file', 'path' => '/tmp/static']]);
            CloudDefaults::apply($this->app);
            $first = config('cache.stores.static_cache');

            $this->assertSame('database', $first['driver']);
            $this->assertStringContainsString('static_', $first['prefix']);

            file_put_contents($manifest, '{"app.css":{}}');
            clearstatcache();
            CloudDefaults::apply($this->app);

            $this->assertNotSame($first['prefix'], config('cache.stores.static_cache.prefix'), 'a new build starts an empty static cache');
        } finally {
            @unlink($manifest);
            @rmdir(dirname($manifest));
        }
    }

    /** Runs $test with a build's Vite manifest in public/, as a deployed site has. */
    private function withBuild(Closure $test): void
    {
        $manifest = public_path('core-web-test-build/manifest.json');
        @mkdir(dirname($manifest), 0777, true);
        file_put_contents($manifest, '{}');

        try {
            $test();
        } finally {
            @unlink($manifest);
            @rmdir(dirname($manifest));
        }
    }

    /** A Cloud cache cluster: CACHE_STORE=redis on the cache connection. */
    private function onRedis(int $port = 6379): void
    {
        $this->setEnv('CACHE_STORE', 'redis');
        config([
            'database.redis.client' => 'phpredis',
            'database.redis.cache' => ['host' => '127.0.0.1', 'port' => $port, 'database' => 1, 'options' => ['prefix' => 'app_']],
            'database.redis.default' => ['host' => '127.0.0.1', 'port' => $port, 'database' => 0],
            'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache', 'lock_connection' => 'default'],
            'cache.stores.static_cache' => ['driver' => 'file', 'path' => '/tmp/static'],
        ]);
    }

    public function test_on_redis_the_static_cache_compresses_through_a_copy_of_the_cache_connection(): void
    {
        $this->onRedis();

        $this->withBuild(function (): void {
            CloudDefaults::apply($this->app);
            $store = config('cache.stores.static_cache');
            $connection = config('database.redis.'.CloudDefaults::STATIC_CACHE_CONNECTION);

            $this->assertSame('redis', $store['driver']);
            $this->assertSame(CloudDefaults::STATIC_CACHE_CONNECTION, $store['connection']);
            $this->assertSame('default', $store['lock_connection'], 'locks stay on a plain connection');
            $this->assertStringContainsString('static_', $store['prefix']);
            $this->assertSame(1, $connection['database']);
            $this->assertSame('app_', $connection['options']['prefix'], 'the cache connection\'s own options are kept');
            $this->assertSame(Redis::COMPRESSION_ZSTD, $connection['options']['compression']);
            $this->assertArrayNotHasKey('compression', config('database.redis.cache.options'), 'the cache itself is not compressed');

            CloudDefaults::apply($this->app);
            $this->assertSame($store, config('cache.stores.static_cache'), 'applying again changes nothing');
        });
    }

    public function test_on_redis_the_static_cache_can_have_a_database_of_its_own(): void
    {
        $this->onRedis();
        $this->setEnv('CORE_STATIC_CACHE_REDIS_DB', '2');

        $this->withBuild(function (): void {
            CloudDefaults::apply($this->app);

            $this->assertSame('2', config('database.redis.'.CloudDefaults::STATIC_CACHE_CONNECTION.'.database'));
        });
    }

    public function test_the_static_cache_database_wins_over_the_connection_url(): void
    {
        $this->onRedis();
        config(['database.redis.cache.url' => 'tcp://user:secret@cache.internal:6380/1']);
        $this->setEnv('CORE_STATIC_CACHE_REDIS_DB', '2');

        $this->withBuild(function (): void {
            CloudDefaults::apply($this->app);
            $connection = config('database.redis.'.CloudDefaults::STATIC_CACHE_CONNECTION);

            $this->assertSame('2', $connection['database']);
            $this->assertArrayNotHasKey('url', $connection);
            $this->assertSame('cache.internal', $connection['host']);
            $this->assertSame('secret', $connection['password']);
        });
    }

    public function test_an_empty_static_cache_database_keeps_the_cache_connection_database(): void
    {
        $this->onRedis();
        $this->setEnv('CORE_STATIC_CACHE_REDIS_DB', '');

        $this->withBuild(function (): void {
            CloudDefaults::apply($this->app);

            $this->assertSame(1, config('database.redis.'.CloudDefaults::STATIC_CACHE_CONNECTION.'.database'));
        });
    }

    public function test_with_predis_the_pages_sit_in_the_redis_default_store(): void
    {
        $this->onRedis();
        config(['database.redis.client' => 'predis']);

        $this->withBuild(function (): void {
            CloudDefaults::apply($this->app);

            $this->assertNull(config('cache.stores.static_cache'));
        });
    }

    public function test_a_compressed_page_round_trips_through_redis_and_the_cache_stays_plain(): void
    {
        $redis = new Redis;

        try {
            $redis->connect('127.0.0.1', 6390, 0.2);
        } catch (Throwable) {
            $this->markTestSkipped('No Redis on 127.0.0.1:6390.');
        }

        $redis->flushAll();
        $this->onRedis(6390);

        $this->withBuild(function () use ($redis): void {
            CloudDefaults::apply($this->app);
            $this->app->forgetInstance('redis');
            Cache::forgetDriver(['static_cache', 'redis']);

            $html = str_repeat('<li><a class="inline-flex items-center gap-2 rounded-full px-3">Bilar</a></li>', 4000);
            Cache::store('static_cache')->forever('responses:page', $html);
            Cache::store('redis')->forever('hits', 1);
            Cache::store('redis')->increment('hits');

            $this->assertSame($html, Cache::store('static_cache')->get('responses:page'));
            $this->assertSame(2, (int) Cache::store('redis')->get('hits'), 'counters on the cache still INCRBY');

            $redis->select(1);
            $stored = collect($redis->keys('*'))->first(fn (string $key): bool => str_contains($key, 'responses:page'));
            $this->assertLessThan(strlen($html) / 10, $redis->strlen($stored), 'the page is stored compressed');

            $lock = Cache::store('static_cache')->lock('urls', 10);
            $this->assertTrue($lock->get());
            $this->assertTrue($lock->release(), 'a lock taken through the static cache releases');
        });
    }

    public function test_livewire_uploads_wait_in_the_private_bucket(): void
    {
        $private = ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'bucket' => 'fls-private', 'endpoint' => 'https://abc.r2.cloudflarestorage.com'];
        config(['filesystems.disks.private' => $private, 'livewire.temporary_file_upload.disk' => null]);

        CloudDefaults::keepUploadsInPrivateBucket($this->app['config']);

        $this->assertSame(CloudDefaults::UPLOADS_DISK, config('livewire.temporary_file_upload.disk'));
        $this->assertSame(CloudDefaults::UPLOADS_DRIVER, config('filesystems.disks.'.CloudDefaults::UPLOADS_DISK.'.driver'), 'an `s3` driver makes Livewire upload one file at a time');
        $this->assertSame('fls-private', config('filesystems.disks.'.CloudDefaults::UPLOADS_DISK.'.bucket'));
        // The package has no S3 client installed, so the driver is checked as registered rather than built.
        $this->assertArrayHasKey(CloudDefaults::UPLOADS_DRIVER, (fn () => $this->customCreators)->call(app('filesystem')));
    }

    public function test_livewire_uploads_keep_a_disk_the_site_chose_or_wait_without_a_private_bucket(): void
    {
        config(['filesystems.disks.private' => ['driver' => 's3', 'bucket' => 'fls-private'], 'livewire.temporary_file_upload.disk' => 'own']);
        CloudDefaults::keepUploadsInPrivateBucket($this->app['config']);
        $this->assertSame('own', config('livewire.temporary_file_upload.disk'));

        config(['filesystems.disks.private' => null, 'livewire.temporary_file_upload.disk' => null]);
        CloudDefaults::keepUploadsInPrivateBucket($this->app['config']);
        $this->assertNull(config('livewire.temporary_file_upload.disk'));
    }

    public function test_draft_proposals_are_kept_in_the_private_bucket(): void
    {
        config(['filesystems.disks.private' => ['driver' => 's3', 'bucket' => 'fls-private'], 'core-web.drafts.proposals.disk' => null]);

        CloudDefaults::keepProposalsInPrivateBucket($this->app['config']);

        $this->assertSame('private', config('core-web.drafts.proposals.disk'));
    }

    public function test_draft_proposals_keep_a_disk_the_site_chose_or_stay_put_without_a_private_bucket(): void
    {
        config(['filesystems.disks.private' => ['driver' => 's3', 'bucket' => 'fls-private'], 'core-web.drafts.proposals.disk' => 'own']);
        CloudDefaults::keepProposalsInPrivateBucket($this->app['config']);
        $this->assertSame('own', config('core-web.drafts.proposals.disk'));

        config(['filesystems.disks.private' => ['driver' => 'local', 'root' => '/tmp'], 'core-web.drafts.proposals.disk' => null]);
        CloudDefaults::keepProposalsInPrivateBucket($this->app['config']);
        $this->assertNull(config('core-web.drafts.proposals.disk'), 'a local disk does not outlive a deploy');

        config(['filesystems.disks.private' => null]);
        CloudDefaults::keepProposalsInPrivateBucket($this->app['config']);
        $this->assertNull(config('core-web.drafts.proposals.disk'));
    }

    public function test_a_solo_site_has_revisions_off_with_pro(): void
    {
        $this->setEnv('STATAMIC_PRO_ENABLED', 'false');
        CloudDefaults::apply($this->app);

        $this->assertFalse(config('statamic.editions.pro'));
        $this->assertFalse(config('statamic.revisions.enabled'));

        $this->setEnv('STATAMIC_REVISIONS_ENABLED', 'true');
        CloudDefaults::apply($this->app);

        $this->assertTrue(config('statamic.revisions.enabled'), 'an env that names revisions keeps its value');
    }

    public function test_a_config_cached_on_cloud_keeps_the_values_resolved_when_it_was_cached(): void
    {
        $this->setEnv('STATAMIC_PRO_ENABLED', 'false');
        CloudDefaults::apply($this->app);

        // A request reads the cached config without .env, so the env var is gone.
        $this->setEnv('STATAMIC_PRO_ENABLED', null);
        $this->app->instance('config_loaded_from_cache', true);

        CloudDefaults::apply($this->app);

        $this->assertFalse(config('statamic.editions.pro'));
        $this->assertFalse(config('statamic.revisions.enabled'));
    }

    public function test_a_config_cached_elsewhere_reads_the_env_again(): void
    {
        config(['statamic.editions.pro' => false, 'core-web.cloud.resolved' => null]);
        $this->app->instance('config_loaded_from_cache', true);

        CloudDefaults::apply($this->app);

        $this->assertTrue(config('statamic.editions.pro'));
    }

    public function test_glide_caches_kept_in_one_container_are_turned_off(): void
    {
        foreach (['hybrid', true] as $mode) {
            config(['statamic.assets.image_manipulation.cache' => $mode]);

            CloudDefaults::apply($this->app);

            $this->assertFalse(config('statamic.assets.image_manipulation.cache'), 'a rendition in one container\'s public/img is missing on the next');
            $this->assertFalse(config('statamic.assets.image_manipulation.generate_presets_on_upload'));
        }
    }

    public function test_a_glide_cache_on_a_disk_of_its_own_is_kept(): void
    {
        config(['statamic.assets.image_manipulation.cache' => 'glide']);

        CloudDefaults::apply($this->app);

        $this->assertSame('glide', config('statamic.assets.image_manipulation.cache'));
    }

    public function test_a_local_search_index_is_built_in_the_request_that_reads_it(): void
    {
        $this->setEnv('STATAMIC_SEARCH_QUEUE_CONNECTION', null);
        config(['queue.default' => 'database', 'statamic.search.queue_connection' => null, 'statamic.search.indexes' => ['default' => ['driver' => 'local']]]);

        CloudDefaults::apply($this->app);

        $this->assertSame('sync', config('statamic.search.queue_connection'));
        $this->assertSame('sync', (new InsertMultipleJob('default', null, collect()))->connection, 'the connection Statamic queues each build on');

        config(['statamic.search.queue_connection' => null, 'statamic.search.indexes' => ['products' => ['driver' => 'algolia']]]);
        CloudDefaults::apply($this->app);

        $this->assertSame('sync', config('statamic.search.queue_connection'), 'Statamic adds a local cp index when the config names none');
    }

    public function test_search_builds_keep_their_queue_with_only_remote_indexes_or_one_the_site_chose(): void
    {
        $this->setEnv('STATAMIC_SEARCH_QUEUE_CONNECTION', null);
        config(['statamic.search.queue_connection' => null, 'statamic.search.indexes' => ['products' => ['driver' => 'algolia'], 'cp' => ['driver' => 'null']]]);
        CloudDefaults::apply($this->app);

        $this->assertNull(config('statamic.search.queue_connection'));

        config(['statamic.search.queue_connection' => 'redis', 'statamic.search.indexes' => ['default' => ['driver' => 'local']]]);
        CloudDefaults::apply($this->app);

        $this->assertSame('redis', config('statamic.search.queue_connection'));

        // Read by Statamic's own config when the site did not publish it, which merges after core-web registers.
        $this->setEnv('STATAMIC_SEARCH_QUEUE_CONNECTION', 'database');
        config(['statamic.search.queue_connection' => null]);
        CloudDefaults::apply($this->app);

        $this->assertNull(config('statamic.search.queue_connection'));
    }

    public function test_pages_are_rendered_again_on_the_low_queue(): void
    {
        $this->assertSame('low', config('statamic.static_caching.warm_queue'), 'set when the app registers');

        $this->setEnv('STATAMIC_STATIC_WARM_QUEUE', null);
        config(['statamic.static_caching.warm_queue' => null]);
        CloudDefaults::apply($this->app);

        $this->assertSame('low', config('statamic.static_caching.warm_queue'));
        $this->assertSame('low', StaticCacheDefaults::warmQueue($this->app['config']), 'the queue core-web:doctor names');
    }

    public function test_a_warm_queue_the_env_or_the_site_names_is_kept(): void
    {
        config(['statamic.static_caching.warm_queue' => 'renders']);
        CloudDefaults::apply($this->app);

        $this->assertSame('renders', config('statamic.static_caching.warm_queue'));

        // Read by the site's config/statamic/static_caching.php, loaded before core-web registers; an empty value is the connection's default queue.
        $this->setEnv('STATAMIC_STATIC_WARM_QUEUE', '');
        config(['statamic.static_caching.warm_queue' => '']);
        CloudDefaults::apply($this->app);

        $this->assertSame('', config('statamic.static_caching.warm_queue'));
    }

    public function test_the_warm_queue_is_left_alone_off_cloud(): void
    {
        $this->setEnv('STATAMIC_STATIC_WARM_QUEUE', null);
        config(['core-web.cloud.detected' => false, 'statamic.static_caching.warm_queue' => null]);
        CloudDefaults::apply($this->app);

        $this->assertNull(config('statamic.static_caching.warm_queue'));
    }

    public function test_on_laravel_13_a_save_updates_the_index_of_the_container_it_is_made_on(): void
    {
        if (! class_exists(QueueRoutes::class)) {
            $this->markTestSkipped('Queue routes arrived in Laravel 13.');
        }

        // The app booted with Statamic's own local default index, which routed saves already.
        $this->app->instance('queue.routes', new QueueRoutes);
        $this->setEnv('STATAMIC_SEARCH_QUEUE_CONNECTION', null);
        config(['queue.default' => 'database', 'statamic.search.queue_connection' => 'redis', 'statamic.search.indexes' => ['default' => ['driver' => 'local']]]);
        CloudDefaults::apply($this->app);

        $this->assertNull(app('queue.routes')->getConnection(new UpdateItemIndexes), 'a connection the site chose keeps its queue');

        config(['statamic.search.queue_connection' => null]);
        CloudDefaults::apply($this->app);

        // Pushed to the database queue it would fail here: the test database has no jobs table.
        event(new UserDeleted(User::make()->email('editor@example.com')));
        $this->assertSame('sync', app('queue.routes')->getConnection(new UpdateItemIndexes));
    }

    public function test_on_cloud_the_deploy_builds_only_the_indexes_that_outlive_the_container(): void
    {
        Search::extend('remote', fn ($app, array $config, string $name, ?string $locale) => new NullIndex($name, $config, $locale));
        config([
            'statamic.eloquent-driver.entries.driver' => 'eloquent',
            'statamic.users.repository' => 'eloquent',
            'statamic.search.indexes' => ['default' => ['driver' => 'local'], 'products' => ['driver' => 'remote']],
        ]);

        $this->assertSame(0, Artisan::call('core-web:deploy'));
        $output = Artisan::output();

        $this->assertStringContainsString('Index products updated', $output);
        $this->assertStringNotContainsString('Index default updated', $output);
        $this->assertStringContainsString('builds its own on its first search', $output);

        config(['statamic.search.indexes' => ['default' => ['driver' => 'local']]]);
        $this->assertSame(0, Artisan::call('core-web:deploy'));

        $this->assertStringNotContainsString('statamic:search:update', Artisan::output());
    }

    public function test_definitions_stay_files_from_git(): void
    {
        $this->assertNotSame('eloquent', config('statamic.eloquent-driver.collections.driver'));
        $this->assertNotSame('eloquent', config('statamic.eloquent-driver.blueprints.driver'));
    }

    public function test_a_value_the_environment_sets_wins(): void
    {
        $this->setEnv('CACHE_STORE', 'redis');
        config(['cache.default' => 'redis']);

        CloudDefaults::apply($this->app);

        $this->assertSame('redis', config('cache.default'));
    }

    public function test_the_env_vars_value_is_used_where_the_published_config_hardcodes_the_key(): void
    {
        $this->setEnv('STATAMIC_USERS_REPOSITORY', 'eloquent');
        config(['statamic.users.repository' => 'file']);

        CloudDefaults::apply($this->app);

        $this->assertSame('eloquent', config('statamic.users.repository'));
    }

    public function test_import_refuses_without_the_drivers_tables(): void
    {
        $this->artisan('content:import')
            ->expectsOutputToContain('Missing tables: entries')
            ->assertFailed();
    }

    public function test_import_names_the_uuid_and_jsonb_columns_the_stock_migrations_make(): void
    {
        $postgres = fn (string $table): array => match ($table) {
            'entries' => [['name' => 'id', 'type_name' => 'uuid'], ['name' => 'origin_id', 'type_name' => 'uuid'], ['name' => 'slug', 'type_name' => 'varchar'], ['name' => 'data', 'type_name' => 'jsonb']],
            'trees' => [['name' => 'tree', 'type_name' => 'json'], ['name' => 'settings', 'type_name' => 'JSONB']],
            'revisions' => [['name' => 'key', 'type_name' => 'uuid']],
            default => [['name' => 'data', 'type_name' => 'json']],
        };

        $this->assertSame(['entries.id (uuid)', 'entries.origin_id (uuid)', 'entries.data (jsonb)', 'trees.settings (jsonb)'], ImportContentCommand::wrongColumns($postgres));
    }

    public function test_core_webs_copies_of_the_drivers_migrations_cover_every_content_table_without_uuid_or_jsonb(): void
    {
        $files = ServiceProvider::pathsToPublish(CoreWebServiceProvider::class, 'core-web-cloud-migrations');
        $source = implode("\n", array_map('file_get_contents', array_keys($files)));

        $this->assertNotEmpty($files);
        $this->assertDoesNotMatchRegularExpression('/->(uuid|jsonb)\(/', $source);

        foreach (['entries', 'trees', 'global_set_variables', 'taxonomy_terms', 'assets_meta', 'form_submissions', 'revisions', 'tokens'] as $table) {
            $this->assertStringContainsString("prefix('{$table}')", $source);
        }

        foreach ($files as $from => $to) {
            $this->assertSame(basename($from), basename($to), 'published under the driver\'s own name');
        }
    }

    public function test_core_webs_copies_differ_from_the_drivers_only_in_ids_and_json(): void
    {
        $driver = dirname((new ReflectionClass(EloquentDriver::class))->getFileName(), 2).'/database/migrations';

        foreach (array_keys(ServiceProvider::pathsToPublish(CoreWebServiceProvider::class, 'core-web-cloud-migrations')) as $file) {
            $name = basename($file);
            $original = file_exists("{$driver}/{$name}") ? "{$driver}/{$name}" : "{$driver}/entries/{$name}";
            $expected = str_replace(['->jsonb(', "->uuid('id')", "->uuid('origin_id')"], ['->json(', "->string('id')", "->string('origin_id')"], file_get_contents($original));

            $this->assertSame($expected, preg_replace('/^ *\/\/.*\n/m', '', file_get_contents($file)), $name);
        }
    }

    public function test_import_refuses_before_writing_when_an_entry_id_is_not_a_string(): void
    {
        config(['statamic.eloquent-driver.entries.driver' => 'eloquent']);
        $schema = Schema::getFacadeRoot();

        foreach (['entries', 'trees', 'global_set_variables', 'taxonomy_terms', 'assets_meta', 'form_submissions', 'revisions', 'tokens'] as $table) {
            $schema->create($table, function (Blueprint $blueprint) use ($table): void {
                $table === 'entries' ? $blueprint->id() : $blueprint->string('id');
                $blueprint->json('data')->nullable();
            });
        }

        $this->artisan('content:import')
            ->expectsOutputToContain('entries.id (integer)')
            ->assertFailed();
    }

    public function test_off_cloud_nothing_changes(): void
    {
        config(['core-web.cloud.detected' => false, 'session.driver' => 'file']);

        CloudDefaults::apply($this->app);

        $this->assertSame('file', config('session.driver'));
    }

    public function test_cloud_is_what_laravel_cloud_says(): void
    {
        config(['core-web.cloud.detected' => null]);
        $this->assertFalse(CloudDefaults::onCloud());

        $_SERVER['LARAVEL_CLOUD'] = '1';

        try {
            $this->assertTrue(CloudDefaults::onCloud());
        } finally {
            unset($_SERVER['LARAVEL_CLOUD']);
        }
    }

    public function test_without_the_drivers_config_the_content_drivers_are_left_alone(): void
    {
        config(['statamic.eloquent-driver' => [], 'statamic.users.repository' => 'file']);

        CloudDefaults::apply($this->app);

        $this->assertNull(config('statamic.eloquent-driver.entries.driver'));
        $this->assertFalse(CloudDefaults::contentInDatabase());
    }

    public function test_a_driver_registered_first_is_refused(): void
    {
        // Marked loaded rather than registered: a real register leaves Statamic boot callbacks behind for later tests.
        (fn () => $this->loadedProviders[EloquentDriver::class] = true)->call($this->app);

        $this->expectException(LogicException::class);

        CloudDefaults::apply($this->app);
    }

    public function test_deploy_refuses_on_cloud_with_content_on_the_disk(): void
    {
        config(['statamic.eloquent-driver.entries.driver' => 'file']);

        $this->artisan('core-web:deploy')->assertFailed();
    }

    public function test_deploy_runs_the_steps_and_the_sites_own(): void
    {
        config(['core-web.cloud.detected' => false, 'core-web.cloud.deploy' => ['env'], 'statamic.static_caching.strategy' => 'half']);

        Artisan::call('core-web:deploy');
        $output = Artisan::output();

        foreach (['migrate', 'statamic:stache:refresh', 'statamic:static:clear', 'statamic:search:update', 'env'] as $step) {
            $this->assertStringContainsString($step, $output);
        }

        $this->assertStringNotContainsString('core:warm', $output, 'only with the snapshots feature');
    }

    public function test_deploy_without_a_static_cache_skips_clearing_it(): void
    {
        config(['core-web.cloud.detected' => false, 'statamic.static_caching.strategy' => null]);

        $this->assertSame(0, Artisan::call('core-web:deploy'));
        $this->assertStringNotContainsString('statamic:static:clear', Artisan::output());
    }

    public function test_import_refuses_while_entries_read_content_files(): void
    {
        config(['statamic.eloquent-driver.entries.driver' => 'file']);

        $this->artisan('content:import')->assertFailed();
    }

    public function test_import_takes_users_files_only_into_an_empty_eloquent_users_table(): void
    {
        $directory = sys_get_temp_dir().'/core-web-users-'.uniqid();
        mkdir($directory);
        config(['statamic.stache.stores.users.directory' => $directory, 'statamic.users.repository' => 'eloquent']);
        Schema::create('users', function (Blueprint $blueprint): void {
            $blueprint->uuid('id');
            $blueprint->string('email');
        });
        $command = app(ImportContentCommand::class);

        try {
            $this->assertSame('', $command->usersSkipReason(), 'a site with no users/ files has nothing to import');

            file_put_contents($directory.'/editor@example.com.yaml', "name: Editor\n");
            $this->assertNull($command->usersSkipReason());

            Schema::getConnection()->table('users')->insert(['id' => 'a', 'email' => 'sso@example.com']);
            $this->assertStringContainsString('already holds accounts', $command->usersSkipReason());

            Schema::getConnection()->table('users')->delete();
            config(['core-web.features.cms_sign_in' => true]);
            $this->assertStringContainsString('Core sign-in is on', $command->usersSkipReason());

            config(['statamic.users.repository' => 'file']);
            $this->assertSame('', $command->usersSkipReason(), 'file users stay files');
        } finally {
            array_map('unlink', glob($directory.'/*'));
            rmdir($directory);
        }
    }

    public function test_the_first_boot_commands_of_a_feature_that_is_off_succeed_and_say_so(): void
    {
        $this->artisan('content:check')->expectsOutputToContain('checks feature is off')->assertSuccessful();
        $this->artisan('media:sync push --force --no-interaction')->expectsOutputToContain('media feature is off')->assertSuccessful();
        $this->artisan('media:check')->expectsOutputToContain('media feature is off')->assertSuccessful();
    }

    public function test_entry_order_refuses_an_unknown_collection(): void
    {
        $this->artisan('core-web:entry-order', ['collection' => 'nope'])->assertFailed();
    }

    public function test_the_trees_import_leaves_entry_order_to_core_web(): void
    {
        $this->assertInstanceOf(NullQueue::class, Queue::connection('null'));
        Queue::fake();
        config(['queue.default' => 'database']);
        Artisan::command('core-web-test:order', function (): void {
            dispatch(new UpdateCollectionEntryOrder('home'))->onConnection(config('statamic.eloquent-driver.collections.update_entry_order_connection'));
        });

        $this->artisan('core-web:import-step', ['line' => 'core-web-test:order'])->assertSuccessful();

        Queue::assertPushed(UpdateCollectionEntryOrder::class, fn (UpdateCollectionEntryOrder $job): bool => $job->connection === 'null');
    }

    public function test_asset_meta_refuses_an_unknown_container(): void
    {
        $this->artisan('core-web:asset-meta', ['container' => 'nope'])->assertFailed();
    }

    public function test_an_import_step_runs_its_command_without_queueing_or_indexing(): void
    {
        config(['queue.default' => 'database', 'statamic.search.indexes' => ['default' => ['driver' => 'local', 'searchables' => 'all']]]);
        config(['statamic.search.queue_connection' => 'database', 'statamic.eloquent-driver.collections.update_entry_parent_connection' => 'database']);
        $seen = [];
        Artisan::command('core-web-test:probe {--flag}', function () use (&$seen) {
            $seen = [
                config('queue.default'),
                config('statamic.search.queue_connection'),
                config('statamic.eloquent-driver.collections.update_entry_order_connection'),
                config('statamic.eloquent-driver.collections.update_entry_parent_connection'),
                config('statamic.search.indexes'),
                $this->option('flag'),
            ];
        });

        $this->artisan('core-web:import-step', ['line' => 'core-web-test:probe --flag --no-interaction'])->assertSuccessful();
        $this->assertSame(['sync', 'sync', 'null', 'sync', ['cp' => ['driver' => 'null']], true], $seen);

        config(['statamic.search.indexes' => ['default' => ['driver' => 'local']]]);
        $this->artisan('core-web:import-step', ['line' => 'core-web-test:probe', '--with-search' => true])->assertSuccessful();
        $this->assertSame('sync', $seen[0]);
        $this->assertSame(['default' => ['driver' => 'local']], $seen[4]);
        $this->assertFalse($seen[5]);
    }

    public function test_an_import_step_passes_on_the_exit_code(): void
    {
        Artisan::command('core-web-test:fail', fn () => 3);

        $this->artisan('core-web:import-step', ['line' => 'core-web-test:fail'])->assertExitCode(3);
    }

    public function test_every_import_step_goes_through_import_step(): void
    {
        $process = ImportContentCommand::stepProcess(['statamic:eloquent:import-entries']);

        $this->assertSame(['core-web:import-step', 'statamic:eloquent:import-entries --no-interaction', '--no-interaction'], array_slice($process, 4));
        $this->assertContains('--with-search', ImportContentCommand::stepProcess(['statamic:search:update', '--all'], search: true));
        $this->assertSame("core-web:entry-order 'a b' --no-interaction", ImportContentCommand::stepProcess(['core-web:entry-order', 'a b'])[5]);
    }

    public function test_an_import_step_runs_with_the_imports_memory_limit(): void
    {
        $limit = ini_get('memory_limit');

        try {
            ini_set('memory_limit', '1G');

            $this->assertSame([PHP_BINARY, '-d', 'memory_limit=1G', base_path('artisan')], array_slice(ImportContentCommand::stepProcess(['statamic:eloquent:import-entries']), 0, 4));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    public function test_a_step_that_runs_out_of_memory_fails_and_says_how_to_give_it_more(): void
    {
        $this->createContentTables();

        // The entry import writes rows one by one, so it can die with some of them in.
        Process::fake(function () {
            Schema::getConnection()->table('entries')->insert(['id' => 'home']);

            return Process::result(errorOutput: 'PHP Fatal error:  Allowed memory size of 268435456 bytes exhausted', exitCode: 255);
        });

        $limit = ini_get('memory_limit');

        try {
            ini_set('memory_limit', '256M');

            $this->artisan('content:import')
                ->expectsOutputToContain('FAIL')
                ->expectsOutputToContain('statamic:eloquent:import-entries exited with code 255.')
                ->expectsOutputToContain('php -d memory_limit=1G artisan')
                ->expectsOutputToContain('`php artisan content:import --fresh --force`')
                ->doesntExpectOutputToContain('DONE')
                ->assertFailed();
        } finally {
            ini_set('memory_limit', $limit);
        }

        Process::assertRanTimes(fn ($process): bool => true, 1);
    }

    public function test_the_memory_advice_names_a_limit_above_the_one_that_ran_out(): void
    {
        $this->createContentTables();
        Process::fake(['*' => Process::result(errorOutput: 'PHP Fatal error:  Allowed memory size of 1073741824 bytes exhausted', exitCode: 255)]);
        $limit = ini_get('memory_limit');

        try {
            ini_set('memory_limit', '1G');

            $this->artisan('content:import')->expectsOutputToContain('php -d memory_limit=2G artisan')->assertFailed();
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    public function test_a_step_that_leaves_no_entries_table_names_both_reruns(): void
    {
        $this->createContentTables();
        Process::fake(function () {
            Schema::getConnection()->getSchemaBuilder()->drop('entries');

            return Process::result(errorOutput: 'SQLSTATE[42P01]: Undefined table', exitCode: 1);
        });

        $this->artisan('content:import')
            ->expectsOutputToContain('To run it again: `php artisan content:import`, with `--fresh --force` if it says the database already holds entries.')
            ->assertFailed();
    }

    public function test_a_step_that_fails_otherwise_names_the_plain_rerun_and_no_memory_advice(): void
    {
        $this->createContentTables();
        Process::fake(['*' => Process::result(errorOutput: 'SQLSTATE[23505]: Unique violation', exitCode: 1)]);

        $this->artisan('content:import')
            ->expectsOutputToContain('FAIL')
            ->expectsOutputToContain('No entries were written. To run it again: `php artisan content:import`.')
            ->doesntExpectOutputToContain('memory_limit')
            ->doesntExpectOutputToContain('--fresh --force')
            ->assertFailed();
    }

    public function test_a_step_that_runs_out_of_time_says_so(): void
    {
        $this->createContentTables();
        Process::fake(function () {
            throw new ProcessTimedOutException(new SymfonyTimeoutException(new SymfonyProcess(['true']), SymfonyTimeoutException::TYPE_GENERAL), Process::result(exitCode: -1));
        });

        $this->artisan('content:import')
            ->expectsOutputToContain('FAIL')
            ->expectsOutputToContain('statamic:eloquent:import-entries ran out of time after 10 minutes.')
            ->doesntExpectOutputToContain('exited with code')
            ->assertFailed();
    }

    private function createContentTables(): void
    {
        config(['statamic.eloquent-driver.entries.driver' => 'eloquent']);

        foreach (['entries', 'trees', 'global_set_variables', 'taxonomy_terms', 'assets_meta', 'form_submissions', 'revisions', 'tokens'] as $table) {
            Schema::create($table, function (Blueprint $blueprint): void {
                $blueprint->string('id')->nullable();
                $blueprint->string('handle')->nullable();
                $blueprint->string('locale')->nullable();
            });
        }
    }

    /** content/globals as a site has it, one value per site, plus values the import passes over: a site and a set that are gone. */
    private function writeGlobals(): void
    {
        $directory = $this->globalsDirectory = sys_get_temp_dir().'/core-web-globals-'.uniqid();

        foreach (['seo.yaml' => 'title: SEO', 'default/seo.yaml' => 'tracker_type: gtag', 'other/seo.yaml' => 'tracker_type: gtm', 'gone/seo.yaml' => 'a: b', 'default/gone.yaml' => 'a: b'] as $file => $yaml) {
            File::ensureDirectoryExists(dirname("{$directory}/{$file}"));
            file_put_contents("{$directory}/{$file}", $yaml."\n");
        }

        // The feature puts the Stache on the file store, where one run's paths would reach the next.
        config(['statamic.stache.cache_store' => 'array']);
        Stache::store('globals')->directory($directory);
        Stache::store('global-variables')->directory($directory);
    }

    public function test_the_globals_import_reads_content_after_boot_read_the_empty_database(): void
    {
        $this->writeGlobals();
        (include __DIR__.'/../../database/cloud-migrations/2024_03_07_100000_create_global_variables_table.php')->up();
        $this->app->bind('statamic.eloquent.global_set_variables.model', fn (): string => VariablesModel::class);
        Statamic::repository(GlobalVariablesRepositoryContract::class, GlobalVariablesRepository::class);
        Artisan::registerCommand($this->app->make(ImportGlobals::class));

        $this->assertFalse(Seo::hasTracker(), 'the read of the empty database that boot does on a cold cache');

        $this->artisan('core-web:import-step', ['line' => 'statamic:eloquent:import-globals --only-global-variables --force'])->assertSuccessful();

        $rows = VariablesModel::all()->mapWithKeys(fn (VariablesModel $row): array => [$row->handle.'.'.$row->locale => $row->data])->sortKeys()->all();
        $this->assertSame(['seo.default' => ['tracker_type' => 'gtag'], 'seo.other' => ['tracker_type' => 'gtm']], $rows);
    }

    public function test_an_import_that_leaves_globals_out_fails_and_names_them(): void
    {
        $this->createContentTables();
        $this->writeGlobals();
        Process::fake(function ($process) {
            if (str_contains(implode(' ', $process->command), 'import-globals')) {
                Schema::getConnection()->table('global_set_variables')->insert(['handle' => 'seo', 'locale' => 'default']);
            }

            return Process::result();
        });

        $this->artisan('content:import')
            ->expectsOutputToContain('FAIL')
            // One expectation: on Laravel 12 a line of output meets only one.
            ->expectsOutputToContain('1 of the 2 global values in content/globals did not reach the database: seo (other). The site would run without them. If their files are newer than the Stache\'s cache, clear it before the next run: `php artisan cache:clear array`.')
            ->expectsOutputToContain('To run it again')
            ->assertFailed();

        Process::assertNotRan(fn ($process): bool => str_contains(implode(' ', $process->command), 'import-taxonomies'));
    }

    public function test_an_import_with_every_global_in_goes_on_to_the_end(): void
    {
        $this->createContentTables();
        $this->writeGlobals();
        Process::fake(function ($process) {
            if (str_contains(implode(' ', $process->command), 'import-globals')) {
                Schema::getConnection()->table('global_set_variables')->insert([['handle' => 'seo', 'locale' => 'default'], ['handle' => 'seo', 'locale' => 'other']]);
            }

            return Process::result();
        });

        $this->artisan('content:import')->doesntExpectOutputToContain('FAIL')->assertSuccessful();

        Process::assertRan(fn ($process): bool => str_contains(implode(' ', $process->command), 'import-forms'));
    }

    public function test_only_indexes_that_outlive_the_container_are_rebuilt_after_an_import(): void
    {
        config(['statamic.search.indexes' => [
            'default' => ['driver' => 'local'],
            'products' => ['driver' => 'algolia'],
            'off' => ['driver' => 'null'],
            'implicit' => [],
        ]]);

        $this->assertSame(['products'], ImportContentCommand::lastingSearchIndexes());
    }
}
