<?php

namespace Inly\CoreWeb\Tests\Feature;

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

    /** CMS sign-in refuses every passkey sign-in before it reaches Statamic, so nothing here answers 500. */
    public function test_a_passkey_whose_account_the_sweep_deleted_says_why(): void
    {
        $this->postJson($this->cp('auth/passkeys'), ['response' => ['userHandle' => 'YQ']])->assertForbidden();
        $this->postJson('/!/auth/passkeys/auth', ['response' => ['userHandle' => 'YQ']])->assertForbidden();
    }

    public function test_where_passkeys_outlive_accounts_the_sweep_leaves_one_that_works_again(): void
    {
        $this->markTestSkipped('CMS sign-in refuses every passkey sign-in: see the test above.');
    }

    public function test_a_passkey_no_longer_on_its_account_says_why(): void
    {
        $this->markTestSkipped('CMS sign-in refuses every passkey sign-in: see the test above.');
    }

    #[DataProvider('handlesLeftToStatamic')]
    public function test_any_other_passkey_sign_in_goes_on_to_statamic(string $handle): void
    {
        $this->postJson($this->cp('auth/passkeys'), ['response' => ['userHandle' => $handle]])->assertForbidden();
    }
}
