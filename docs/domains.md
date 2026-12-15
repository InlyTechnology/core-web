# Domains

One Statamic install can serve several sites on domains of their own (a
group's companies, each on its own domain, each in its own languages). This
page is what core-web gives such an install; sites that are language
versions of one another are grouped as in
[Language versions](statamic-helpers.md#language-versions).

## A domain per site

`resources/sites.yaml` reads each site's URL from config, so a domain is an
environment variable, never a content edit. `Inly\CoreWeb\Cloud\CoreDomains::url($surface, $fallback)`
gives a site's base URL, without a trailing slash, from the first of:

1. `<SURFACE>_URL`, a full URL (a checkout, a Forge server, an override).
2. `https://` and `CORE_DOMAIN_<SURFACE>`: on an application Core Cloud
   created on Laravel Cloud, a domain added to the environment with a portal
   or custom surface reaches the app as that variable, holding the bare
   hostname. `<SURFACE>` is the surface's name upper-cased; Core Cloud
   names a surface with lowercase letters, digits and underscores, starting
   with a letter, and `CoreDomains::url()` refuses any other name.
3. `$fallback`: `env('APP_URL')` for the site on the environment's main
   domain (Core Cloud's Go live points `APP_URL` at it and gives it no
   `CORE_DOMAIN_*`), or a local default.

It returns null when none is set. It reads only the environment, so it is
safe in a config file `php artisan config:cache` caches:

```php
// config/domains.php
use Inly\CoreWeb\Cloud\CoreDomains;

return [
    'main' => CoreDomains::url('main', env('APP_URL')),
    'shop' => CoreDomains::url('shop', 'http://shop.test'),
];
```

```yaml
# resources/sites.yaml
main:
  name: Main
  url: '{{ config:domains:main }}/'
  locale: sv_SE
  attributes:
    identifier: main
shop:
  name: Shop
  url: '{{ config:domains:shop }}/'
  locale: sv_SE
  attributes:
    identifier: shop
shop_en:
  name: Shop (EN)
  url: '{{ config:domains:shop }}/en/'
  locale: en_GB
  attributes:
    identifier: shop
```

On Core Cloud, add each extra domain to the environment with the custom
surface named after its key (`shop` reaches the app as `CORE_DOMAIN_SHOP`).
Where the build caches config (`php artisan optimize`), a changed domain
reaches the site with the next deploy.

## One host per site

Every hostname pointed at the app reaches the same install, so
`www.shop.example` serves pages as well as `shop.example` does. Statamic
takes the default site as the current one on a host no site's URL names, so
on an install with a site per domain the variant shows the default site's
pages, and the
static cache keys each page by its full URL, host included, so the variant
caches a second copy of every page it serves. Core Cloud's Go live can
redirect the main domain's `www` variant, but a domain added to the
environment afterwards gets no such option.

`hosts.redirect_variants` answers a request on the `www` or bare variant of
a site's host with a `301` to that host, keeping the path and the query
string:

```php
// config/core-web.php
return [
    'hosts' => ['redirect_variants' => true],
];
```

It runs as global middleware, ahead of the `web` group's session and
Statamic's static cache, and only:

- for `GET` and `HEAD`;
- on a host no site names whose `www.` (or, on a `www.` host, bare) variant
  a site does name, so the host it redirects to is always served and never
  redirected again, and two sites on `shop.example` and `www.shop.example`
  each keep their own;
- outside the control panel, Statamic's action routes (`/!/`) and the paths
  in `hosts.except` (`api/*`: the ping, the content API, Statamic's REST
  API);
- in the environments `hosts.environments` lists, or, while it is null,
  every environment but `local` and `testing`.

The redirect goes to the scheme, host and port of the site's URL, so it also
moves a variant asked over `http` to `https` where the site's URL says so.
