<?php

namespace Inly\CoreWeb\Tests\Feature\ContentSync;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inly\CoreWeb\ContentSync\AuthenticateSyncToken;
use Inly\CoreWeb\ContentSync\RemoteSite;
use Inly\CoreWeb\StaffSignIn\StaffAccounts;
use Inly\CoreWeb\StaffSignIn\StaffSignInController;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\User;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

/** content:login by someone who came in through staff sign-in: how they get to the approval, and when the login ends. */
class StaffLoginTest extends TestCase
{
    use PreventsSavingStacheItemsToDisk;
    use SyncsContent;

    protected array $features = ['content_sync', 'staff_sign_in'];

    private const ANNA = ['sub' => 'staff:01anna', 'email' => 'anna@inly.se', 'name' => 'Anna Inly'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();

        Storage::fake('local');
        config([
            'core-web.content_sync.tokens.disk' => 'local',
            'core-web.content_sync.remote_url' => 'https://remote.test',
            'core-web.staff_sign_in.issuer' => 'https://auth.test',
            'core-web.staff_sign_in.client_id' => 'instance:acme',
            'core-web.staff_sign_in.client_secret' => 'secret',
        ]);
    }

    protected function tearDown(): void
    {
        RemoteSite::forget();

        parent::tearDown();
    }

    /** As the callback of staff sign-in leaves the session. */
    private function staffSession(UserContract $user): static
    {
        return $this->actingAs($user)->withSession([StaffSignInController::SESSION_SIGNED_IN => ['user' => (string) $user->id(), 'at' => now()->getTimestamp()]]);
    }

    /** @return array<string, string> the pending login */
    private function device(): array
    {
        return $this->postJson('/!/core-web/sync/device', ['machine' => 'anna@laptop'])->assertOk()->json();
    }

    private function approve(array $device): TestResponse
    {
        return $this->post(cp_route('core-web.sync.approve'), ['code' => $device['user_code']]);
    }

    /** @return array<string, mixed> */
    private function token(array $device): array
    {
        return $this->postJson('/!/core-web/sync/token', ['device_code' => $device['device_code']])->assertOk()->json();
    }

    private function me(string $token): TestResponse
    {
        // Each request of a machine is a session-less one of its own.
        Auth::forgetGuards();

        return $this->withToken($token)->getJson('/!/core-web/sync/me');
    }

    public function test_a_staff_login_ends_a_day_after_the_sign_in_however_much_it_is_used(): void
    {
        $anna = app(StaffAccounts::class)->accountFor(self::ANNA);
        $this->staffSession($anna);
        $ends = now()->addHours(24)->toIso8601String();
        $this->travel(2)->hours();

        $device = $this->device();
        $this->get(cp_route('core-web.sync.authorize', ['code' => $device['user_code']]))->assertOk()
            ->assertSee('You signed in as Inly staff')->assertDontSee('>It stays signed in while', false);
        $this->approve($device)->assertOk();

        $token = $this->token($device);
        $this->assertTrue($token['staff']);
        $this->assertSame($ends, $token['expires_at']);

        $this->travel(20)->hours();
        $this->me($token['token'])->assertOk()->assertHeader(AuthenticateSyncToken::EXPIRES_HEADER, $ends);

        // The account is there still, signed into again since, and the login ends all the same.
        app(StaffAccounts::class)->accountFor(self::ANNA);
        $this->travel(3)->hours();
        $this->me($token['token'])->assertStatus(401);
        $this->assertNotNull(User::find($anna->id()));
    }

    public function test_on_solo_a_staff_login_acts_as_the_clients_account_and_still_ends(): void
    {
        config(['statamic.editions.pro' => false]);
        $client = $this->cmsUser('client@example.com', super: true);
        $this->assertSame($client->id(), app(StaffAccounts::class)->accountFor(self::ANNA)->id());
        $this->staffSession($client);

        $device = $this->device();
        $this->approve($device)->assertOk();
        $token = $this->token($device)['token'];

        $this->travel(23)->hours();
        $this->me($token)->assertOk()->assertJsonPath('email', 'client@example.com');
        $this->travel(61)->minutes();
        $this->me($token)->assertStatus(401);
        $this->assertNotNull(User::find($client->id()), 'The client\'s account outlives the login, so nothing but its end stops it.');
    }

    public function test_on_solo_a_login_ends_with_the_first_sign_in_whoever_signs_in_after(): void
    {
        config(['statamic.editions.pro' => false]);
        $account = app(StaffAccounts::class)->accountFor(self::ANNA);
        $ends = now()->addHours(24)->toIso8601String();
        $this->staffSession($account);

        $this->travel(5)->hours();
        $shared = app(StaffAccounts::class)->accountFor(['sub' => 'staff:02bo', 'email' => 'bo@inly.se', 'name' => 'Bo Inly']);
        $this->assertSame($account->id(), $shared->id());

        $device = $this->device();
        $this->approve($device)->assertOk();
        $this->assertSame($ends, $this->token($device)['expires_at']);
    }

    public function test_a_login_approved_while_impersonating_ends_with_the_staff_sign_in(): void
    {
        $anna = app(StaffAccounts::class)->accountFor(self::ANNA);
        $client = $this->cmsUser('client@example.com', super: true);
        $this->staffSession($anna)->withSession(['statamic_impersonated_by' => (string) $anna->id()])->actingAs($client);

        $device = $this->device();
        $this->approve($device)->assertOk();

        $token = $this->token($device);
        $this->assertSame('client@example.com', $token['user']['email']);
        $this->assertSame(now()->addHours(24)->toIso8601String(), $token['expires_at']);
    }

    public function test_impersonating_after_a_passkey_sign_in_still_ends(): void
    {
        $anna = app(StaffAccounts::class)->accountFor(self::ANNA);
        $client = $this->cmsUser('client@example.com', super: true);
        $ends = now()->addHours(24)->toIso8601String();

        // No staff session: the account was signed into some other way.
        $this->actingAs($client)->withSession(['statamic_impersonated_by' => (string) $anna->id()]);
        $device = $this->device();
        $this->approve($device)->assertOk();
        $token = $this->token($device);
        $this->assertTrue($token['staff']);
        $this->assertSame($ends, $token['expires_at']);

        // The session does not outlive the account.
        $anna->delete();
        $device = $this->device();
        $this->actingAs($client)->approve($device)->assertRedirect();
        $this->assertGuest('web');
        $this->postJson('/!/core-web/sync/token', ['device_code' => $device['device_code']])->assertExactJson(['error' => 'authorization_pending']);
    }

    public function test_stopping_an_impersonation_with_no_account_to_go_back_to_signs_out(): void
    {
        $anna = app(StaffAccounts::class)->accountFor(self::ANNA);
        $boss = $this->cmsUser('boss@example.com', super: true);
        $client = $this->cmsUser('client@example.com', super: true);
        $stop = fn (UserContract $by) => $this->actingAs($client)->withSession(['statamic_impersonated_by' => (string) $by->id()]);

        $stop($boss)->get(cp_route('impersonation.stop'));
        $this->assertSame($boss->id(), Auth::guard('web')->id());

        $stop($anna);
        $anna->delete();
        $this->get(cp_route('impersonation.stop'));
        $this->assertGuest('web');
    }

    public function test_a_login_as_an_impersonated_staff_account_ends_with_that_account(): void
    {
        $anna = app(StaffAccounts::class)->accountFor(self::ANNA);
        $ends = now()->addHours(24)->toIso8601String();
        $this->actingAs($anna)->withSession(['statamic_impersonated_by' => (string) $this->cmsUser('boss@example.com', super: true)->id()]);

        $device = $this->device();
        $this->approve($device)->assertOk();
        $this->assertSame($ends, $this->token($device)['expires_at']);
    }

    public function test_the_link_offers_both_sign_ins_to_someone_who_may_not_approve(): void
    {
        $this->roles(['editor' => ['access cp']]);

        $this->actingAs($this->cmsUser('editor@example.com', roles: ['editor']))
            ->get(route('core-web.sync.sign-in', ['code' => 'BCDF-GHJK']))->assertOk()->assertSee('Sign in as Inly staff');
    }

    public function test_a_users_own_impersonation_is_no_staff_login(): void
    {
        $boss = $this->cmsUser('boss@example.com', super: true);
        $this->actingAs($this->cmsUser('client@example.com', super: true))->withSession(['statamic_impersonated_by' => (string) $boss->id()]);

        $device = $this->device();
        $this->approve($device)->assertOk();
        $this->assertFalse($this->token($device)['staff']);
    }

    public function test_the_end_is_the_staff_one_whatever_token_days_says(): void
    {
        config(['core-web.content_sync.token_days' => 1, 'core-web.staff_sign_in.idle_hours' => 72]);
        $this->staffSession(app(StaffAccounts::class)->accountFor(self::ANNA));

        $device = $this->device();
        $this->approve($device)->assertOk();
        $this->assertSame(now()->addHours(72)->toIso8601String(), $this->token($device)['expires_at']);
    }

    public function test_the_clients_own_login_keeps_sliding(): void
    {
        $this->actingAs($this->cmsUser('client@example.com', super: true));

        $device = $this->device();
        $this->approve($device)->assertOk();

        $token = $this->token($device);
        $this->assertFalse($token['staff']);
        $this->travel(20)->days();
        $this->me($token['token'])->assertOk();
        $this->travel(20)->days();
        $this->me($token['token'])->assertOk();
    }

    public function test_a_staff_account_past_its_hours_approves_nothing(): void
    {
        // Signed in some other way (a passkey), so no staff session says when; the account does.
        $this->actingAs(app(StaffAccounts::class)->accountFor(self::ANNA));
        $this->travel(25)->hours();

        $device = $this->device();
        $this->approve($device)->assertRedirect(cp_route('core-web.sync.authorize', ['code' => $device['user_code']]))->assertSessionHas('error');

        $this->postJson('/!/core-web/sync/token', ['device_code' => $device['device_code']])->assertStatus(400)->assertExactJson(['error' => 'authorization_pending']);

        // content:login's link offers the staff sign-in again, not the approval that refuses.
        $this->get($device['verification_uri_complete'])->assertOk()->assertSee('Sign in as Inly staff');
    }

    public function test_the_link_offers_both_sign_ins_and_leads_back_to_the_approval(): void
    {
        $device = $this->device();
        $authorize = cp_route('core-web.sync.authorize');
        $code = $device['user_code'];

        $this->assertSame($authorize, $device['verification_uri']);
        $this->assertSame(route('core-web.sync.sign-in').'?code='.$code, $device['verification_uri_complete']);

        $page = $this->get($device['verification_uri_complete'])->assertOk()->assertHeader('X-Frame-Options', 'DENY')
            ->assertSee($authorize.'?code='.$code)
            ->assertSee(route('core-web.staff-sign-in', ['next' => parse_url($authorize, PHP_URL_PATH).'?code='.$code]));
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));

        $this->get(route('core-web.staff-sign-in', ['next' => parse_url($authorize, PHP_URL_PATH).'?code='.$code]))->assertRedirect();
        $this->assertSame(parse_url($authorize, PHP_URL_PATH).'?code='.$code, session(StaffSignInController::SESSION_REQUEST)['next']);
    }

    public function test_the_link_goes_straight_to_the_approval_for_someone_signed_in(): void
    {
        $this->actingAs($this->cmsUser('client@example.com', super: true))
            ->get(route('core-web.sync.sign-in', ['code' => 'bcdfghjk']))->assertRedirect(cp_route('core-web.sync.authorize', ['code' => 'BCDF-GHJK']));
    }

    public function test_only_a_code_rides_along(): void
    {
        $this->get(route('core-web.sync.sign-in', ['code' => '"><script>x</script>', 'next' => '//evil.test']))->assertOk()
            ->assertDontSee('script>', false)->assertDontSee('evil.test');
        $this->get('/!/core-web/sync/sign-in?code[]=x')->assertOk();
    }

    public function test_without_a_client_at_core_auth_the_link_is_the_approval_itself(): void
    {
        config(['core-web.staff_sign_in.client_secret' => '']);

        $this->assertStringStartsWith(cp_route('core-web.sync.authorize').'?code=', $this->device()['verification_uri_complete']);
        $this->get(route('core-web.sync.sign-in', ['code' => 'BCDF-GHJK']))->assertRedirect(cp_route('core-web.sync.authorize', ['code' => 'BCDF-GHJK']));
    }

    public function test_content_login_says_when_a_staff_login_ends(): void
    {
        $ends = now()->addHours(24);
        Sleep::fake();
        Process::fake();
        $this->fakeLoginEndpoints(Http::response(['token' => 'cws_staff_'.str_repeat('a', 48), 'expires_at' => $ends->toIso8601String(), 'staff' => true, 'user' => ['name' => 'Anna', 'email' => 'anna@inly.se']]));
        Http::fake(fn (Request $request) => $this->loginAnswer($request));

        $this->artisan('content:login', ['--no-interaction' => true])
            ->expectsOutputToContain('You signed in as Inly staff, so this login ends '.$ends->format('Y-m-d H:i'))
            ->assertSuccessful();
    }

    public function test_an_ended_login_to_another_site_is_not_called_this_ones(): void
    {
        RemoteSite::store('https://other.test', 'cws_'.str_repeat('a', 48), ['name' => 'Anna', 'email' => 'anna@inly.se'], now()->subHour()->toIso8601String());

        $this->artisan('content:pull', ['--no-interaction' => true])->expectsOutputToContain('This machine is not signed in to https://remote.test')->assertFailed();
    }

    public function test_a_command_says_that_the_login_ended(): void
    {
        RemoteSite::store('https://remote.test', 'cws_staff_'.str_repeat('a', 48), ['name' => 'Anna', 'email' => 'anna@inly.se'], now()->subHour()->toIso8601String());

        $this->artisan('content:pull', ['--no-interaction' => true])
            ->expectsOutputToContain('This machine\'s login to https://remote.test ended '.now()->subHour()->format('Y-m-d H:i'))
            ->assertFailed();

        Http::fake(['*' => Http::response(['message' => 'Down'], 503)]);
        $this->artisan('content:pull')->expectsOutputToContain('; signing in again.')->assertFailed();
    }
}
