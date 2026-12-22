<?php

namespace Inly\CoreWeb\StaffSignIn;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `<cp>/inly` starts staff sign-in: a short address for Inly's people that
 * the login page does not show. It sits under the CP's route, so it cannot
 * take a page from the site, and it is answered here, ahead of the CP's
 * sign-in check, which would otherwise send a guest to the login page.
 */
class StaffShortcut
{
    public const PATH = 'inly';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') || $request->path() !== trim(config('statamic.cp.route', 'cp'), '/').'/'.self::PATH) {
            return $next($request);
        }

        return redirect()->route('core-web.staff-sign-in');
    }
}
