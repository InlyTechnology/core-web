# Statamic helpers

Always loaded, whatever features are on: the field-shape plumbing every site
needs where Statamic has no single call for it. They are namespaced classes,
never global functions; a site that wants a short name wraps one in its own
`app/helpers.php`.

| Call | What it does |
|---|---|
| `Values::unwrap($v)` | A `Value` or `ArrayableString` (a link field's `ArrayableLink` is one), however nested, down to what it holds. |
| `Values::collect($v)` | Any relation shape (a `Value`, `Collection`, query builder, list, single object, null) as a flat `Collection`, empty slots dropped. A query builder is fetched with `get()`, so an ordered one keeps the editor's manual order. |
| `Values::first($v)` | Its first item, in that order, or null. A URL string passes through. |
| `Assets::meta($asset, $key, $fallback)` | A meta key (`alt`, `focus`) of an asset or any field shape holding one, reporting and falling back instead of throwing: a meta cache miss copies the file out of the bucket, so a bare `->get()` turns a storage outage into a 500. |
| `Assets::mimeType($asset)` / `Assets::size($asset)` | The same guard; null when unknown. |
| `Links::url($v, $suffix)` | Any link shape (a `link` field, the Entry or Asset it unwraps to, a URL string) as a URL, with an editor's `?query` or `#anchor` suffix applied. |
| `Links::withSuffix($url, $suffix)` | Only the suffix: `filter=x`, `?filter=x` and `&filter=x` join the query string, `#section` sets the fragment. |
| `Alternates::for($page)` | A language switcher's links: see [Language versions](#language-versions). |

All live in `Inly\CoreWeb\Support`. Where Statamic has its own way, use it
instead: `Statamic::tag('mount_url:news')` or `Collection::find('news')->url()`
for a collection's URL, `$asset?->url()` for an asset's, and a global by its
handle in a view the cascade renders (`$configuration->field`, already
augmented; not inside a component or Livewire).

## Language versions

Sites that are language versions of one another (a company's Swedish and
English sites) form a group: the sites whose `identifier` attribute in
`resources/sites.yaml` is the same. Sites without one are a group together,
so an install whose sites are all versions of one site needs none, and a
single site is a group of one. Give every site an `identifier` as soon as
the install serves more than one company or brand:

```yaml
# resources/sites.yaml
shop:
  name: Shop
  url: 'https://shop.example/'
  locale: sv_SE
  attributes:
    identifier: shop
shop_en:
  name: Shop (EN)
  url: 'https://shop.example/en/'
  locale: en_GB
  attributes:
    identifier: shop
```

`Alternates::for($page)` lists the current site's group, in the order of
`resources/sites.yaml`, for a language switcher. `$page` is an entry or a
structure page; left out, the cascade's page is read. Each item is an array:

| Key | Value |
|---|---|
| `handle`, `name`, `lang`, `locale` | The site's |
| `url` | The page's absolute URL in that site, where it has a localization whose status is published (not a draft, nor scheduled or expired where its collection keeps those private) and that has a URL; else that site's home |
| `localized` | Whether `url` is the page (`false`: the site's home) |
| `current` | Whether it is the current site |

A page that is not an entry (a term, a controller's route) links every site's
home.

```blade
@foreach (\Inly\CoreWeb\Support\Alternates::for($page ?? null) as $version)
    <a href="{{ $version['url'] }}" hreflang="{{ $version['lang'] }}" @if ($version['current']) aria-current="true" @endif>{{ $version['name'] }}</a>
@endforeach
```

`Alternates::sites()` is the group itself, and `Alternates::published($entry)`
the entry's localizations `url` links, keyed by site handle. The `seo`
feature's [hreflang links](seo.md#the-head) are those localizations less the
noindexed ones, so a switcher and hreflang always agree on which pages are
versions of one another; hreflang never links a site's home in place of a
missing translation.
