<?php

namespace Inly\CoreWeb\StaffSignIn;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inly\CoreWeb\CmsSignIn\CmsUsers;
use Inly\CoreWeb\CmsSignIn\HandoffController;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs one of Inly's people into the CP through core-auth: the authorization
 * code flow with PKCE, state and nonce kept in the session, the id_token
 * checked here, and only a person core-auth names as holding core login
 * access or the `developer` grant for this site let in (StaffAccounts picks
 * the account).
 */
class StaffSignInController
{
    public const SESSION_REQUEST = 'core-web.staff_sign_in.request';

    /** Set on a browser that signed in as staff, so the login page shows it the button. It names no one and grants nothing. */
    public const KNOWN_BROWSER_COOKIE = 'core_web_staff_browser';

    private const KNOWN_BROWSER_DAYS = 365;

    /** Which account staff sign-in signed in, and when, for EndStaffSessions. */
    public const SESSION_SIGNED_IN = 'core-web.staff_sign_in.signed_in';

    private const REQUEST_MINUTES = 30;

    /** The start route's path, fixed because core-auth registers the callback beside it; usable before routes are named. */
    public static function startPath(): string
    {
        return trim((string) config('statamic.routes.action', '!'), '/').'/core-web/staff-sign-in';
    }

    public function start(Request $request, CoreAuth $auth): Response
    {
        if (! $auth->configured()) {
            Log::warning('Staff sign-in: the site has no client at core-auth configured');

            return self::explain(__('core-web::staff.not_configured'), 503);
        }

        $verifier = Str::random(64);
        $pending = [
            'state' => Str::random(40),
            'nonce' => Str::random(40),
            'verifier' => $verifier,
            'next' => HandoffController::safeNext($request->query('next')),
            'expires' => now()->addMinutes(self::REQUEST_MINUTES)->getTimestamp(),
        ];

        $request->session()->put(self::SESSION_REQUEST, $pending);

        return self::noStore(redirect()->away($auth->authorizeUrl(self::callbackUrl(), [
            'state' => $pending['state'],
            'nonce' => $pending['nonce'],
            'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ])));
    }

    public function callback(Request $request, CoreAuth $auth, StaffAccounts $accounts): Response
    {
        // Read once: a second callback for the same sign-in finds nothing.
        $pending = $request->session()->pull(self::SESSION_REQUEST);

        if (! is_array($pending) || ! is_string($request->query('state')) || ! hash_equals((string) ($pending['state'] ?? ''), $request->query('state')) || (int) ($pending['expires'] ?? 0) < now()->getTimestamp()) {
            Log::warning('Staff sign-in: refused a callback with no sign-in of this session', ['ip' => $request->ip()]);

            return self::explain(__('core-web::staff.start_again'), 403);
        }

        if (is_string($request->query('error'))) {
            Log::warning('Staff sign-in: core-auth did not sign the person in', ['error' => $request->query('error'), 'ip' => $request->ip()]);

            return self::explain(__('core-web::staff.refused_by_core_auth', ['reason' => (string) ($request->query('error_description') ?: $request->query('error'))]), 403);
        }

        $code = $request->query('code');

        if (! is_string($code) || $code === '' || ! $auth->configured()) {
            Log::warning('Staff sign-in: refused a callback without a code, or on a site without its client', ['ip' => $request->ip()]);

            return self::explain(__('core-web::staff.start_again'), 400);
        }

        try {
            $claims = $auth->verify($auth->redeem($code, self::callbackUrl(), (string) $pending['verifier']), (string) $pending['nonce']);
        } catch (CodeRefused $e) {
            Log::warning('Staff sign-in: core-auth refused the code', ['error' => $e->getMessage(), 'ip' => $request->ip()]);

            return self::explain(__('core-web::staff.start_again'), 403);
        } catch (RuntimeException $e) {
            // A wrong or rotated client secret lands here too, so someone must look.
            Log::error('Staff sign-in: core-auth could not complete the sign-in', ['error' => $e->getMessage()]);

            return self::explain(__('core-web::staff.core_auth_unavailable'), 503);
        }

        if ($claims === null) {
            Log::warning('Staff sign-in: refused an id_token that did not verify', ['ip' => $request->ip()]);

            return self::explain(__('core-web::staff.start_again'), 403);
        }

        $person = self::person($claims);

        if ($person === null) {
            Log::warning('Staff sign-in: refused someone without core login access or the developer grant', ['sub' => $claims['sub'] ?? null, 'ip' => $request->ip()]);

            return self::explain(__('core-web::staff.not_a_developer'), 403);
        }

        $user = $accounts->accountFor($person);

        if ($user === null) {
            Log::warning('Staff sign-in: no account it may sign into', ['sub' => $person['sub'], 'email' => $person['email']]);

            return self::explain(__('core-web::staff.no_account', ['email' => $person['email']]), 409);
        }

        Auth::guard((string) config('statamic.users.guards.cp', 'web'))->login($user);
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_SIGNED_IN, ['user' => (string) $user->id(), 'at' => now()->getTimestamp()]);

        Log::info('Staff sign-in: signed into the control panel', [
            'sub' => $person['sub'],
            'email' => $person['email'],
            'account' => (string) $user->id(),
            'ip' => $request->ip(),
        ]);

        // Read by the login page's script, so not httpOnly.
        $known = cookie(self::KNOWN_BROWSER_COOKIE, '1', self::KNOWN_BROWSER_DAYS * 24 * 60, httpOnly: false);

        return self::noStore(redirect($pending['next'] ?? cp_route('index'))->withCookie($known));
    }

    /**
     * One of Inly's people with Core access: core-auth gives Inly's people a
     * `staff:` subject and an address it vouches for, and lists in
     * `inly_grants` the live grants that count here: `cli` (core login
     * access) or `developer` on this site or every site. `inly_role` is the
     * older claim for `developer` alone.
     *
     * @param  array<string, mixed>  $claims
     * @return array{sub: string, email: string, name: string}|null
     */
    private static function person(array $claims): ?array
    {
        $sub = $claims['sub'] ?? null;
        $email = $claims['email'] ?? null;

        if (! is_string($sub) || ! str_starts_with($sub, 'staff:') || ! self::hasCoreAccess($claims)
            || ($claims['email_verified'] ?? null) !== true || ! is_string($email) || ! CmsUsers::isUsableEmail($email)) {
            return null;
        }

        return ['sub' => $sub, 'email' => $email, 'name' => is_string($claims['name'] ?? null) ? $claims['name'] : ''];
    }

    /** @param  array<string, mixed>  $claims */
    private static function hasCoreAccess(array $claims): bool
    {
        $grants = is_array($claims['inly_grants'] ?? null) ? $claims['inly_grants'] : [];

        return ($claims['inly_role'] ?? null) === 'developer'
            || in_array('cli', $grants, true)
            || in_array('developer', $grants, true);
    }

    /** On this request's host: the callback is registered at core-auth on every hostname of the site. */
    public static function callbackUrl(): string
    {
        return route('core-web.staff-sign-in.callback');
    }

    private static function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** Plain text: the person is not signed in, so the CP cannot show a page. */
    private static function explain(string $message, int $status): Response
    {
        return self::noStore(response($message, $status, ['Content-Type' => 'text/plain; charset=UTF-8']));
    }
}
