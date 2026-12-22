<?php

namespace Inly\CoreWeb;

use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inly\CoreWeb\Buttons\Button;
use Inly\CoreWeb\Buttons\CoreLinkType;
use Inly\CoreWeb\Buttons\MigrateButtonsCommand;
use Inly\CoreWeb\Buttons\SnapshotPagesDictionary;
use Inly\CoreWeb\Chat\ChatController;
use Inly\CoreWeb\Chat\ChatSession;
use Inly\CoreWeb\Checks\ContentCheckCommand;
use Inly\CoreWeb\Checks\ContentChecks;
use Inly\CoreWeb\Client\CoreClient;
use Inly\CoreWeb\Client\SiteCore;
use Inly\CoreWeb\Cloud\AssetMetaCommand;
use Inly\CoreWeb\Cloud\CloudDefaults;
use Inly\CoreWeb\Cloud\DeployCommand;
use Inly\CoreWeb\Cloud\EntryOrderCommand;
use Inly\CoreWeb\Cloud\FeatureOffCommand;
use Inly\CoreWeb\Cloud\ImportContentCommand;
use Inly\CoreWeb\Cloud\ImportStepCommand;
use Inly\CoreWeb\Cloud\ScheduledEntriesCommand;
use Inly\CoreWeb\CmsSignIn\ReconcileCmsUsersCommand;
use Inly\CoreWeb\CmsSignIn\RedirectCpLoginToCore;
use Inly\CoreWeb\CmsSignIn\SignOutFromCore;
use Inly\CoreWeb\CmsSignIn\SsoUserProvider;
use Inly\CoreWeb\Consent\Consent;
use Inly\CoreWeb\Consent\ConsentUtilityController;
use Inly\CoreWeb\Consent\PruneConsentsCommand;
use Inly\CoreWeb\Consent\ShowConsentCommand;
use Inly\CoreWeb\Content\ContentPings;
use Inly\CoreWeb\Content\CoreEnvelope;
use Inly\CoreWeb\Content\CoreSigningKeys;
use Inly\CoreWeb\Content\CoreUsers;
use Inly\CoreWeb\Content\Feed\FeedCollections;
use Inly\CoreWeb\Content\Feed\PageStatus;
use Inly\CoreWeb\Content\Feed\PingPageJob;
use Inly\CoreWeb\Content\Feed\StatamicPageStatus;
use Inly\CoreWeb\Content\VerifyCoreEnvelope;
use Inly\CoreWeb\ContentSync\AuthenticateSyncToken;
use Inly\CoreWeb\ContentSync\ContentLoginCommand;
use Inly\CoreWeb\ContentSync\ContentLogoutCommand;
use Inly\CoreWeb\ContentSync\ContentPullCommand;
use Inly\CoreWeb\ContentSync\ContentPushCommand;
use Inly\CoreWeb\ContentSync\ContentStatusCommand;
use Inly\CoreWeb\ContentSync\DeviceAuthorizations;
use Inly\CoreWeb\ContentSync\GuardSyncRequests;
use Inly\CoreWeb\ContentSync\LocalContent;
use Inly\CoreWeb\ContentSync\MediaPushCommand;
use Inly\CoreWeb\ContentSync\SyncLimits;
use Inly\CoreWeb\ContentSync\SyncTokens;
use Inly\CoreWeb\ControlPanel\CoreNavLink;
use Inly\CoreWeb\Drafts\ContentSchema;
use Inly\CoreWeb\Drafts\DraftBase;
use Inly\CoreWeb\Drafts\DraftValueNormaliser;
use Inly\CoreWeb\Drafts\FieldsHash;
use Inly\CoreWeb\Drafts\KeepDraftProvenance;
use Inly\CoreWeb\Drafts\StatamicContentSchema;
use Inly\CoreWeb\Drafts\StoredValues;
use Inly\CoreWeb\Favicons\CpFavicon;
use Inly\CoreWeb\Forms\CoreForms;
use Inly\CoreWeb\Hosts\RedirectHostVariants;
use Inly\CoreWeb\Live\CoreLive;
use Inly\CoreWeb\Mail\FormDebuggingController;
use Inly\CoreWeb\Mail\MailSender;
use Inly\CoreWeb\Mail\TestSenderEmail;
use Inly\CoreWeb\Media\CheckMediaCommand;
use Inly\CoreWeb\Media\CpThumbnailController;
use Inly\CoreWeb\Media\CpThumbnails;
use Inly\CoreWeb\Media\MediaDisks;
use Inly\CoreWeb\Media\MissingAltText;
use Inly\CoreWeb\Media\SyncMediaCommand;
use Inly\CoreWeb\Media\UrlScheme;
use Inly\CoreWeb\Preview\KeepPreviewsOutOfCaches;
use Inly\CoreWeb\Preview\Preview;
use Inly\CoreWeb\Preview\PreviewContext;
use Inly\CoreWeb\Proposals\Proposals;
use Inly\CoreWeb\Proposals\ProposalStore;
use Inly\CoreWeb\Seo\NotFoundPage;
use Inly\CoreWeb\Seo\RedirectMissingPages;
use Inly\CoreWeb\Seo\Seo;
use Inly\CoreWeb\Seo\Sitemaps;
use Inly\CoreWeb\Sitemaps\SnapshotSitemaps;
use Inly\CoreWeb\Sitemaps\SnapshotSitemapsTag;
use Inly\CoreWeb\Snapshots\PullSnapshotsCommand;
use Inly\CoreWeb\Snapshots\SnapshotRegistry;
use Inly\CoreWeb\Snapshots\SnapshotStore;
use Inly\CoreWeb\Snapshots\UncacheableWhileDegraded;
use Inly\CoreWeb\Snapshots\WarmSnapshotsCommand;
use Inly\CoreWeb\StaffSignIn\EndStaffSessions;
use Inly\CoreWeb\StaffSignIn\PasskeyForSweptAccount;
use Inly\CoreWeb\StaffSignIn\PruneStaffAccountsCommand;
use Inly\CoreWeb\StaffSignIn\StaffShortcut;
use Inly\CoreWeb\StaffSignIn\StaffSignInController;
use Inly\CoreWeb\StaticCaching\DefaultStrategy;
use Inly\CoreWeb\StaticCaching\GuardedApplicationCacher;
use Inly\CoreWeb\StaticCaching\SiteScopedInvalidator;
use Inly\CoreWeb\StaticCaching\StaticCacheDefaults;
use Inly\CoreWeb\StaticCaching\TrackingQueryStrings;
use Inly\CoreWeb\Support\ClientAddress;
use Inly\CoreWeb\Support\DoctorCommand;
use Inly\CoreWeb\Widgets\ConsentStatsWidget;
use Inly\CoreWeb\Widgets\ContentChecksWidget;
use Inly\CoreWeb\Widgets\CoreSnapshotWidget;
use Inly\CoreWeb\Widgets\DraftsWidget;
use Inly\CoreWeb\Widgets\MissingAltTextWidget;
use InvalidArgumentException;
use LogicException;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Events\AssetDeleted;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetSaved;
use Statamic\Events\AssetUploaded;
use Statamic\Events\BlueprintDeleted;
use Statamic\Events\BlueprintReset;
use Statamic\Events\BlueprintSaved;
use Statamic\Events\CollectionDeleted;
use Statamic\Events\CollectionSaved;
use Statamic\Events\CollectionTreeSaved;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntryScheduleReached;
use Statamic\Events\FieldsetDeleted;
use Statamic\Events\FieldsetReset;
use Statamic\Events\FieldsetSaved;
use Statamic\Events\GlobalSetDeleted;
use Statamic\Events\GlobalVariablesSaved;
use Statamic\Events\ImpersonationEnded;
use Statamic\Events\LocalizedTermDeleted;
use Statamic\Events\LocalizedTermSaved;
use Statamic\Events\RevisionDeleted;
use Statamic\Events\RevisionSaved;
use Statamic\Events\RevisionSaving;
use Statamic\Events\StacheCleared;
use Statamic\Events\StaticCacheCleared;
use Statamic\Events\TaxonomyDeleted;
use Statamic\Events\TaxonomySaved;
use Statamic\Events\TermDeleted;
use Statamic\Events\TermSaved;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Entry;
use Statamic\Facades\Fieldset;
use Statamic\Facades\Permission;
use Statamic\Facades\User;
use Statamic\Facades\Utility;
use Statamic\Fields\FieldsetRepository;
use Statamic\Http\Controllers\CP\Assets\ThumbnailController;
use Statamic\Statamic;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\StaticCacheManager;
use Throwable;

/**
 * Dormant until a site switches a feature on (core-web.features): with every
 * switch off it adds no route, schedule, middleware, command, tag or cache
 * store, only the `core-web.envelope` alias a site's own routes may name.
 * Ungated, it turns static caching on (`half`) outside local and tests
 * (DefaultStrategy), with the middleware that keeps previews out of that
 * cache, and keeps ad parameters out of the cache's keys.
 * The `snapshots` feature is the snapshot pipeline with its pings and
 * sitemaps; an app registers its snapshots by extending the registry:
 * `$this->app->extend(SnapshotRegistry::class, fn ($r) => $r->register(...))`.
 * The `chat` feature relays a site's visitors to Core's chat agents. The
 * `content` feature opens the envelopes Core seals with its own key for the
 * site's content endpoints, and pings Core when a page changes. The `live`
 * feature opens the site's named live reads of Core to its pages' scripts.
 * The `drafts` feature writes drafts of the site's entries for the sources
 * that make them (Core AI, a push), each binding how its values arrive
 * (DraftValueNormaliser) and how an update names its base (DraftBase),
 * and stages changes to content without revisions as proposals an editor
 * applies in the CP. The `checks` feature finds what is wrong in the
 * site's content (`content:check`, nightly, a dashboard widget).
 * The `forms` feature keeps the Core forms the site renders itself.
 * The `cp_link` feature links the control panel to Core under Dashboard.
 * The `cms_sign_in` feature signs the control panel in from Core alone.
 * The `content_sync` feature lets a local checkout pull the live site's
 * content as the developer's CMS user.
 * The `media` feature renders images and videos through the CDN and defines
 * the asset disks on the bucket.
 * The `cloud` feature runs the site on Laravel Cloud, its content in the
 * database, with `content:import` and `core-web:deploy`.
 * The `consent` feature is the site's own cookie banner and consent log.
 * The `seo` feature is the page head (`<x-core-web::seo.head>`), robots.txt,
 * the sitemaps, the editors' redirects and the page-not-found entry.
 * The `buttons` feature is the button fieldset as the site configures it,
 * with Button::resolve() turning one into what the site's button draws.
 */
class CoreWebServiceProvider extends ServiceProvider
{
    /** @var array<string, mixed>|null */
    private ?array $packageDefaults = null;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/core-web.php', 'core-web');

        // Now, not on booting: the eloquent driver picks its repositories in its own register(), which runs after this one.
        if (self::enabled('cloud')) {
            CloudDefaults::apply($this->app);

            $this->callAfterResolving('filesystem', fn (FilesystemManager $manager) => $manager->extend(
                CloudDefaults::UPLOADS_DRIVER,
                fn ($app, array $config) => $manager->createS3Driver($config),
            ));
        }

        // Statamic's `half` cacher, unless the site turns the guard off: docs/static-cache.md#pages-cached-while-a-clear-runs.
        $this->callAfterResolving(StaticCacheManager::class, fn (StaticCacheManager $manager) => $manager->extend(
            'application',
            fn ($app, array $config) => config('core-web.static_cache.guard', true) !== false
                ? new GuardedApplicationCacher($manager->cacheStore(), $config)
                : $manager->createApplicationDriver($config),
        ));

        // Before any provider boots, once the app's config (and a test's environment) is in place; at once when registered late.
        $merge = function (): void {
            SiteCore::apply($this->app);

            // Before Statamic boots, which subscribes its invalidation only when a strategy is set: registered late, it would cache pages no save flushes.
            if (! $this->app->isBooted()) {
                DefaultStrategy::apply($this->app);
            }

            StaticCacheDefaults::applyRecache($this->app);

            if (self::enabled('cloud') && CloudDefaults::onCloud()) {
                CloudDefaults::keepUploadsInPrivateBucket($this->app['config']);
                CloudDefaults::keepProposalsInPrivateBucket($this->app['config']);
                CloudDefaults::keepCheckFindingsInPrivateBucket($this->app['config']);
            }

            MailSender::apply($this->app);
            TestSenderEmail::apply($this->app);

            TrackingQueryStrings::apply($this->app['config']);

            if (self::enabled('snapshots')) {
                $this->mergeSnapshotStore();
            }

            // A cached config already holds the defaults merges below, since config:cache boots the providers that make them.
            $merged = $this->app->configurationIsCached();

            if (self::enabled('cms_sign_in')) {
                if (! $merged) {
                    $this->mergeCmsSignInDefaults();
                }

                $this->mergeSsoUserProvider();
            }

            if (! $merged && self::enabled('staff_sign_in')) {
                config(['core-web.staff_sign_in' => array_replace($this->packageDefaults()['staff_sign_in'], (array) config('core-web.staff_sign_in'))]);
            }

            if (! $merged && self::enabled('consent')) {
                $this->mergeGroupDefaults('consent', ['vendors', 'sites']);
            }

            if (! $merged && self::enabled('seo')) {
                $this->mergeGroupDefaults('seo', []);
                $this->mergeSocialDefaults();
            }

            // A site that sets only `disk` or `schedule` keeps the checks that run and the SEO fields they read.
            if (! $merged && self::enabled('checks')) {
                $this->mergeGroupDefaults('checks', ['checks', 'collections']);
            }

            if (! $merged && self::enabled('favicons')) {
                $this->mergeGroupDefaults('favicons', []);
            }

            if (! $merged && self::enabled('buttons')) {
                $this->mergeGroupDefaults('buttons', ['variants', 'link_types', 'core_links']);
            }

            // A site that sets only `redirect_variants` keeps the other keys' defaults.
            if (! $merged) {
                $this->mergeGroupDefaults('hosts', ['except']);
            }

            if (! $merged && self::enabled('search')) {
                $this->mergeGroupDefaults('search', ['objects']);
            }

            if (self::enabled('media')) {
                if (! $merged) {
                    $this->mergeMediaDefaults();
                }

                // A local disk left in a cached config was the build's choice.
                if (! $merged && self::enabled('cloud') && CloudDefaults::onCloud()) {
                    CloudDefaults::moveLocalDisksToBucket($this->app['config']);
                }

                MediaDisks::define($this->app);
            }
        };
        $this->app->isBooted() ? $merge() : $this->app->booting($merge);

        // Statamic reads the invalidator's class each time it makes one, so set after boot it still applies.
        $this->app->booted(fn () => StaticCacheDefaults::scopeInvalidation($this->app));

        $this->app->singleton(SnapshotRegistry::class);

        // Scoped: a read is kept for the rest of the request or job.
        $this->app->scoped(SnapshotStore::class, fn ($app) => new SnapshotStore(SnapshotStore::repository(), $app['log']));
        $this->app->scoped(SnapshotSitemaps::class);
        $this->app->scoped(PreviewContext::class);

        // Not scoped: built from config each time, so configured() answers from the configuration of the moment.
        $this->app->bind(CoreClient::class, fn () => CoreClient::fromConfig());
        $this->app->bind(CoreSigningKeys::class, fn () => CoreSigningKeys::fromConfig());
        $this->app->bind(CoreEnvelope::class, fn () => CoreEnvelope::fromConfig());
        $this->app->bind(ContentPings::class, fn () => ContentPings::fromConfig());
        $this->app->bindIf(PageStatus::class, StatamicPageStatus::class);

        $this->app->bindIf(DraftValueNormaliser::class, StoredValues::class);
        $this->app->bind(ProposalStore::class, fn () => ProposalStore::fromConfig());
        $this->app->bind(ContentChecks::class, fn () => ContentChecks::fromConfig());
        $this->app->bindIf(CoreUsers::class);
        $this->app->bindIf(DraftBase::class, FieldsHash::class);
        $this->app->bindIf(ContentSchema::class, StatamicContentSchema::class);
        $this->app->bind(SyncTokens::class, fn () => SyncTokens::fromConfig());
        $this->app->bind(DeviceAuthorizations::class, fn () => DeviceAuthorizations::fromConfig());
        $this->app->bindIf(LocalContent::class, fn () => LocalContent::fromApp());

        $this->app->bind(SiteScopedInvalidator::class, fn ($app) => new SiteScopedInvalidator(
            $app[Cacher::class],
            $app['config']['statamic.static_caching.invalidation.rules'],
        ));
    }

    /**
     * The package's own config file, read once: each group merge below starts from it.
     *
     * @return array<string, mixed>
     */
    private function packageDefaults(): array
    {
        return $this->packageDefaults ??= require __DIR__.'/../config/core-web.php';
    }

    /**
     * The package's media defaults under a site's `media` block, one group deep: a site that sets only its bucket
     * keeps the key and secret from env, the CDN and the layer. `disks` is the site's own list, taken whole.
     */
    private function mergeMediaDefaults(): void
    {
        $defaults = (array) $this->packageDefaults()['media'];
        $media = (array) config('core-web.media');

        foreach ($defaults as $group => $default) {
            if ($group !== 'disks' && is_array($default) && is_array($media[$group] ?? null)) {
                $media[$group] = array_replace($default, $media[$group]);
            }
        }

        config(['core-web.media' => array_replace($defaults, $media)]);
    }

    /**
     * The package's defaults under a site's top-level block, one group deep, so a block naming only some keys keeps
     * the rest. The keys in $whole are the site's own lists, taken whole.
     *
     * @param  list<string>  $whole
     */
    private function mergeGroupDefaults(string $key, array $whole): void
    {
        $defaults = (array) $this->packageDefaults()[$key];
        $site = (array) config("core-web.{$key}");

        foreach ($defaults as $group => $default) {
            if (! in_array($group, $whole, true) && is_array($default) && is_array($site[$group] ?? null)) {
                $site[$group] = array_replace($default, $site[$group]);
            }
        }

        config(["core-web.{$key}" => array_replace($defaults, $site)]);
    }

    /** The social card's `hero` and `image` keep their other defaults when a site sets only one key; a null hero is off. */
    private function mergeSocialDefaults(): void
    {
        $defaults = (array) $this->packageDefaults()['seo']['social'];
        $social = (array) config('core-web.seo.social');

        foreach (['hero', 'image'] as $group) {
            if (is_array($social[$group] ?? null)) {
                $social[$group] = array_replace($defaults[$group], $social[$group]);
            }
        }

        config(['core-web.seo.social' => $social]);
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/core-web.php' => config_path('core-web.php')], 'core-web-config');
        $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'core-web-migrations');
        // Its own tag: re-publishing the combined one copies an already published migration again under today's date.
        $this->publishesMigrations([__DIR__.'/../database/migrations/2026_10_20_000000_create_core_web_sync_tokens_table.php' => database_path('migrations/2026_10_20_000000_create_core_web_sync_tokens_table.php')], 'core-web-sync-tokens-migration');
        $this->publishesMigrations(collect(['2026_10_23_000000_create_core_web_consents_table.php', '2026_10_27_000000_add_core_web_consent_snapshots.php'])
            ->mapWithKeys(fn (string $file): array => [__DIR__.'/../database/migrations/'.$file => database_path('migrations/'.$file)])
            ->all(), 'core-web-consent-migration');
        // A site that published the consent log before snapshots publishes only this one.
        $this->publishesMigrations([__DIR__.'/../database/migrations/2026_10_27_000000_add_core_web_consent_snapshots.php' => database_path('migrations/2026_10_27_000000_add_core_web_consent_snapshots.php')], 'core-web-consent-snapshots-migration');
        // Under the driver's own names, so --force replaces copies the site published from the driver.
        $this->publishes(collect(glob(__DIR__.'/../database/cloud-migrations/*.php'))->mapWithKeys(fn (string $file): array => [$file => database_path('migrations/'.basename($file))])->all(), 'core-web-cloud-migrations');

        if (self::enabled('form_debugging')) {
            $this->bootFormDebugging();
        }

        if (self::enabled('snapshots')) {
            $this->bootSnapshots();
        }

        if (self::enabled('chat')) {
            $this->bootChat();
        }

        if (self::enabled('live')) {
            self::liveReads();
            $this->loadRoutesFrom(__DIR__.'/../routes/live.php');
        }

        if (self::enabled('search')) {
            // The label of a facet's empty count.
            $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        }

        if (self::enabled('drafts')) {
            $this->bootDrafts();
        }

        if (self::enabled('checks')) {
            $this->bootChecks();
        }

        // Printed by the site's templates whether or not the preview is on; they print nothing outside a preview.
        Blade::directive('coreField', fn (string $expression): string => '<?php echo \\Inly\\CoreWeb\\Preview\\PreviewMarkers::field('.$expression.'); ?>');
        Blade::directive('coreBlock', fn (string $expression): string => '<?php echo \\Inly\\CoreWeb\\Preview\\PreviewMarkers::block('.$expression.'); ?>');

        // Ungated: a site's own preview route calls Preview::mark(), and nothing changes for a response it did not mark.
        // The router prepares a route's answer before Statamic's static cache decides on it.
        Event::listen(ResponsePrepared::class, fn (ResponsePrepared $event) => Preview::keepOutOfCaches($event->request, $event->response));

        // A dedicated static cache store is emptied after the cacher's flush, taking its record with it.
        Event::listen(StaticCacheCleared::class, function (): void {
            $cacher = $this->app->make(Cacher::class);

            if ($cacher instanceof GuardedApplicationCacher) {
                $cacher->recordFlush();
            }
        });

        if (filled(config('statamic.static_caching.strategy'))) {
            // A marked route's error page is prepared only after the static cache decided on it, so it is marked inside too.
            Statamic::booted(fn () => $this->app->make(Router::class)->pushMiddlewareToGroup('statamic.web', KeepPreviewsOutOfCaches::class));
        }

        if (self::enabled('preview')) {
            $this->loadTranslationsFrom(__DIR__.'/../lang', 'core-web');
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'core-web');
            $this->loadJsonTranslationsFrom(__DIR__.'/../lang');

            // A site page's frame opens on a link Core asks the content API for.
            if (self::enabled('content')) {
                $this->loadRoutesFrom(__DIR__.'/../routes/page-preview.php');
            }

            // A record's page is read from the snapshot that names its Core object.
            if (self::enabled('snapshots')) {
                $this->loadRoutesFrom(__DIR__.'/../routes/preview.php');
            }
        }

        // Statamic connector API v1.2: Core reads the checks and proposes, where the site speaks the API.
        if (self::enabled('content') && (self::enabled('checks') || self::enabled('drafts') || self::enabled('preview') || config('core-web.content.feed.enabled'))) {
            $this->loadRoutesFrom(__DIR__.'/../routes/content.php');
        }

        if (self::enabled('content') && config('core-web.content.feed.enabled')) {
            $this->bootContentFeed();
        }

        if (self::enabled('forms')) {
            $this->bootForms();
        }

        if (self::enabled('cp_link')) {
            CoreNavLink::register();
        }

        if (self::enabled('cms_sign_in')) {
            $this->bootCmsSignIn();
        }

        if (self::enabled('staff_sign_in')) {
            $this->bootStaffSignIn();
        }

        if (self::enabled('content_sync')) {
            $this->bootContentSync();
        }

        if (self::enabled('media')) {
            $this->app->bind(UrlScheme::class, fn ($app) => $app->make((string) $app['config']->get('core-web.media.cdn.scheme')));
            MediaDisks::registerDriver();
            $this->loadViews();
            $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
            MissingAltTextWidget::register();
            (new CpThumbnails)->register();
            $this->app->bind(ThumbnailController::class, CpThumbnailController::class);
            // Every change to a container's assets can change its count, so the next dashboard visit scans it again.
            Event::listen([AssetSaved::class, AssetDeleted::class, AssetUploaded::class, AssetReuploaded::class], fn ($event) => MissingAltText::forget($event->asset->containerHandle()));
            // Outside resources/views: under the core-web namespace, view:cache would compile them with media off.
            Blade::anonymousComponentPath(__DIR__.'/../resources/components');

            // Asset::url() on a disk reading the live site's pulled index; never on a server.
            if (self::enabled('content_sync') && $this->app->environment(['local', 'testing'])) {
                $this->loadRoutesFrom(__DIR__.'/../routes/media.php');
            }

            if ($this->app->runningInConsole()) {
                $this->commands([SyncMediaCommand::class, CheckMediaCommand::class]);
            }
        }

        if (self::enabled('cloud')) {
            // The passkeys table eloquent users need and a hand-written users migration lacks, run by the site's own `migrate`.
            $this->loadMigrationsFrom(__DIR__.'/../database/cloud-users-migrations');
            $this->commands([ImportContentCommand::class, ImportStepCommand::class, AssetMetaCommand::class, EntryOrderCommand::class, DeployCommand::class, ScheduledEntriesCommand::class]);

            if ($this->app->runningInConsole()) {
                $standIns = array_filter(['media:sync' => 'media', 'media:check' => 'media', 'content:check' => 'checks'], fn (string $feature): bool => ! self::enabled($feature));
                Artisan::starting(function (Artisan $artisan) use ($standIns): void {
                    foreach ($standIns as $name => $feature) {
                        $artisan->add(new FeatureOffCommand($name, $feature));
                    }
                });
            }

            if (self::enabled('media') && CloudDefaults::onCloud() && MediaDisks::defines('favicons')) {
                $this->loadRoutesFrom(__DIR__.'/../routes/cloud-favicons.php');
            }

            // Only where Statamic's own every-minute job is off, which the Cloud defaults do, so an entry is never handled twice.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                // A config published before this key existed has none, so the default lives here too.
                $cron = config('core-web.cloud.scheduled_entries.schedule', '*/15 * * * *');

                if (! config('statamic.system.handle_scheduled_entries') && is_string($cron) && $cron !== '') {
                    $schedule->command('core-web:scheduled-entries')->cron($cron)->withoutOverlapping(10);
                }
            });
        }

        // Registered whatever the features, so a blueprint importing it still opens with consent switched off.
        Fieldset::addNamespace('core-web', __DIR__.'/../resources/fieldsets');

        if (self::enabled('consent')) {
            $this->bootConsent();
        }

        if (self::enabled('seo')) {
            $this->bootSeo();
        }

        if (self::enabled('favicons')) {
            $this->loadViews();
            $this->loadRoutesFrom(__DIR__.'/../routes/favicons.php');

            if (config('core-web.favicons.cp_mark.enabled')) {
                CpFavicon::register();
            }
        }

        if (self::enabled('buttons')) {
            $this->bootButtons();
        }

        if ($this->app->runningInConsole() && collect(array_keys((array) config('core-web.features')))->contains(fn (string $feature): bool => self::enabled($feature))) {
            $this->commands([DoctorCommand::class]);
        }

        // Global and appended: after TrustProxies, so a proxy's forwarded host counts, and before every route's middleware (docs/domains.md#one-host-per-site).
        if (filter_var(config('core-web.hosts.redirect_variants'), FILTER_VALIDATE_BOOLEAN)) {
            $this->app->make(HttpKernel::class)->pushMiddleware(RedirectHostVariants::class);
        }

        // Whatever the switch: a site's own routes name the alias, and an unknown alias fails every request, refusals included.
        $this->app->make(Router::class)->aliasMiddleware(VerifyCoreEnvelope::ALIAS, VerifyCoreEnvelope::class);
    }

    /** Whether the site switched a feature on in core-web.features (true, or a string such as "1" or "true" from env). */
    public static function enabled(string $feature): bool
    {
        return filter_var(config("core-web.features.{$feature}"), FILTER_VALIDATE_BOOLEAN);
    }

    private function bootSnapshots(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/core-web.php');

        // Not console-only: a ping's refresh job calls it from a sync queue inside a web request too.
        $this->commands([WarmSnapshotsCommand::class, PullSnapshotsCommand::class]);

        SnapshotSitemapsTag::register();
        CoreSnapshotWidget::register();
        $this->loadViews();
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');

        if (config('core-web.snapshots.uncacheable_while_degraded', true)) {
            // After Statamic's static cache middleware (Statamic builds the group once the app has booted, then runs
            // these callbacks), so the header is set before it decides, whichever provider boots first.
            Statamic::booted(fn () => $this->app->make(Router::class)->pushMiddlewareToGroup('statamic.web', UncacheableWhileDegraded::class));
        }

        if (is_string($cron = config('core-web.snapshots.warm_schedule')) && $cron !== '') {
            $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('core:warm')
                ->cron($cron)
                ->withoutOverlapping()
                ->runInBackground());
        }
    }

    /** The button fieldset as the site configures it, unless the site keeps its own copy under resources/fieldsets/vendor/core-web. */
    private function bootButtons(): void
    {
        $this->loadViews();

        if (self::enabled('snapshots')) {
            SnapshotPagesDictionary::register();
        }

        $fieldsets = $this->app->make(FieldsetRepository::class);

        // The tracker event field follows the seo global; the fieldset picks it up on the next request.
        Event::listen([GlobalVariablesSaved::class, GlobalSetDeleted::class], fn () => Seo::forgetTracker());

        // After Statamic has booted: the fieldset reads the seo global, and a repository resolved earlier stays without its store.
        Statamic::booted(function () use ($fieldsets): void {
            if (! file_exists($fieldsets->overriddenNamespacedFieldsetPath('core-web::button'))) {
                $fieldsets->find('core-web::button')?->setContents(Button::fieldset());
            }
        });

        CoreLinkType::register();

        $this->commands([MigrateButtonsCommand::class]);
    }

    private function bootDrafts(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'core-web');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'core-web');
        $this->loadRoutesFrom(__DIR__.'/../routes/drafts.php');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        Event::listen(RevisionSaving::class, KeepDraftProvenance::class);
        Event::listen([
            BlueprintSaved::class, BlueprintDeleted::class, BlueprintReset::class,
            FieldsetSaved::class, FieldsetDeleted::class, FieldsetReset::class,
            CollectionSaved::class, CollectionDeleted::class, TaxonomySaved::class, TaxonomyDeleted::class,
            TermSaved::class, TermDeleted::class, LocalizedTermSaved::class, LocalizedTermDeleted::class,
            StacheCleared::class,
        ], fn () => StatamicContentSchema::forgetHash());
        DraftsWidget::register();

        Statamic::pushCpRoutes(fn () => require __DIR__.'/../routes/proposals.php');

        // Only for editors with open proposals they may apply, so the entry stays out of the way until there is one.
        Nav::extend(function ($nav): void {
            $user = User::current();
            $count = $user === null ? 0 : app(Proposals::class)->openCountFor($user);

            if ($count > 0) {
                $nav->content(__('Proposals')." ({$count})")->route('core-web.proposals.index')->icon('git');
            }
        });
    }

    private function bootChecks(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'core-web');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'core-web');
        $this->commands([ContentCheckCommand::class]);
        ContentChecksWidget::register();

        if (is_string($cron = config('core-web.checks.schedule')) && $cron !== '') {
            $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('content:check')
                ->cron($cron)
                ->withoutOverlapping()
                ->runInBackground());
        }
    }

    /** Every save or delete of a served page tells Core, which reads the page back. */
    private function bootContentFeed(): void
    {
        Event::listen([EntrySaved::class, EntryScheduleReached::class], fn (EntrySaved|EntryScheduleReached $event) => $this->pingPage($event->entry, 'saved'));
        Event::listen(EntryDeleted::class, fn (EntryDeleted $event) => $this->pingPage($event->entry, 'deleted'));
        // A working copy changes has_draft and fields without saving the entry.
        Event::listen([RevisionSaved::class, RevisionDeleted::class], function (RevisionSaved|RevisionDeleted $event): void {
            $key = (string) $event->revision->key();

            if (str_starts_with($key, 'collections/') && ($entry = Entry::find(Str::afterLast($key, '/'))) !== null) {
                $this->pingPage($entry, 'saved');
            }
        });
    }

    private function pingPage(EntryContract $entry, string $action): void
    {
        if (! FeedCollections::serves($entry) || ! app(ContentPings::class)->enabled()) {
            return;
        }

        // A ping that cannot be sent never fails the editor's save; the nightly full read catches up.
        try {
            PingPageJob::dispatch((string) $entry->id(), $action)->afterCommit();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function bootContentSync(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'core-web');
        $this->loadViews();
        $this->app->make(Router::class)->aliasMiddleware(AuthenticateSyncToken::ALIAS, AuthenticateSyncToken::class);
        $this->loadRoutesFrom(__DIR__.'/../routes/sync.php');

        // A local checkout's Core forms, through the live site; never on a server.
        if (self::enabled('forms') && $this->app->environment(['local', 'testing'])) {
            $this->loadRoutesFrom(__DIR__.'/../routes/forms-relay.php');
        }
        $this->commands([ContentLoginCommand::class, ContentLogoutCommand::class, ContentPullCommand::class, ContentPushCommand::class, ContentStatusCommand::class, MediaPushCommand::class]);
        SyncLimits::register();

        Permission::extend(fn () => Permission::group('core_web', 'Core Web', function (): void {
            Permission::register(AuthenticateSyncToken::PERMISSION)
                ->label(__('core-web::sync.permission'))
                ->description(__('core-web::sync.permission_description'));
            Permission::register(AuthenticateSyncToken::PUSH_PERMISSION)
                ->label(__('core-web::sync.push_permission'))
                ->description(__('core-web::sync.push_permission_description'));
        }));

        // A site that refuses every sync call has no machines to approve or tokens to list.
        if (! GuardSyncRequests::mayActAsRemote()) {
            return;
        }

        Statamic::pushCpRoutes(fn () => require __DIR__.'/../routes/sync-cp.php');

        if (self::enabled('staff_sign_in')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/sync-sign-in.php');
        }

        Nav::extend(function ($nav): void {
            $user = User::current();

            if ($user !== null && AuthenticateSyncToken::mayPull($user)) {
                $nav->tools(__('core-web::sync.tokens_title'))->route('core-web.sync.tokens')->icon('key');
            }
        });
    }

    private function bootCmsSignIn(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/cms-sign-in.php');
        $this->commands([ReconcileCmsUsersCommand::class]);

        Auth::provider(SsoUserProvider::DRIVER, fn () => new SsoUserProvider);

        $this->app->scoped(SignOutFromCore::class);
        Event::listen(Logout::class, [SignOutFromCore::class, 'remember']);

        RateLimiter::for('core-web.cms-sign-in', fn (Request $request) => Limit::perMinute(max(1, (int) config('core-web.cms_sign_in.rate_limit', 10)))
            ->by(ClientAddress::key($request)));

        // Global, ahead of the session: a signed-in person asking for the login page is sent through Core too.
        $this->app->make(HttpKernel::class)->prependMiddleware(RedirectCpLoginToCore::class);

        if (is_string($cron = config('core-web.cms_sign_in.reconcile_schedule')) && $cron !== '') {
            $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('core:reconcile-cms-users')
                ->cron($cron)
                ->withoutOverlapping());
        }
    }

    private function bootStaffSignIn(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/staff-sign-in.php');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'core-web');
        // The users columns it stores on an account, run by the site's own `migrate`, the deploy's included.
        $this->loadMigrationsFrom(__DIR__.'/../database/staff-sign-in-migrations');
        $this->commands([PruneStaffAccountsCommand::class]);

        RateLimiter::for('core-web.staff-sign-in', fn (Request $request) => Limit::perMinute(max(1, (int) config('core-web.staff_sign_in.rate_limit', 10)))
            ->by(ClientAddress::key($request)));

        // Statamic defines the CP group when it boots; first in it, so a session it ends meets the CP's own sign-in check. In `web` too, for the front end's routes on the same guard.
        Statamic::booted(fn () => $this->app->make(Router::class)
            ->prependMiddlewareToGroup('statamic.cp.authenticated', EndStaffSessions::class)
            ->pushMiddlewareToGroup('web', EndStaffSessions::class)
            ->pushMiddlewareToGroup('web', PasskeyForSweptAccount::class)
            ->pushMiddlewareToGroup('statamic.cp', PasskeyForSweptAccount::class)
            ->pushMiddlewareToGroup('statamic.cp', StaffShortcut::class));
        Event::listen(ImpersonationEnded::class, [EndStaffSessions::class, 'stopped']);
        Statamic::inlineScript(self::staffLoginScript());
        // A plain flag the login page's script looks for; encrypting it only makes every request heavier.
        EncryptCookies::except(StaffSignInController::KNOWN_BROWSER_COOKIE);

        if (is_string($cron = config('core-web.staff_sign_in.prune_schedule')) && $cron !== '') {
            $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('core-web:prune-staff-accounts')
                ->cron($cron)
                ->withoutOverlapping());
        }
    }

    /**
     * The login page's script with what it needs. Statamic prints inline
     * scripts on every CP page, the login page included; the script acts on
     * the login page alone. Paths, not URLs: the CP answers on every
     * hostname of the site.
     */
    private static function staffLoginScript(): string
    {
        $cp = '/'.trim((string) config('statamic.cp.route', 'cp'), '/');
        $config = [
            'url' => '/'.StaffSignInController::startPath(),
            'login' => $cp.'/auth/login',
            'forgot' => $cp.'/auth/password/reset',
            'cookie' => StaffSignInController::KNOWN_BROWSER_COOKIE,
            'domains' => array_values(array_map(fn (string $domain): string => ltrim($domain, '@'), array_filter((array) config('core-web.staff_sign_in.email_domains', []), 'is_string'))),
            'signIn' => __('core-web::staff.sign_in_with_core_cloud'),
            'continue' => __('core-web::staff.continue_with_core_cloud'),
        ];

        return 'window.CoreWebStaffSignIn = '.json_encode($config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR).";\n"
            .file_get_contents(__DIR__.'/../resources/js/staff-sign-in-login.js');
    }

    /**
     * A site's `cms_sign_in` block keeps the package's value for every key it
     * leaves out, one level into `revoke` and `core` too: a block naming only
     * its roles must not lose the reconcile schedule or Core's paths.
     */
    private function mergeCmsSignInDefaults(): void
    {
        $defaults = $this->packageDefaults()['cms_sign_in'];
        $site = (array) config('core-web.cms_sign_in');
        $merged = array_replace($defaults, $site);

        foreach (['revoke', 'core'] as $nested) {
            $merged[$nested] = array_replace($defaults[$nested], (array) ($site[$nested] ?? []));
        }

        config(['core-web.cms_sign_in' => $merged]);
    }

    /**
     * The CP guard's provider admits only the accounts Core provisioned. Any
     * other driver would keep password sign-in open beside SSO, so it fails
     * the boot rather than leave that door quietly unlocked.
     */
    private function mergeSsoUserProvider(): void
    {
        $config = $this->app['config'];
        $guard = (string) $config->get('statamic.users.guards.cp', 'web');
        $provider = (string) $config->get("auth.guards.{$guard}.provider", 'users');
        $driver = $config->get("auth.providers.{$provider}.driver");

        if ($driver === 'statamic') {
            $config->set("auth.providers.{$provider}.driver", SsoUserProvider::DRIVER);

            return;
        }

        if ($driver !== SsoUserProvider::DRIVER) {
            throw new InvalidArgumentException("CMS sign-in needs the CP guard's user provider [{$provider}] on Statamic's driver, not [{$driver}].");
        }
    }

    private function bootChat(): void
    {
        $agents = self::chatAgents();

        $this->loadRoutesFrom(__DIR__.'/../routes/chat.php');
        $this->loadViews();
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');

        // Per session and address, and per address alone: a fresh session per message would otherwise reset the first.
        RateLimiter::for(ChatController::TURN_LIMITER, fn (Request $request) => [
            Limit::perMinute(max(1, (int) config('core-web.chat.turn_rate_limit', 10)))
                ->by('session|'.sha1(($request->hasSession() ? $request->session()->getId() : '').'|'.ClientAddress::key($request))),
            Limit::perMinute(max(1, (int) config('core-web.chat.turn_rate_limit_per_address', 30)))
                ->by('address|'.sha1(ClientAddress::key($request))),
        ]);

        // The front end reads the hint cookie; it says only that a conversation exists, never which.
        EncryptCookies::except(array_map(ChatSession::cookieName(...), $agents));
    }

    private function bootConsent(): void
    {
        $this->loadViews();
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');

        Blade::directive('consentScript', fn (string $categories): string => '<script type="text/plain" data-consent="<?php echo e('.$categories.'); ?>">');
        Blade::directive('endconsentScript', fn (): string => '</script>');

        if (! Consent::logs()) {
            return;
        }

        RateLimiter::for('core-web.consent', fn (Request $request) => Limit::perMinute(max(1, (int) config('core-web.consent.log.rate_limit', 30)))
            ->by('consent|'.sha1(ClientAddress::key($request))));
        $this->loadRoutesFrom(__DIR__.'/../routes/consent.php');
        $this->commands([PruneConsentsCommand::class, ShowConsentCommand::class]);
        ConsentStatsWidget::register();

        Utility::extend(function (): void {
            Utility::register('consent')
                ->view('core-web::utilities.consent', fn (Request $request): array => ConsentUtilityController::data($request))
                ->title(__('Consent log'))
                ->icon('security-lock')
                ->description(__('Find a visitor\'s recorded cookie consent and the banner they chose on, as proof of consent.'))
                ->routes(fn ($router) => $router->get('export', [ConsentUtilityController::class, 'export'])->name('export'));
        });

        if (is_string($cron = config('core-web.consent.log.prune_schedule')) && $cron !== '') {
            $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('consent:prune')
                ->cron($cron)
                ->withoutOverlapping());
        }
    }

    /** Utilities > Form debugging: its table is run by the site's own `migrate`, the deploy's included. */
    private function bootFormDebugging(): void
    {
        $this->loadViews();
        $this->loadMigrationsFrom(__DIR__.'/../database/form-debugging-migrations');

        Utility::extend(function (): void {
            Utility::register('form_debugging')
                ->view('core-web::utilities.form-debugging', fn (Request $request): array => FormDebuggingController::data($request))
                ->title(__('Form debugging'))
                ->icon('mail-check')
                ->description(__('Addresses whose form submissions are mailed back to them alone, for testing forms on the live site.'))
                ->routes(function ($router): void {
                    $router->post('add', [FormDebuggingController::class, 'add'])->name('add');
                    $router->delete('{id}', [FormDebuggingController::class, 'remove'])->whereNumber('id')->name('remove');
                });
        });
    }

    private function bootSeo(): void
    {
        // Peak SEO registers the same routes later in the boot, so its robots.txt and sitemaps would win over these.
        if (class_exists('Studio1902\PeakSeo\ServiceProvider')) {
            throw new LogicException('core-web.features.seo replaces Peak SEO: remove studio1902/statamic-peak-seo (composer remove) before switching it on.');
        }

        $this->loadViews();
        // The skip link's label.
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        $this->loadRoutesFrom(__DIR__.'/../routes/seo.php');

        if (filled(config('core-web.seo.not_found.global'))) {
            NotFoundPage::register();
        }

        RedirectMissingPages::register();

        Event::listen([EntrySaved::class, EntryDeleted::class, TermSaved::class, TermDeleted::class, CollectionSaved::class, CollectionTreeSaved::class, GlobalVariablesSaved::class], fn () => Sitemaps::flush());
    }

    private function bootForms(): void
    {
        if (! self::enabled('snapshots')) {
            throw new LogicException('core-web.features.forms needs core-web.features.snapshots: the forms are a snapshot, refreshed by Core\'s pings.');
        }

        CoreForms::classes();

        $this->loadViews();
        $this->app->extend(SnapshotRegistry::class, fn (SnapshotRegistry $registry) => $registry->register(CoreForms::snapshot(), [CoreForms::PING]));
    }

    private function loadViews(): void
    {
        if (! array_key_exists('core-web', $this->app['view']->getFinder()->getHints())) {
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'core-web');
        }
    }

    /**
     * The agent keys in core-web.chat.agents, each a slug as Core names its agents.
     *
     * @return list<string>
     */
    public static function chatAgents(): array
    {
        $keys = array_map('strval', array_keys((array) config('core-web.chat.agents', [])));

        foreach ($keys as $key) {
            if (preg_match('~^'.ChatController::AGENT_PATTERN.'$~', $key) !== 1) {
                throw new InvalidArgumentException("core-web.chat.agents: [{$key}] is not an agent key; Core's are lowercase slugs (a-z, 0-9, single hyphens).");
            }
        }

        return $keys;
    }

    /**
     * The read names in core-web.live.reads, each a slug, as the relay's URL carries it.
     *
     * @return list<string>
     */
    public static function liveReads(): array
    {
        $names = array_map('strval', array_keys((array) config('core-web.live.reads', [])));

        foreach ($names as $name) {
            if (preg_match('~^'.CoreLive::NAME_PATTERN.'$~', $name) !== 1) {
                throw new InvalidArgumentException("core-web.live.reads: [{$name}] is not a read name; use a lowercase slug (a-z, 0-9, single hyphens).");
            }
        }

        return $names;
    }

    /** The `snapshots` store (a file or a database store, core-web.snapshots.store_driver), unless the app defines a store by that name itself. */
    private function mergeSnapshotStore(): void
    {
        $config = $this->app['config'];

        if ($config->get('core-web.snapshots.store') !== 'snapshots' || $config->has('cache.stores.snapshots')) {
            return;
        }

        $driver = $config->get('core-web.snapshots.store_driver', 'file');

        $config->set('cache.stores.snapshots', match ($driver) {
            'file' => [
                'driver' => 'file',
                'path' => storage_path('framework/snapshots'),
                'lock_path' => storage_path('framework/snapshots'),
            ],
            'database' => [
                'driver' => 'database',
                'connection' => $config->get('core-web.snapshots.database.connection'),
                'table' => $config->get('core-web.snapshots.database.table', 'core_snapshots_cache'),
                'lock_connection' => $config->get('core-web.snapshots.database.connection'),
                'lock_table' => $config->get('core-web.snapshots.database.lock_table', 'core_snapshots_cache_locks'),
            ],
            default => throw new InvalidArgumentException("core-web.snapshots.store_driver must be file or database, not [{$driver}]."),
        });
    }
}
