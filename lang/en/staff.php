<?php

return [
    'not_configured' => 'Staff sign-in is not set up on this site: Core Cloud sets CORE_SIGN_IN_CLIENT_ID and CORE_SIGN_IN_SECRET.',
    'start_again' => 'This sign-in expired or did not come from here. Start again from Core Cloud.',
    'refused_by_core_auth' => 'core-auth did not sign you in: :reason',
    'core_auth_unavailable' => 'core-auth could not be reached to finish the sign-in. Try again in a minute.',
    'not_a_developer' => 'Only Inly people holding the developer grant for this site can sign in here.',
    'no_account' => 'There is no account this sign-in may use: :email belongs to an account staff sign-in did not make, or the site holds more than one account on Statamic Solo.',
    'pruned' => 'Deleted :count idle staff account(s).',
];
