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

1. `SITE_URL_<SURFACE>`, a full URL (a Forge server, an override).
2. `https://` and `CORE_DOMAIN_<SURFACE>`: on an application Core Cloud
   created on Laravel Cloud, a domain added to the environment with a portal
   or custom surface reaches the app as that variable, holding the bare
   hostname.
3. `$fallback`: `env('APP_URL')` for the site on the environment's main
   domain (Core Cloud's Go live points `APP_URL` at it and gives it no
   `CORE_DOMAIN_*`).

`<SURFACE>` is the surface's name upper-cased. `$surface` is a name Core
Cloud could give a surface: up to 32 lowercase letters, digits and
underscores, starting with a letter; any other throws.

It returns null when none is set. It reads only the environment, so it is
safe in a config file `php artisan config:cache` caches:

```php
// config/domains.php
use Inly\CoreWeb\Cloud\CoreDomains;

return [
    'main' => CoreDomains::url('main', env('APP_URL')),
    'shop' => CoreDomains::url('shop', env('APP_URL').'/shop'),
];
```

The shop's fallback puts it under a path of the main host wherever it has no
domain of its own (a checkout, a staging or preview environment), so it
still answers there.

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
pages; and the `half` strategy's cache keys each page by its full URL, host
included, so the variant caches a second copy of every page it serves. Core
Cloud's Go live can redirect the main domain's `www` variant, but a domain
added to the environment afterwards gets no such option. A variant reaches
the app only once it is a domain of the environment too: add it on the
site's surface after the site's own host, since the first domain added to a
surface is the one its variable names.

`hosts.redirect_variants` answers a request on the `www` or bare variant of
a site's host with a `301` to that host, keeping the path and the query
string:

```php
// config/core-web.php
return [
    'hosts' => ['redirect_variants' => true],
];
```

It runs as global middleware after Laravel's `TrustProxies`, so the host a
trusted proxy forwards is the one compared, and before every route's
middleware (the `web` group's session, Statamic's static cache). It
redirects only:

- for `GET` and `HEAD`;
- on a host no site names whose `www.` (or, on a `www.` host, bare) variant
  a site's absolute URL names (a site with a relative URL, such as `/`,
  names no host), so the host it redirects to is never redirected again,
  and two sites on `shop.example` and `www.shop.example` each keep their
  own;
- outside the control panel, Statamic's action routes (`/!/`) and the paths
  in `hosts.except` (`api/*`: the ping, the content API, Statamic's REST
  API);
- in the environments `hosts.environments` lists, or, while it is null,
  every environment but `local` and `testing`.

The redirect goes to the scheme, host and port of the site's URL, so it also
moves a variant asked over `http` to `https` where the site's URL says so.

A site's URL must be the host any redirect in front of the app keeps. Go
live's `www` choice *The domain redirects to www* sends the bare host to
`www` while `APP_URL` stays the bare host, and with this switch on each
redirect sends the browser back to the other, so give such a site its `www`
URL (`SITE_URL_<SURFACE>`) or keep Go live's default, *www redirects to the
domain*.
