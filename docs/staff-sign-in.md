# Staff sign-in

`features.staff_sign_in` lets Inly's own people into a site's control panel
from Core Cloud, through core-auth, the OpenID provider Core's developer
sign-in uses. Only someone holding the `developer` grant for the site (or
for every site) gets in. It sits beside the site's own sign-in (Statamic's
login, or [CMS sign-in](cms-sign-in.md)) and changes neither.

```php
return ['features' => ['staff_sign_in' => true]];
```

Core Cloud sets the rest on a website it hosts: `CORE_SIGN_IN_CLIENT_ID` (the
site's client at core-auth, `instance:<website>`) and `CORE_SIGN_IN_SECRET`
(a sign-in token: it holds no scope and opens nothing but this sign-in). It
registers the callback on every hostname of the site and links each person
to the start route from the website's page. Without both values the start
route answers 503.

| Step | Request | Checks |
|---|---|---|
| Start | `GET /!/core-web/staff-sign-in?next=<path>` redirects to `{issuer}/oidc/authorize` | Keeps state, nonce and a PKCE verifier in the session for 30 minutes; `next` only as a path on this site |
| Callback | core-auth sends the browser to `GET /!/core-web/staff-sign-in/callback?code=…&state=…`, on the host it started from | The state is the session's and is spent; the code is redeemed at `{issuer}/oidc/token` on the site's client (HTTP Basic) with the verifier |
| id_token | ES256, checked against `{issuer}/oidc/jwks` (cached 10 minutes, read again for an unknown key at most once a minute) | `iss`, `aud` = the client id, `exp`, `nbf`, `iat`, the session's nonce; a `staff:` subject, `email_verified`, and `inly_role` = `developer` |

Both routes are in `web` and throttled (`staff_sign_in.rate_limit` a minute
from one address), and every answer is `Cache-Control: no-store`. A refusal
is a plain-text page saying why. Each sign-in is logged with the person's
subject, address and IP, and each refusal as a warning.

**Which account.** On Statamic Pro each person gets a super account of their
own, stamped with their core-auth subject (`core_web_staff_sub`) and holding
no password; an address change at core-auth follows to it. An account at
the same address that staff sign-in did not make, the client's or Core's, is
never taken over: the sign-in is refused (409). On Solo, which allows one
account, everyone signs into the site's one account as it is, changing
nothing on it; a site with no account gets one made as on Pro, and a site
holding more than one is refused.

**How long.** A session staff sign-in started ends `session_hours` (8) after
the sign-in, however active it stays. An account it made is deleted
`idle_hours` (24) after its last staff sign-in by
`core-web:prune-staff-accounts` (hourly, `prune_schedule`), so a person who
loses the grant loses the account within a day. Signing in another way
(a password set through Statamic's reset, on a site without CMS sign-in)
does not count as a staff sign-in, so it does not keep the account. With
CMS sign-in on, the accounts staff sign-in made resolve beside Core's own.

On Solo the one account is the client's, so whatever a staff session saves
is saved as that account, and an account staff sign-in made there takes the
site's one seat until the sweep deletes it.
