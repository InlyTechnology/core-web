<?php

namespace Inly\CoreWeb\StaffSignIn;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Statamic\Events\ImpersonationEnded;
use Statamic\Facades\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * A session staff sign-in started ends `session_hours` after the sign-in,
 * however active it stays, so a forgotten browser does not keep a super
 * signed in. Only the account staff sign-in signed in is held to it, also
 * while it impersonates another user, since stopping signs it back in.
 */
class EndStaffSessions
{
    public function handle(Request $request, Closure $next): Response
    {
        // The user impersonated outlives the account behind it.
        $impersonator = $request->hasSession() ? (string) $request->session()->get('statamic_impersonated_by') : '';

        if ($impersonator !== '' && User::find($impersonator) === null) {
            self::signOut($request);

            return $next($request);
        }

        $signedIn = $request->hasSession() ? $request->session()->get(StaffSignInController::SESSION_SIGNED_IN) : null;

        if (! is_array($signedIn)) {
            return $next($request);
        }

        $guard = Auth::guard((string) config('statamic.users.guards.cp', 'web'));

        $staffAccount = (string) ($signedIn['user'] ?? '');
        $impersonating = $impersonator === $staffAccount;

        if ((string) $guard->id() !== $staffAccount && ! $impersonating) {
            $request->session()->forget(StaffSignInController::SESSION_SIGNED_IN);

            return $next($request);
        }

        $hours = max(1, (int) config('core-web.staff_sign_in.session_hours', 8));

        if ((int) ($signedIn['at'] ?? 0) + $hours * 3600 > now()->getTimestamp()) {
            return $next($request);
        }

        self::signOut($request);

        return $next($request);
    }

    /** "Stop impersonating" is outside the CP's signed-in routes, and with no account to go back to it leaves the session signed in as the impersonated user. */
    public function stopped(ImpersonationEnded $event): void
    {
        if ($event->impersonator === null) {
            self::signOut(request());
        }
    }

    private static function signOut(Request $request): void
    {
        Auth::guard((string) config('statamic.users.guards.cp', 'web'))->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
