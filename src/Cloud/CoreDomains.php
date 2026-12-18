<?php

namespace Inly\CoreWeb\Cloud;

use Illuminate\Support\Env;
use InvalidArgumentException;

/**
 * A site's base URL as config reads it: called from a site's config/*.php while config is loaded or cached, so it
 * reads the environment only, never the container or a facade. The order and Core Cloud's contract are in
 * docs/domains.md#a-domain-per-site.
 */
final class CoreDomains
{
    /** The base URL of the site Core Cloud knows as `$surface`, without a trailing slash; null when nothing names one. */
    public static function url(string $surface, ?string $fallback = null): ?string
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}\z/', $surface) !== 1) {
            throw new InvalidArgumentException("A Core Cloud surface is up to 32 lowercase letters, digits and underscores, starting with a letter; [{$surface}] is not.");
        }

        $name = strtoupper($surface);
        $url = self::env("SITE_URL_{$name}");

        if ($url === null && ($host = self::env("CORE_DOMAIN_{$name}")) !== null) {
            $url = 'https://'.$host;
        }

        $url ??= $fallback !== null && trim($fallback) !== '' ? trim($fallback) : null;

        return $url === null ? null : rtrim($url, '/');
    }

    private static function env(string $key): ?string
    {
        $value = Env::get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
