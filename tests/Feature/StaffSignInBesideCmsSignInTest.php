<?php

namespace Inly\CoreWeb\Tests\Feature;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** Staff sign-in on a site whose CP otherwise signs in from Core alone. */
class StaffSignInBesideCmsSignInTest extends StaffSignInTest
{
    protected array $features = ['cms_sign_in', 'staff_sign_in'];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // A Core to send an ended session to.
        $app['config']->set('core-web.client.base_url', 'https://core.test');
    }

    public function test_the_account_it_made_stays_signed_in_where_only_core_accounts_resolve(): void
    {
        $this->signInForTest();

        $this->get($this->cp('collections'))->assertOk();
        $this->assertAuthenticated('web');
    }

    /** The login page is Core's here, so there is no page for the script; the short address still starts staff sign-in. */
    public function test_the_login_page_carries_the_staff_script(): void
    {
        $this->get($this->cp('auth/login'))->assertRedirect();
    }

    /** CMS sign-in refuses every passkey sign-in before it reaches Statamic, so nothing here answers 500 or explains. */
    protected function assertPasskeyAnswer(TestResponse $response, string $key): void
    {
        $response->assertForbidden();
    }

    #[DataProvider('handlesLeftToStatamic')]
    public function test_any_other_passkey_sign_in_goes_on_to_statamic(string $handle): void
    {
        $this->postJson($this->cp('auth/passkeys'), ['response' => ['userHandle' => $handle]])->assertForbidden();
    }
}
