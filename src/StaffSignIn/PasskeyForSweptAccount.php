<?php

namespace Inly\CoreWeb\StaffSignIn;

use Closure;
use Illuminate\Http\Request;
use Statamic\Facades\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * A passkey sign-in to an account that no longer exists answers why, where
 * Statamic answers 500 ("Server Error" on the login page). That is what a
 * passkey made on a staff account meets once the sweep has deleted the
 * account: the passkey stays in the person's authenticator, naming the
 * account's id. Signing in through staff sign-in again makes the account
 * anew under the same id, and the passkey works again.
 */
class PasskeyForSweptAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('statamic.cp.passkeys.auth') || ! $request->isMethod('POST')) {
            return $next($request);
        }

        $id = self::userId($request->input('response.userHandle'));

        if ($id === null || User::find($id) !== null) {
            return $next($request);
        }

        return response()->json(['message' => __('core-web::staff.passkey_account_gone')], 422);
    }

    /** The account id a passkey assertion names: its user handle, base64url as WebAuthn sends it. */
    private static function userId(mixed $handle): ?string
    {
        if (! is_string($handle) || $handle === '') {
            return null;
        }

        $id = base64_decode(strtr($handle, '-_', '+/'), true);

        return is_string($id) && $id !== '' ? $id : null;
    }
}
