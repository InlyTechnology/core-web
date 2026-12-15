<?php

namespace Inly\CoreWeb\Support;

use Illuminate\Support\Collection;
use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Cascade;
use Statamic\Facades\Site as Sites;
use Statamic\Sites\Site;
use Statamic\Structures\Page;
use Throwable;

/**
 * A page's language versions: the sites that are versions of one another and the page in each. A language switcher
 * reads for(); hreflang (Seo::hreflang()) reads published(), so the two never disagree on which sites or which
 * localizations. How a group is formed is in docs/statamic-helpers.md#language-versions.
 */
final class Alternates
{
    /**
     * Every site in the current site's group, in Site::all() order, each with its link: the page (an entry or a
     * structure page; the cascade's without one) in that site, or that site's home where it has no published
     * localization there.
     *
     * @return list<array{handle: string, name: string, lang: string, locale: string, url: string, localized: bool, current: bool}>
     */
    public static function for(mixed $page = null): array
    {
        $current = Sites::current();
        $entry = self::entry($page ?? self::cascadePage());
        $localizations = $entry === null ? collect() : self::published($entry);

        return self::sites($current)
            ->map(function (Site $site) use ($current, $localizations): array {
                $localization = $localizations->get((string) $site->handle());

                return [
                    'handle' => (string) $site->handle(),
                    'name' => (string) $site->name(),
                    'lang' => (string) $site->lang(),
                    'locale' => (string) $site->locale(),
                    'url' => $localization === null ? (string) $site->absoluteUrl() : (string) $localization->absoluteUrl(),
                    'localized' => $localization !== null,
                    'current' => (string) $site->handle() === (string) $current->handle(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The sites in a site's group (the current site's by default), itself included, in Site::all() order.
     *
     * @return Collection<int, Site>
     */
    public static function sites(?Site $site = null): Collection
    {
        $identifier = ($site ?? Sites::current())->attribute('identifier');

        return Sites::all()
            ->filter(fn (Site $other) => $other->attribute('identifier') === $identifier)
            ->values();
    }

    /**
     * The entry in each site of its own site's group where its status is published (not a draft, nor scheduled or
     * expired where its collection's dates make it private) and it has a URL, itself included, keyed by site handle.
     *
     * @return Collection<string, Entry>
     */
    public static function published(Entry $entry): Collection
    {
        $origin = $entry->root();

        return self::sites($entry->site())
            ->mapWithKeys(fn (Site $site) => [(string) $site->handle() => $origin->in($site->handle())])
            ->filter(fn ($localization) => $localization instanceof Entry && $localization->status() === 'published' && $localization->url() !== null);
    }

    /** A structure page is its entry; anything else that is not an entry (a term, a route's own page) has none. */
    private static function entry(mixed $page): ?Entry
    {
        $page = Values::unwrap($page);

        if ($page instanceof Page) {
            $page = $page->entry();
        }

        return $page instanceof Entry ? $page : null;
    }

    private static function cascadePage(): mixed
    {
        try {
            return Cascade::instance()->get('page');
        } catch (Throwable) {
            return null;
        }
    }
}
