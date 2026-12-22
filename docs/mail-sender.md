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
`input_type: email`) is one of `core-web.mail.test_senders` is mailed to that
address alone: none of the
form's recipients, `cc` or `bcc` get it. Every other submission goes where the
form says. The submission is still stored, so delete a test one under Forms
in the CP.

The default is `['@inly.se']`. To turn it off, add `'test_senders' => []`
beside `from` in the site's own `mail` block (that block replaces the
package's, so keep its `from` there):

```php
'mail' => [
    'from' => ['local_part' => 'acme'],
    'test_senders' => [],
],
```

`@domain` matches every address on exactly that domain (not a subdomain, nor
one that only ends the same, such as `@notinly.se`), and an entry without `@`
in front matches one address. Case does not matter. Only a plain address
counts: one with quotes, commas, spaces or non-ASCII characters goes to the
form's recipients, since the email's `to` would otherwise reach whoever the
visitor names. The tester gets one copy per email the form sends. A site's
`mail` block that leaves the key out keeps the default.

Whoever types such an address counts as a tester: any visitor can have a form
mail its content to an `@inly.se` mailbox, which then bounces from the
transactional domain if it does not exist, and the client gets no copy of
that submission.

core-web does this by putting `Inly\CoreWeb\Mail\TestSenderEmail` in
`statamic.forms.send_email_job`, Statamic's own job with the recipients
changed. A site that names a job of its own there keeps it, without test
senders. It covers the email Statamic's forms send, nothing else: a webhook
connection, an addon or a listener of the site's own still gets the
submission, and a Core form's entries are Core's.
