<?php

namespace Inly\CoreWeb\Hosts;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Statamic\Facades\Site;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a GET or HEAD request on a host no site names, whose www or bare variant a site does name, to that site's
 * host with the same path and query, as a 301. Why and where it does not apply is in docs/domains.md#one-host-per-site.
 */
final class RedirectHostVariants
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true) || ! self::appliesHere() || $request->is(...self::except())) {
            return $next($request);
        }

        $origins = self::origins();
        $host = strtolower($request->getHost());

        // A host a site names is served as it is, so the redirect's target is never redirected again.
        if (isset($origins[$host])) {
            return $next($request);
        }

        $variant = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host;

        if (! isset($origins[$variant])) {
            return $next($request);
        }

        return new RedirectResponse($origins[$variant].$request->getRequestUri(), 301);
    }

    private static function appliesHere(): bool
    {
        $environments = config('core-web.hosts.environments');

        return is_array($environments) ? app()->environment($environments) : ! app()->environment(['local', 'testing']);
    }

    /**
     * The control panel, Statamic's action routes and the configured paths.
     *
     * @return list<string>
     */
    private static function except(): array
    {
        $prefixes = array_filter(array_map(fn ($path) => trim((string) $path, '/'), [
            config('statamic.cp.route', 'admin'),
            config('statamic.routes.action', '!'),
            ...(array) config('core-web.hosts.except', []),
        ]), fn (string $path) => $path !== '');
        $patterns = [];

        foreach ($prefixes as $prefix) {
            array_push($patterns, ...(str_contains($prefix, '*') ? [$prefix] : [$prefix, $prefix.'/*']));
        }

        return $patterns;
    }

    /**
     * Each site's host, lowercase, with the scheme, host and port its URL names. Only an `http` or `https` URL names a
     * host (docs/domains.md#one-host-per-site).
     *
     * @return array<string, string>
     */
    private static function origins(): array
    {
        $origins = [];

        foreach (Site::all() as $site) {
            $parts = parse_url((string) $site->url());

            if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ! isset($parts['host'])) {
                continue;
            }

            $host = strtolower($parts['host']);
            $origins[$host] ??= $parts['scheme'].'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
        }

        return $origins;
    }
}
