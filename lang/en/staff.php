<?php

return [
    'not_configured' => 'Staff sign-in is not set up on this site: it needs CORE_SIGN_IN_CLIENT_ID and CORE_SIGN_IN_SECRET.',
    'start_again' => 'This sign-in expired or did not come from here. Start the sign-in again.',
    'refused_by_core_auth' => 'core-auth did not sign you in: :reason',
    'core_auth_unavailable' => 'core-auth could not be reached to finish the sign-in. Try again in a minute.',
    'not_a_developer' => 'Only Inly people holding the developer grant for this site can sign in here.',
    'no_account' => 'There is no account this sign-in may use: :email belongs to an account staff sign-in did not make, or the site holds more than one account on Statamic Solo.',
    'passkey_account_gone' => 'The account this passkey belongs to is no longer on this site. Inly staff: sign in through Core Cloud, which brings the account back, and the passkey works again.',
    'pruned' => 'Deleted :count idle staff account(s).',
];
