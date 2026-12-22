<?php

namespace Inly\CoreWeb\ContentSync;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inly\CoreWeb\CoreWebServiceProvider;
use Inly\CoreWeb\StaffSignIn\CoreAuth;
use Inly\CoreWeb\StaffSignIn\StaffAccounts;
use Statamic\Facades\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where `content:login` sends the browser on a site with staff sign-in: the
 * approval page is behind the CP's sign-in, which offers Inly's people no way
 * in, so this one asks which sign-in to use and both lead back to the
 * approval. Someone already signed in who may approve goes straight there.
 */
class SyncSignInController
{
    /** Whether the site can offer both sign-ins; without its client at core-auth the staff one answers 503. */
    public static function offered(): bool
    {
        return CoreWebServiceProvider::enabled('staff_sign_in') && app(CoreAuth::class)->configured();
    }

    public function __invoke(Request $request): Response
    {
        // Codes only: whatever else the query holds never rides along into the links.
        $code = $request->query('code');
        $code = is_string($code) ? DeviceAuthorizations::normalise($code) : '';
        $authorize = cp_route('core-web.sync.authorize', strlen($code) === 9 ? ['code' => $code] : []);
        $user = User::fromUser(Auth::guard((string) config('statamic.users.guards.cp', 'web'))->user());

        $endsAt = StaffAccounts::accessEnds($user, $request->session());
        $mayApprove = $user !== null && AuthenticateSyncToken::mayPull($user) && ($endsAt === null || $endsAt->isFuture());

        if (! self::offered() || $mayApprove) {
            return self::closed(redirect($authorize));
        }

        $query = parse_url($authorize, PHP_URL_QUERY);

        return self::closed(response()->view('core-web::sync.sign-in', [
            'site' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: rtrim((string) config('app.url'), '/'),
            'staff' => route('core-web.staff-sign-in', ['next' => parse_url($authorize, PHP_URL_PATH).($query === null ? '' : '?'.$query)]),
            'cp' => $authorize,
        ]));
    }

    private static function closed(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
