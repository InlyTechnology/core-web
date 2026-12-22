# Mail sender

Every site sends from `<local part>@<domain>` on the agency transactional
domain, with the site's Resend key restricted to that domain. So the site
commits only its local part in its `config/core-web.php`, and core-web
builds `mail.from.address`. It is always on and needs no feature switch:

```php
'mail' => [
    'from' => [
        'local_part' => env('MAIL_FROM_LOCAL_PART', 'acme'),
    ],
],
```

| Config | Default | Env var that overrides it |
|---|---|---|
| `core-web.mail.from.local_part` | none: without one, `mail.from` is left alone | `MAIL_FROM_LOCAL_PART` |
| `core-web.mail.from.domain` | `transactional.inly.dev` | `MAIL_FROM_DOMAIN` |

core-web fills the address only while `mail.from.address` is unset or
Laravel's stock `hello@example.com`, so `MAIL_FROM_ADDRESS`, or an address
the site's `config/mail.php` commits, still wins. A site's `mail` block keeps
the package's domain when it sets only the local part. Change the domain only
together with the key: Resend refuses a From address on a domain the key is
not restricted to. The sender's name stays Laravel's `MAIL_FROM_NAME`, which
defaults to `APP_NAME`.

## Test submissions

Testing a live site's forms must not reach the client. A Statamic form
submission whose address field (the form's first field with
`input_type: email`) is a test sender is mailed to that address alone: none of
the form's recipients, `cc` or `bcc` get it. Every other submission goes where
the form says. The submission is still stored, so delete a test one under
Forms in the CP. Nobody is a test sender by default.

### Form debugging in the CP

With `features.form_debugging` on, **Utilities > Form debugging** lists the
test senders: add your own address (`name@inly.se`) before testing, and leave
it there or remove it after. The list is the install's, so on a multisite one
entry covers every site. It is kept in the `core_web_form_debug_addresses`
table of each environment's own database, so add the address on the
environment you test (staging's list is not production's). The site's own
`php artisan migrate` creates the table (the deploy's included); until then
the page says so and every submission goes to the form's recipients.

Only users allowed the utility (super users, or a role given **Form
debugging** under Utilities in its permissions) see the page. Listing an
address only ever mails that address its own submissions, so the list cannot
send anyone else's mail to whoever edits it: the cost of a wrong entry is that
the client misses that address's submissions.

### Test senders in code

`core-web.mail.test_senders` adds senders the CP cannot remove, such as a
whole domain. Add it beside `from` in the site's own `mail` block (that block
replaces the package's, so keep its `from` there):

```php
'mail' => [
    'from' => ['local_part' => 'acme'],
    'test_senders' => ['@inly.se'],
],
```

`@domain` matches every address on exactly that domain (not a subdomain, nor
one that only ends the same, such as `@notinly.se`), and an entry without `@`
in front matches one address. Case does not matter, here and in the CP list.

A whole domain trusts whoever types such an address: any visitor can then have
a form mail its content to an address on that domain, which bounces from the
transactional domain if it does not exist, and the client gets no copy of
that submission. The CP list's exact addresses avoid that.

### What counts, and what it covers

Only a plain address counts: one with quotes, commas, spaces or non-ASCII
characters goes to the form's recipients, since the email's `to` would
otherwise reach whoever the visitor names. The tester gets one copy per email
the form sends.

core-web does this by putting `Inly\CoreWeb\Mail\TestSenderEmail` in
`statamic.forms.send_email_job`, Statamic's own job with the recipients
changed. A site that names a job of its own there keeps it, without test
senders. It covers the email Statamic's forms send, nothing else: a webhook
connection, an addon or a listener of the site's own still gets the
submission, and a Core form's entries are Core's.
