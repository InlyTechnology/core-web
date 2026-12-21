<?php

namespace Inly\CoreWeb\Seo;

use Inly\CoreWeb\CoreWebServiceProvider;
use Inly\CoreWeb\Favicons\Favicons;
use Inly\CoreWeb\Support\Values;
use Statamic\Contracts\Auth\User;
use Statamic\Contracts\Entries\Entry;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site as Sites;
use Statamic\Sites\Site;

/** The page's schema.org graph, off until a site switches it on (docs/seo.md#structured-data). */
final class StructuredData
{
    /** A line such as "714 22 Kopparberg". A code without the space can as well be a house number ("1200 Main Street"). */
    private const CITY_LINE = '/^(?<code>(?:[A-Z]{1,2}-)?\d{3} \d{2})\s+(?<city>\D.*)$/u';

    /** @param  string  $url  the page's own address */
    public static function for(mixed $content, string $url): ?string
    {
        if (! self::config('enabled')) {
            return null;
        }

        return self::encode([
            '@context' => 'https://schema.org',
            '@graph' => array_values(array_filter([
                self::organization(),
                self::website($url),
                $content instanceof Entry ? self::article($content) : null,
            ])),
        ]);
    }

    /** @param  array<string, mixed>  $schema */
    public static function encode(array $schema): ?string
    {
        return json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?: null;
    }

    /** @return array<string, mixed> */
    private static function organization(): array
    {
        $company = self::company();
        $properties = array_map(fn ($field) => SocialCard::text(self::stored($field)), (array) self::config('properties'));

        return array_filter([
            ...$company,
            ...array_diff_key($properties, $company),
            'logo' => CoreWebServiceProvider::enabled('favicons') ? Favicons::png(512) : null,
            'address' => self::address(),
            'sameAs' => self::profiles(),
            ...self::group(),
        ]);
    }

    /** @return array<string, mixed>|null */
    private static function website(string $url): ?array
    {
        $root = self::root(Sites::current());

        if (rtrim($url, '/') !== $root) {
            return null;
        }

        return [
            '@type' => 'WebSite',
            '@id' => $root.'/#website',
            'name' => Seo::siteName(),
            'url' => $root.'/',
            'publisher' => ['@id' => $root.'/#organization'],
        ];
    }

    /** @return array<string, mixed>|null */
    private static function article(Entry $entry): ?array
    {
        if (config("core-web.seo.social.collections.{$entry->collectionHandle()}.type") !== 'article') {
            return null;
        }

        return array_filter([
            '@type' => 'Article',
            'headline' => SocialCard::text($entry->value('title')),
            'image' => SocialCard::imageUrl(SocialCard::pageImage($entry)),
            'datePublished' => self::published($entry),
            'inLanguage' => str_replace('_', '-', (string) $entry->site()->locale()),
            'mainEntityOfPage' => $entry->absoluteUrl(),
            'author' => self::author($entry),
            'publisher' => self::company(),
        ]);
    }

    /** The entry's own date: without one Statamic answers with the last save. */
    private static function published(Entry $entry): ?string
    {
        if (! $entry->hasDate() || ! ($entry->hasExplicitDate() || $entry->root()->hasExplicitDate())) {
            return null;
        }

        return $entry->hasTime() ? $entry->date()->toIso8601String() : $entry->date()->toDateString();
    }

    /**
     * The people in the collection's byline field (a name, or entries, terms or users), else the company.
     *
     * @return array<mixed>
     */
    private static function author(Entry $entry): array
    {
        $field = config("core-web.seo.social.collections.{$entry->collectionHandle()}.author");

        if (! is_string($field)) {
            return self::company();
        }

        $people = Values::collect($entry->augmentedValue($field))
            ->map(fn ($person) => SocialCard::text(match (true) {
                $person instanceof User => $person->name(),
                $person instanceof Entry, $person instanceof Term => $person->value('title'),
                default => $person,
            }))
            ->filter()
            ->unique()
            ->map(fn (string $name) => ['@type' => 'Person', 'name' => $name])
            ->values();

        return match ($people->count()) {
            0 => self::company(),
            1 => $people[0],
            default => $people->all(),
        };
    }

    /** @return array<string, mixed> */
    private static function company(): array
    {
        return self::reference(Sites::current(), self::config('type') ?: 'Organization');
    }

    /**
     * @param  string|list<string>  $type
     * @return array{'@type': string|list<string>, '@id': string, name: string, url: string}
     */
    private static function reference(Site $site, string|array $type = 'Organization'): array
    {
        $root = self::root($site);

        return ['@type' => $type, '@id' => $root.'/#organization', 'name' => Seo::siteName($site->handle()), 'url' => $root.'/'];
    }

    /**
     * The company's place in its group. Sites on one domain share its `@id`, so they are one company here whatever
     * their `identifier`.
     *
     * @return array<string, mixed>
     */
    private static function group(): array
    {
        $parent = self::config('parent');

        if (is_array($parent)) {
            return isset($parent['name']) ? ['parentOrganization' => array_filter(['@type' => 'Organization', 'name' => $parent['name'], 'url' => $parent['url'] ?? null])] : [];
        }

        $site = is_string($parent) ? Sites::get($parent) : null;

        if ($site === null) {
            return [];
        }

        $company = fn (Site $site) => $site->attribute('identifier');
        $same = fn (Site $a, Site $b) => $company($a) === $company($b) || self::root($a) === self::root($b);

        if (! $same($site, Sites::current())) {
            return ['parentOrganization' => self::reference($site)];
        }

        return ['subOrganization' => Sites::all()
            ->reject(fn (Site $other) => $same($other, $site))
            ->unique($company)
            ->unique(self::root(...))
            ->map(fn (Site $other) => self::reference($other))
            ->values()
            ->all()];
    }

    /**
     * One text field's lines, or a field per part. Lines that are not a street and one city line stay plain text.
     *
     * @return array<string, string>|string|null
     */
    private static function address(): array|string|null
    {
        $field = self::config('address');

        if (is_array($field)) {
            $parts = array_filter(array_map(fn ($part) => SocialCard::text(self::stored($part)), $field));

            return $parts === [] ? null : self::postalAddress($parts);
        }

        $address = self::stored($field);
        $plain = strip_tags((string) preg_replace('~<br\s*/?>|</(?:p|div|li|h\d)>~i', "\n", is_scalar($address) ? (string) $address : (string) SocialCard::text($address)));
        $lines = array_values(array_filter(array_map('trim', (array) preg_split('/\R|,/u', $plain))));

        if (count($lines) < 2 || count((array) preg_grep(self::CITY_LINE, $lines)) !== 1 || preg_match(self::CITY_LINE, $lines[count($lines) - 1], $city) !== 1) {
            return $lines === [] ? null : implode(', ', $lines);
        }

        return self::postalAddress([
            'streetAddress' => implode(', ', array_slice($lines, 0, -1)),
            'postalCode' => $city['code'],
            'addressLocality' => $city['city'],
        ]);
    }

    /**
     * @param  array<string, string>  $parts
     * @return array<string, string>
     */
    private static function postalAddress(array $parts): array
    {
        return array_filter(['@type' => 'PostalAddress', ...$parts, 'addressCountry' => $parts['addressCountry'] ?? self::config('country')]);
    }

    /**
     * The web addresses in the named fields: an address on its own, or rows with a `url`, or a `prefix` and `handle`.
     *
     * @return list<string>
     */
    private static function profiles(): array
    {
        return collect((array) self::config('same_as'))
            ->flatMap(fn ($field) => is_array($value = self::stored($field)) ? $value : [$value])
            ->reject(fn ($row) => is_array($row) && ($row['enabled'] ?? true) === false)
            ->map(fn ($row) => is_array($row) ? ($row['url'] ?? ($row['prefix'] ?? '').($row['handle'] ?? '')) : $row)
            ->filter(fn ($url) => is_string($url) && preg_match('~^https?://[^/\s]+/\S~i', $url) === 1)
            ->unique()
            ->values()
            ->all();
    }

    /** The current site's value of a `global.field`. */
    private static function stored(mixed $field): mixed
    {
        if (! is_string($field) || ! str_contains($field, '.')) {
            return null;
        }

        [$global, $handle] = explode('.', $field, 2);

        return Values::unwrap(GlobalSet::findByHandle($global)?->in(Sites::current()->handle())?->value($handle));
    }

    /** The site's domain, without a language folder. */
    private static function root(Site $site): string
    {
        $url = (array) parse_url((string) $site->absoluteUrl());

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? '').(isset($url['port']) ? ':'.$url['port'] : '');
    }

    private static function config(string $key): mixed
    {
        return config("core-web.seo.structured_data.{$key}");
    }
}
