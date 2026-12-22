<?php

return [
    'not_configured' => 'Staff sign-in is not set up on this site: it needs CORE_SIGN_IN_CLIENT_ID and CORE_SIGN_IN_SECRET.',
    'start_again' => 'This sign-in expired or did not come from here. Start the sign-in again.',
    'refused_by_core_auth' => 'core-auth did not sign you in: :reason',
    'core_auth_unavailable' => 'core-auth could not be reached to finish the sign-in. Try again in a minute.',
    'not_a_developer' => 'Only Inly people with Core access (core login, or the developer grant for this site or every site) can sign in here.',
    'no_account' => 'There is no account this sign-in may use: :email belongs to an account staff sign-in did not make, or the site holds more than one account on Statamic Solo.',
    'passkey_account_gone' => 'The account this passkey belongs to is no longer on this site. Inly staff: sign in as Inly staff (Core Cloud\'s Sign in to CMS), which brings the account back, and this passkey works again.',
    'passkey_gone_with_account' => 'The account this passkey belonged to is no longer on this site, and the passkey went with it. Inly staff: sign in as Inly staff (Core Cloud\'s Sign in to CMS), then remove this passkey from your device and add a new one.',
    'passkey_account_deleted' => 'The account this passkey belonged to is no longer on this site. Remove this passkey from your device and sign in another way.',
    'passkey_not_on_account' => 'This passkey is no longer on its account. Remove it from your device, sign in another way and add a new one.',
    'sign_in_with_core_cloud' => 'Sign in with Core Cloud',
    'continue_with_core_cloud' => 'Continue with Core Cloud',
    'pruned' => 'Deleted :count idle staff account(s).',
];
