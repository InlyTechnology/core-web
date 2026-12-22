<?php

namespace Inly\CoreWeb\Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inly\CoreWeb\StaffSignIn\StaffAccounts;
use Inly\CoreWeb\StaffSignIn\StaffSignInController;
use Inly\CoreWeb\Tests\CmsSignInTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Auth\File\Passkey as FilePasskey;
use Statamic\Facades\User;
use Symfony\Component\Uid\Uuid as SymfonyUuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

/** Inly's people signing into the CP through core-auth, which is faked here with a key of the test's own. */
class StaffSignInTest extends CmsSignInTestCase
{
    protected array $features = ['staff_sign_in'];

    private const ISSUER = 'https://auth.test';

    private const CLIENT = 'instance:acme';

    private const SUB = 'staff:01anna';

    private mixed $key;

    private array $claims = [];

    private int $jwksReads = 0;

    private string $tokenKid = 'k1';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('core-web.staff_sign_in.issuer', self::ISSUER);
        $app['config']->set('core-web.staff_sign_in.client_id', self::CLIENT);
        $app['config']->set('core-web.staff_sign_in.client_secret', 'cit_secret');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->fakeCoreAuth();
    }

    private function fakeCoreAuth(?string $kid = 'k1', mixed $token = null): void
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            self::ISSUER.'/oidc/jwks' => function () use ($ec, $kid) {
                $this->jwksReads++;

                return Http::response(['keys' => [[
                    'kty' => 'EC', 'crv' => 'P-256', 'use' => 'sig', 'alg' => 'ES256', 'kid' => $kid,
                    // OpenSSL drops a coordinate's leading zero bytes; a JWK carries all 32, so an unpadded one fails about one key in 128.
                    'x' => self::b64(str_pad($ec['x'], 32, "\x00", STR_PAD_LEFT)), 'y' => self::b64(str_pad($ec['y'], 32, "\x00", STR_PAD_LEFT)),
                ]]]);
            },
            self::ISSUER.'/oidc/token' => $token ?? fn () => Http::response(['id_token' => $this->idToken(), 'token_type' => 'Bearer']),
        ]);
    }

    private function idToken(array $header = []): string
    {
        $session = $this->app['session.store']->get(StaffSignInController::SESSION_REQUEST) ?? $this->pending ?? [];
        $claims = array_filter([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT,
            'sub' => self::SUB,
            'iat' => time(),
            'nbf' => time(),
            'exp' => time() + 300,
            'nonce' => $session['nonce'] ?? null,
            'email' => 'anna@inly.se',
            'email_verified' => true,
            'name' => 'Anna Inly',
            'inly_role' => 'developer',
            ...$this->claims,
        ], fn ($value) => $value !== null);

        $signingInput = self::b64(json_encode(['alg' => 'ES256', 'kid' => $this->tokenKid, 'typ' => 'JWT', ...$header])).'.'.self::b64(json_encode($claims));
        openssl_sign($signingInput, $der, $this->key, OPENSSL_ALGO_SHA256);

        return $signingInput.'.'.self::b64(self::rawSignature($der));
    }

    private ?array $pending = null;

    protected function signInForTest(): void
    {
        $this->signIn()->assertRedirect('/cp/collections');
    }

    /** Starts a sign-in and comes back from core-auth with a code. */
    private function signIn(string $next = '/cp/collections'): TestResponse
    {
        $this->get(route('core-web.staff-sign-in', ['next' => $next]))->assertRedirect();
        $this->pending = session(StaffSignInController::SESSION_REQUEST);

        return $this->get(route('core-web.staff-sign-in.callback', ['code' => 'the-code', 'state' => $this->pending['state']]));
    }

    public function test_it_sends_the_browser_to_core_auth_with_pkce(): void
    {
        $response = $this->get(route('core-web.staff-sign-in', ['next' => '/cp/collections']));

        $pending = session(StaffSignInController::SESSION_REQUEST);
        $location = $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith(self::ISSUER.'/oidc/authorize?', $location);
        $this->assertSame(self::CLIENT, $query['client_id']);
        $this->assertSame(url('/!/core-web/staff-sign-in/callback'), $query['redirect_uri']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $pending['verifier'], true)), '+/', '-_'), '='), $query['code_challenge']);
        $this->assertSame($pending['state'], $query['state']);
        $this->assertSame($pending['nonce'], $query['nonce']);
        $this->assertSame('/cp/collections', $pending['next']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_only_a_path_on_this_site_rides_along(): void
    {
        $this->get(route('core-web.staff-sign-in', ['next' => '//evil.test/x']));

        $this->assertNull(session(StaffSignInController::SESSION_REQUEST)['next']);
    }

    public function test_a_site_without_its_client_says_so(): void
    {
        config(['core-web.staff_sign_in.client_secret' => null]);

        $this->get(route('core-web.staff-sign-in'))->assertStatus(503);
    }

    public function test_a_developer_gets_a_super_account_of_their_own_on_pro(): void
    {
        $this->signIn()->assertRedirect('/cp/collections');

        $user = User::findByEmail('anna@inly.se');
        $this->assertTrue($user->isSuper());
        $this->assertSame('Anna Inly', $user->name());
        $this->assertSame(self::SUB, $user->get(StaffAccounts::MARKER));
        $this->assertNull($user->password());
        $this->assertSame((string) $user->id(), (string) Auth::guard('web')->id());

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === self::ISSUER.'/oidc/token'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('instance%3Aacme:cit_secret'))
            && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'the-code'
            && $request['redirect_uri'] === url('/!/core-web/staff-sign-in/callback')
            && $request['code_verifier'] === $this->pending['verifier']);
    }

    public function test_signing_in_again_keeps_the_same_account_and_follows_a_new_address(): void
    {
        $this->signIn();
        $id = User::findByEmail('anna@inly.se')->id();
        Auth::guard('web')->logout();

        $this->claims = ['email' => 'anna.new@inly.se'];
        $this->signIn();

        $this->assertCount(1, User::all());
        $this->assertSame($id, User::findByEmail('anna.new@inly.se')->id());
    }

    public function test_someone_without_the_developer_grant_is_refused(): void
    {
        $this->claims = ['inly_role' => null];

        $this->signIn()->assertStatus(403);

        $this->assertCount(0, User::all());
        $this->assertGuest('web');
    }

    public function test_core_login_access_alone_signs_in(): void
    {
        $this->claims = ['inly_role' => null, 'inly_grants' => ['cli']];

        $this->signIn()->assertRedirect('/cp/collections');

        $this->assertAuthenticated('web');
    }

    public function test_the_developer_grant_in_inly_grants_signs_in(): void
    {
        $this->claims = ['inly_role' => null, 'inly_grants' => ['developer']];

        $this->signIn()->assertRedirect('/cp/collections');

        $this->assertAuthenticated('web');
    }

    public function test_inly_grants_that_is_not_a_list_is_refused(): void
    {
        $this->claims = ['inly_role' => null, 'inly_grants' => 'cli'];

        $this->signIn()->assertStatus(403);
        $this->assertGuest('web');
    }

    public function test_an_unknown_grant_is_refused(): void
    {
        $this->claims = ['inly_role' => null, 'inly_grants' => ['other']];

        $this->signIn()->assertStatus(403);
        $this->assertGuest('web');
    }

    public function test_core_login_access_does_not_let_in_someone_who_is_not_one_of_inlys_people(): void
    {
        $this->claims = ['sub' => 'pairwise-abc', 'inly_role' => null, 'inly_grants' => ['cli']];

        $this->signIn()->assertStatus(403);
        $this->assertGuest('web');
    }

    public function test_someone_who_is_not_one_of_inlys_people_is_refused(): void
    {
        $this->claims = ['sub' => 'pairwise-abc'];

        $this->signIn()->assertStatus(403);
        $this->assertGuest('web');
    }

    public function test_an_unverified_address_is_refused(): void
    {
        $this->claims = ['email_verified' => false];

        $this->signIn()->assertStatus(403);
        $this->assertGuest('web');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badClaims(): array
    {
        return [
            'another client' => [['aud' => 'instance:other']],
            'another issuer' => [['iss' => 'https://evil.test']],
            'expired' => [['exp' => time() - 120]],
            'not yet valid' => [['nbf' => time() + 600]],
            'another sign-in' => [['nonce' => 'not-this-one']],
        ];
    }

    #[DataProvider('badClaims')]
    public function test_an_id_token_that_does_not_hold_is_refused(array $claims): void
    {
        $this->claims = $claims;

        $this->signIn()->assertStatus(403);
        $this->assertGuest('web');
    }

    public function test_an_id_token_signed_with_another_key_is_refused(): void
    {
        // The JWKS publishes the key from setUp; the token is signed with another.
        $published = $this->key;
        $this->fakeCoreAuth(token: function () use ($published) {
            $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $token = $this->idToken();
            $this->key = $published;

            return Http::response(['id_token' => $token]);
        });

        $this->signIn()->assertStatus(403);
        $this->assertGuest('web');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badHeaders(): array
    {
        return [
            'no algorithm' => [['alg' => 'none']],
            'a shared-secret algorithm' => [['alg' => 'HS256']],
            'no key id' => [['kid' => null]],
        ];
    }

    #[DataProvider('badHeaders')]
    public function test_an_id_token_with_another_header_is_refused(array $header): void
    {
        $this->fakeCoreAuth(token: fn () => Http::response(['id_token' => $this->idToken($header)]));

        $this->signIn()->assertStatus(403);
        $this->assertGuest('web');
    }

    public function test_a_sign_in_left_for_half_an_hour_is_refused(): void
    {
        $this->get(route('core-web.staff-sign-in'));
        $state = session(StaffSignInController::SESSION_REQUEST)['state'];

        $this->travel(31)->minutes();

        $this->get(route('core-web.staff-sign-in.callback', ['code' => 'the-code', 'state' => $state]))->assertStatus(403);
        Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/oidc/token'));
    }

    public function test_a_code_core_auth_refuses_asks_to_start_again(): void
    {
        $this->fakeCoreAuth(token: Http::response(['error' => 'invalid_grant'], 400));

        $this->signIn()->assertStatus(403)->assertSee('Start the sign-in again');
        $this->assertGuest('web');
    }

    public function test_a_client_core_auth_does_not_know_is_an_outage_not_a_retry(): void
    {
        $this->fakeCoreAuth(token: Http::response(['error' => 'invalid_client'], 401));

        $this->signIn()->assertStatus(503);
        $this->assertGuest('web');
    }

    public function test_a_staff_session_ends_on_the_front_end_too(): void
    {
        $this->signIn();

        // Any route in `web`: this feature's own start route is one.
        $this->travel(9)->hours();
        $this->get(route('core-web.staff-sign-in'))->assertRedirect();
        $this->assertGuest('web');
    }

    public function test_impersonating_keeps_the_staff_session_to_its_hours(): void
    {
        $this->signIn();
        $staff = User::findByEmail('anna@inly.se');
        $other = $this->provisioned('client@example.com', password: 'secret-password');

        // As Statamic's impersonation leaves the session.
        session(['statamic_impersonated_by' => (string) $staff->id()]);
        Auth::guard('web')->login($other);

        $this->travel(9)->hours();
        $this->get($this->cp('collections'))->assertRedirect();
        $this->assertGuest('web');
    }

    public function test_a_callback_for_another_sign_in_never_redeems_its_code(): void
    {
        $this->get(route('core-web.staff-sign-in'));

        $this->get(route('core-web.staff-sign-in.callback', ['code' => 'the-code', 'state' => 'forged']))->assertStatus(403);

        Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/oidc/token'));
    }

    public function test_a_callback_is_spent_once(): void
    {
        $this->signIn()->assertRedirect();
        Auth::guard('web')->logout();

        $this->get(route('core-web.staff-sign-in.callback', ['code' => 'the-code', 'state' => $this->pending['state']]))->assertStatus(403);
    }

    public function test_core_auth_refusing_is_shown(): void
    {
        $this->get(route('core-web.staff-sign-in'));
        $state = session(StaffSignInController::SESSION_REQUEST)['state'];

        $this->get(route('core-web.staff-sign-in.callback', ['error' => 'access_denied', 'error_description' => 'No grant.', 'state' => $state]))
            ->assertStatus(403)
            ->assertSee('No grant.');
    }

    public function test_core_auth_down_changes_nothing(): void
    {
        $this->fakeCoreAuth(token: Http::response(['error' => 'server_error'], 500));

        $this->signIn()->assertStatus(503);
        $this->assertCount(0, User::all());
    }

    public function test_an_account_it_did_not_make_is_never_taken_over_on_pro(): void
    {
        $this->provisioned('anna@inly.se', password: 'secret-password');

        $this->signIn()->assertStatus(409);

        $user = User::findByEmail('anna@inly.se');
        $this->assertNull($user->get(StaffAccounts::MARKER));
        $this->assertNotNull($user->password());
        $this->assertGuest('web');
    }

    public function test_on_solo_it_signs_into_the_sites_one_account_as_it_is(): void
    {
        config(['statamic.editions.pro' => false]);
        $client = $this->provisioned('client@example.com', roles: ['editor']);

        $this->signIn()->assertRedirect('/cp/collections');

        $user = User::find($client->id());
        $this->assertSame((string) $user->id(), (string) Auth::guard('web')->id());
        $this->assertNull($user->get(StaffAccounts::MARKER));
        $this->assertFalse($user->isSuper());
        $this->assertCount(1, User::all());
    }

    public function test_on_solo_a_site_without_an_account_gets_one(): void
    {
        config(['statamic.editions.pro' => false]);

        $this->signIn()->assertRedirect();

        $this->assertTrue(StaffAccounts::isStaffAccount(User::findByEmail('anna@inly.se')));
    }

    public function test_on_solo_more_than_one_account_is_refused(): void
    {
        config(['statamic.editions.pro' => false]);
        $this->provisioned('one@example.com', '1');
        $this->provisioned('two@example.com', '2');

        $this->signIn()->assertStatus(409);
        $this->assertGuest('web');
    }

    public function test_a_staff_session_ends_after_its_hours(): void
    {
        $this->signIn();

        $this->travel(7)->hours();
        $this->get($this->cp('collections'))->assertOk();
        $this->assertAuthenticated('web');

        $this->travel(2)->hours();
        $this->get($this->cp('collections'))->assertRedirect();
        $this->assertGuest('web');
    }

    public function test_idle_accounts_it_made_are_deleted_and_no_others(): void
    {
        $this->signIn();
        $client = $this->provisioned('client@example.com');

        $this->travel(23)->hours();
        $this->artisan('core-web:prune-staff-accounts')->assertSuccessful();
        $this->assertNotNull(User::findByEmail('anna@inly.se'));

        $this->travel(2)->hours();
        $this->artisan('core-web:prune-staff-accounts')->assertSuccessful();
        $this->assertNull(User::findByEmail('anna@inly.se'));
        $this->assertNotNull(User::find($client->id()));
    }

    public function test_the_short_address_under_the_cp_starts_the_sign_in(): void
    {
        $this->get($this->cp('inly'))->assertRedirect(route('core-web.staff-sign-in'));
    }

    public function test_a_browser_that_signed_in_is_remembered_for_the_login_page(): void
    {
        $cookie = collect($this->signIn()->headers->getCookies())
            ->first(fn ($cookie): bool => $cookie->getName() === StaffSignInController::KNOWN_BROWSER_COOKIE);

        $this->assertNotNull($cookie);
        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('1', $cookie->getValue());
        $this->assertGreaterThan(now()->addDays(300)->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_the_login_page_carries_the_staff_script(): void
    {
        $this->get($this->cp('auth/login'))->assertOk()
            ->assertSee('window.CoreWebStaffSignIn = {"url":"/!/core-web/staff-sign-in","login":"/cp/auth/login","forgot":"/cp/auth/password/reset","cookie":"core_web_staff_browser","domains":["inly.se"]', false)
            ->assertSee('Continue with Core Cloud', false);
    }

    public function test_a_passkey_whose_account_the_sweep_deleted_says_why(): void
    {
        $handle = $this->sweptStaffAccount();

        $this->assertPasskeyAnswer($this->passkeySignIn($handle), 'passkey_gone_with_account');
        $this->assertPasskeyAnswer($this->passkeySignIn($handle, '/!/auth/passkeys/auth'), 'passkey_gone_with_account');
    }

    public function test_where_passkeys_outlive_accounts_it_says_signing_in_again_brings_it_back(): void
    {
        $handle = $this->sweptStaffAccount();
        config(['statamic.users.repositories.'.config('statamic.users.repository').'.driver' => 'eloquent']);

        $this->assertPasskeyAnswer($this->passkeySignIn($handle), 'passkey_account_gone');
    }

    public function test_a_passkey_no_longer_on_its_account_says_why(): void
    {
        $this->signIn();
        $handle = self::b64((string) User::findByEmail('anna@inly.se')->id());
        Auth::guard('web')->logout();

        $this->assertPasskeyAnswer($this->passkeySignIn($handle, rawId: self::b64('a removed credential')), 'passkey_not_on_account');
    }

    public function test_a_passkey_of_an_account_staff_sign_in_did_not_make_is_gone_for_good(): void
    {
        $this->assertPasskeyAnswer($this->passkeySignIn(self::b64('0b6e8d5c-9f1a-4c2e-8f3b-1d2a3b4c5d6e')), 'passkey_account_deleted');
    }

    public function test_a_passkey_on_its_account_goes_on_to_statamic(): void
    {
        $this->signIn();
        $user = User::findByEmail('anna@inly.se');
        $user->passkeys()->push((new FilePasskey)->setName('Laptop')->setUser($user)->setCredential(CredentialRecord::create(
            publicKeyCredentialId: 'the-credential',
            type: 'public-key',
            transports: [],
            attestationType: 'none',
            trustPath: new EmptyTrustPath,
            aaguid: SymfonyUuid::fromString('00000000-0000-0000-0000-000000000000'),
            credentialPublicKey: 'a-public-key',
            userHandle: (string) $user->id(),
            counter: 0,
        )));
        $user->save();
        Auth::guard('web')->logout();

        $this->passkeySignIn(self::b64((string) $user->id()), rawId: self::b64('the-credential'))
            ->assertJsonMissing(['message' => __('core-web::staff.passkey_not_on_account')]);
    }

    #[DataProvider('handlesLeftToStatamic')]
    public function test_any_other_passkey_sign_in_goes_on_to_statamic(string $handle): void
    {
        $this->signIn();
        $handle = $handle === 'account' ? self::b64((string) User::findByEmail('anna@inly.se')->id()) : $handle;
        Auth::guard('web')->logout();

        $response = $this->passkeySignIn($handle);

        foreach (['passkey_account_gone', 'passkey_gone_with_account', 'passkey_account_deleted', 'passkey_not_on_account'] as $key) {
            $response->assertJsonMissing(['message' => __("core-web::staff.{$key}")]);
        }
    }

    public static function handlesLeftToStatamic(): array
    {
        return [
            'an account that exists' => ['account'],
            'no uuid' => [self::b64('42')],
            'not base64' => ['%%%'],
        ];
    }

    private function sweptStaffAccount(): string
    {
        $this->signIn();
        $handle = self::b64((string) User::findByEmail('anna@inly.se')->id());
        Auth::guard('web')->logout();

        $this->travel(25)->hours();
        $this->artisan('core-web:prune-staff-accounts')->assertSuccessful();

        return $handle;
    }

    protected function assertPasskeyAnswer(TestResponse $response, string $key): void
    {
        $response->assertStatus(422)->assertJson(['message' => __("core-web::staff.{$key}")]);
    }

    private function passkeySignIn(string $handle, ?string $path = null, ?string $rawId = null): TestResponse
    {
        return $this->postJson($path ?? $this->cp('auth/passkeys'), array_filter(['rawId' => $rawId, 'response' => ['userHandle' => $handle]]));
    }

    public function test_an_unknown_key_reads_the_keys_again_only_once_a_minute(): void
    {
        $this->signIn()->assertRedirect();
        $this->assertSame(1, $this->jwksReads);
        Auth::guard('web')->logout();

        // A token naming a key the cached set lacks: read once more, still unknown, and not again within the minute.
        $this->tokenKid = 'k2';
        $this->travel(2)->minutes();
        $this->signIn()->assertStatus(403);
        $this->signIn()->assertStatus(403);

        $this->assertSame(2, $this->jwksReads);
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** OpenSSL's DER ECDSA signature as JWS's 64 bytes of r and s. */
    private static function rawSignature(string $der): string
    {
        $offset = 2;
        $parts = [];

        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $parts[] = str_pad(ltrim(substr($der, $offset + 2, $length), "\x00"), 32, "\x00", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $parts[0].$parts[1];
    }
}
