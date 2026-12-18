<?php

namespace Inly\CoreWeb\Tests\Feature;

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
}
