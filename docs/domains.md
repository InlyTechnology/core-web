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
   hostname. The
   surface's name, upper-cased, is `<SURFACE>`: letters, digits and
   underscores, starting with a letter, as Core Cloud names them.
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
