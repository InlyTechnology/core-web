<?php

namespace Inly\CoreWeb\StaffSignIn;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Statamic\Contracts\Auth\Passkey;
use Statamic\Facades\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * A passkey sign-in that cannot succeed because the passkey's account, or
 * the passkey on it, is gone answers why, where Statamic throws a plain
 * exception and the login page shows "Server Error". That is what a passkey
 * made on a staff account meets once the sweep has deleted the account.
 * docs/staff-sign-in.md, How long, says what the person does next.
 */
class PasskeyForSweptAccount
{
    private const ROUTES = ['statamic.cp.passkeys.auth', 'statamic.passkeys.login'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST') || ! $request->routeIs(...self::ROUTES)) {
            return $next($request);
        }

        // Every Statamic user id is a uuid; a handle that is none names no account to ask about.
        $id = self::decode($request->input('response.userHandle'));

        if ($id === null || ! Str::isUuid($id)) {
            return $next($request);
        }

        $user = User::find($id);

        if ($user === null) {
            return self::explain(self::accountGone($id));
        }

        $rawId = self::decode($request->input('rawId'));

        if ($rawId !== null && ! $user->passkeys()->contains(fn (Passkey $passkey): bool => $passkey->credential()->publicKeyCredentialId === $rawId)) {
            return self::explain('passkey_not_on_account');
        }

        return $next($request);
    }

    /**
     * Only an id staff sign-in made (StaffAccounts::make(), a version 5 uuid
     * since v0.58.0) comes back with a staff sign-in; any other account's
     * passkey is gone for good.
     */
    private static function accountGone(string $id): string
    {
        // The version digit opens the third group.
        if ($id[14] !== '5') {
            return 'passkey_account_deleted';
        }

        return self::passkeysOutliveAccounts() ? 'passkey_account_gone' : 'passkey_gone_with_account';
    }

    /** Eloquent users keep passkeys in their own table, which a deleted account leaves; a user file holds its passkeys and takes them along. */
    private static function passkeysOutliveAccounts(): bool
    {
        $repository = config('statamic.users.repository');

        return config("statamic.users.repositories.{$repository}.driver") === 'eloquent';
    }

    private static function explain(string $key): Response
    {
        return response()->json(['message' => __("core-web::staff.{$key}")], 422);
    }

    /** base64url, as WebAuthn sends a user handle and a credential id. */
    private static function decode(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $bytes = base64_decode(strtr($value, '-_', '+/'), true);

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }
}
