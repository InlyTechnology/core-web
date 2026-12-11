<?php

namespace Inly\CoreWeb\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inly\CoreWeb\Testing\FakesCore;
use Inly\CoreWeb\Tests\CmsSignInTestCase;
use Statamic\Facades\User;

/**
 * Signing out of the CP signs out of Core too, or the next visit to the login
 * page would come straight back signed in as the same person.
 */
class CpSignOutTest extends CmsSignInTestCase
{
    use FakesCore;

    private const SIGN_OUT_LINK = 'https://core.test/api/app/cms-sso/client/sign-out-link';

    private const CORE_SIGN_OUT = 'https://core.test/sso/cms/sign-out?expires=1&nonce=n&user=7&signature=s';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_the_cp_logout_sends_the_browser_through_core_s_sign_out_link(): void
    {
        $this->fakeCore(['core.test/api/app/cms-sso/client/sign-out-link' => Http::response(['url' => self::CORE_SIGN_OUT])]);
        $user = $this->provisioned('editor@example.com', '7');

        $this->actingAs($user, 'web')->get($this->cp('auth/logout'))->assertRedirect(self::CORE_SIGN_OUT);

        $this->assertGuest('web');
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === self::SIGN_OUT_LINK
            && $request->method() === 'POST'
            && $request['user_id'] === '7'
            && $request['return'] === '/sso/cms?site=production');
    }

    public function test_the_cp_s_own_sign_out_button_goes_through_core_s_sign_out_link(): void
    {
        $this->fakeCore(['core.test/api/app/cms-sso/client/sign-out-link' => Http::response(['url' => self::CORE_SIGN_OUT])]);
        $user = $this->provisioned('editor@example.com', '7');

        // What the user menu's Sign out links to.
        $this->actingAs($user, 'web')
            ->get($this->cp('auth/logout').'?'.http_build_query(['redirect' => $this->cp('auth/login')]))
            ->assertRedirect(self::CORE_SIGN_OUT);

        $this->assertGuest('web');
    }

    public function test_a_staging_cms_asks_to_return_to_itself(): void
    {
        config(['core-web.cms_sign_in.site' => 'staging']);
        $this->fakeCore(['core.test/api/app/cms-sso/client/sign-out-link' => Http::response(['url' => self::CORE_SIGN_OUT])]);
        $user = $this->provisioned('editor@example.com', '7');

        $this->actingAs($user, 'web')->get($this->cp('auth/logout'));

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === self::SIGN_OUT_LINK && $request['return'] === '/sso/cms?site=staging');
    }

    public function test_a_core_that_cannot_answer_leaves_statamic_s_own_logout(): void
    {
        $this->fakeCore(['core.test/api/app/cms-sso/client/sign-out-link' => fn () => throw new ConnectionException('Connection refused')]);
        $user = $this->provisioned('editor@example.com', '7');

        $location = $this->actingAs($user, 'web')->get($this->cp('auth/logout'))->assertRedirect()->headers->get('Location');

        $this->assertGuest('web');
        $this->assertStringNotContainsString('core.test', (string) $location);
    }

    public function test_a_core_without_the_route_leaves_statamic_s_own_logout(): void
    {
        Log::spy();
        $this->fakeCore();
        $user = $this->provisioned('editor@example.com', '7');

        $location = $this->actingAs($user, 'web')->get($this->cp('auth/logout'))->assertRedirect()->headers->get('Location');

        $this->assertStringNotContainsString('core.test', (string) $location);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_a_link_to_anywhere_but_this_site_s_core_is_not_followed(): void
    {
        Log::spy();
        $this->fakeCore(['core.test/api/app/cms-sso/client/sign-out-link' => Http::response(['url' => 'https://core.test.evil.example/sso/cms/sign-out'])]);
        $user = $this->provisioned('editor@example.com', '7');

        $location = $this->actingAs($user, 'web')->get($this->cp('auth/logout'))->assertRedirect()->headers->get('Location');

        $this->assertStringNotContainsString('evil.example', (string) $location);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_an_account_core_did_not_provision_asks_core_for_nothing(): void
    {
        $this->fakeCore();
        $user = User::make()->email('local@example.com')->makeSuper();
        $user->save();

        $this->actingAs($user, 'web')->get($this->cp('auth/logout'))->assertRedirect();

        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'sign-out-link'));
    }
}
