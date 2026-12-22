# Staff sign-in

`features.staff_sign_in` lets Inly's own people into a site's control panel
through core-auth, the OpenID provider Core's developer
sign-in uses. Only Inly's people with Core access get in: anyone who may
run `core login` (the `cli` grant), or who holds the `developer` grant for
the site or for every site. It sits beside the site's own sign-in (Statamic's
login, or [CMS sign-in](cms-sign-in.md)) and changes neither.

```php
return ['features' => ['staff_sign_in' => true]];
```

The site also needs its client at core-auth: `CORE_SIGN_IN_CLIENT_ID`
(`instance:<website>`) and `CORE_SIGN_IN_SECRET`, with the callback below
registered for it on every hostname of the site. Without both values the
start route answers 503. A person starts at the start route.

| Step | Request | Checks |
|---|---|---|
| Start | `GET /!/core-web/staff-sign-in?next=<path>` redirects to `{issuer}/oidc/authorize` | Keeps state, nonce and a PKCE verifier in the session for 30 minutes; `next` only as a path on this site |
| Callback | core-auth sends the browser to `GET /!/core-web/staff-sign-in/callback?code=…&state=…`, on the host it started from | The state is the session's and is spent; the code is redeemed at `{issuer}/oidc/token` on the site's client (HTTP Basic) with the verifier |
| id_token | ES256, checked against `{issuer}/oidc/jwks` (cached 10 minutes, read again for an unknown key at most once a minute) | `iss`, `aud` = the client id, `exp`, `nbf`, `iat`, the session's nonce; a `staff:` subject, `email_verified`, and `cli` or `developer` in `inly_grants` (or `inly_role` = `developer`, which core-auth sent before `inly_grants`) |

Both routes are in `web` and throttled (`staff_sign_in.rate_limit` a minute
from one address), and every answer is `Cache-Control: no-store`. A refusal
is a plain-text page saying why. Each sign-in is logged with the person's
subject, address and IP, and each refusal the controller makes as a warning.
A code core-auth answers with `invalid_grant` asks the
person to start again; any other failure at core-auth, a wrong client
secret included, is a 503 logged as an error.

**Getting there.** Core Cloud's **Sign in to CMS** opens the start route.
The site offers two ways in that clients do not see. `<cp>/inly` (on most
sites `/admin/inly`) redirects to the start route; it sits under the CP's
route, so it cannot take a page from the site, and it answers before the CP's
sign-in check. On Statamic's login page, an address at one of
`staff_sign_in.email_domains` (`inly.se`) hides the password and the other
rows of the form and shows **Continue with Core Cloud**, which opens the start
route, as pressing Enter in the address field then does; the "Forgot
password?" link is hidden with them. A browser that has
signed in as staff before carries `core_web_staff_browser` (a year, not
httpOnly or encrypted, naming no one and granting nothing), and its login page shows
**Sign in with Core Cloud** without typing anything. The page is Statamic's
Vue page, so a script core-web adds to every CP page (`Statamic::inlineScript`)
waits for the login form and adds to it, finding its rows from their inputs.
With CMS sign-in on, the login page is Core's (unless
`cms_sign_in.local_password_sign_in` restores it with `APP_ENV=local`) and none of this shows there;
`<cp>/inly` still works.

**Which account.** On Statamic Pro each person gets a super account of their
own, stamped with their core-auth subject (`core_web_staff_sub`) and holding
no password; an address change at core-auth follows to it. An account at
the same address that staff sign-in did not make, the client's or Core's, is
never taken over: the sign-in is refused (409). Core login access (`cli`) is
granted on every site at once, so a `cli` holder gets this super account on
every website with staff sign-in; taking the grant away ends it at their
next sign-in. On Solo, which allows one
account, everyone signs into the site's one account as it is, changing
nothing on it; a site with no account gets one made as on Pro, and a site
holding more than one is refused.

An account staff sign-in makes gets an id worked out from the person's
subject, the same each time, so a person whose account was deleted and made
again still holds the drafts and proposals they left. A `users` table whose
ids are not uuids numbers its accounts as it does, and there they do not. Nor
do they hold a draft Statamic saved anew while the account was gone, as it
does without a user when an asset in it is renamed.

**How long.** A session staff sign-in started ends `session_hours` (8) after
the sign-in, however active it stays, also while it impersonates another
user. A session impersonating a user is signed out when the impersonator's
account no longer exists. An account it made is deleted once nobody has signed into it for
`idle_hours` (24), by `core-web:prune-staff-accounts` (every six hours,
`prune_schedule`, since on Laravel Cloud each run wakes the app), so a
person who loses the grant loses the account within about 30 hours. Signing in another way
(a password set through Statamic's reset, on a site without CMS sign-in)
does not count as a staff sign-in, so it does not keep the account. A
machine they signed in with `content:login` stops within the same time, and
the login page leads staff to this sign-in
([Content pull](content-pull.md), **Inly staff**). A passkey added to such an
account stays in the person's authenticator after the account is deleted.
Signing in with it then answers why (422) instead of Statamic's "Server
Error". Where users live in a database table with uuid ids (as on Laravel
Cloud) the passkey is kept beside the account, so signing in as Inly staff
again (Core Cloud's **Sign in to CMS** links here) makes the account under
the same id and the passkey works again. Where users are files the passkey is
deleted with the account: after signing in as Inly staff, remove it from the
authenticator and add a new one. A passkey made on an account before v0.58.0,
or on any account staff sign-in did not make, names an id that never comes
back, and its answer says to remove it. With
CMS sign-in on, the accounts staff sign-in made resolve beside Core's own.

Where users live in the database (on Laravel Cloud), the `users` table needs
a column for each key staff sign-in stores on an account:
`core_web_staff_sub` and `core_web_staff_signed_in_at`. The feature brings a
migration that adds them, run by the site's own `php artisan migrate` (the
Cloud deploy's included): it adds only the columns the table of the CP
guard's user model lacks, whenever that table exists. It does nothing where
there is no such table yet, so a site that creates that table in a migration
dated after it adds the two columns there itself.

On Solo the one account is the client's, so whatever a staff session saves
is saved as that account, and the sign-in skips that account's own two-step
or passkey sign-in. An account staff sign-in made there takes the site's one
seat until the sweep deletes it.
