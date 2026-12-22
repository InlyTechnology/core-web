<?php

namespace Inly\CoreWeb\Mail;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Arr;
use Statamic\Contracts\Forms\Submission;
use Statamic\Forms\SendEmail;

/**
 * Statamic's form email job (`statamic.forms.send_email_job`), except that a
 * submission made from one of `core-web.mail.test_senders` goes to that
 * address alone: testing a form on a live site never reaches the client.
 */
class TestSenderEmail extends SendEmail
{
    /** Puts this job in Statamic's place, unless the site names a job of its own or no test senders. */
    public static function apply(Application $app): void
    {
        $config = $app['config'];

        if (self::senders() === [] || ltrim((string) $config->get('statamic.forms.send_email_job'), '\\') !== SendEmail::class) {
            return;
        }

        $config->set('statamic.forms.send_email_job', self::class);
    }

    public function handle()
    {
        if ($tester = self::testerOf($this->submission)) {
            $this->config = [...Arr::except($this->config, ['cc', 'bcc']), 'to' => $tester];
        }

        parent::handle();
    }

    /**
     * The visitor's address, the form's first `input_type: email` field, when
     * it is a test sender. Only the first: a second address field (a
     * colleague's) is someone else's.
     */
    public static function testerOf(Submission $submission): ?string
    {
        $senders = self::senders();

        if ($senders === []) {
            return null;
        }

        foreach ($submission->form()->blueprint()->fields()->all() as $handle => $field) {
            if (($field->config()['input_type'] ?? null) !== 'email') {
                continue;
            }

            $value = $submission->get($handle);
            $address = is_string($value) ? trim($value) : '';

            return $address !== '' && self::isTestSender($address, $senders) ? $address : null;
        }

        return null;
    }

    /**
     * Only a plain address: the email's `to` is parsed as Antlers and split on
     * commas, so a quoted local part (`"x,victim@example.com,"@inly.se`), which
     * Laravel's `email` rule accepts, would mail whoever the visitor names.
     *
     * @param  list<string>  $senders  `@domain` for a whole domain, or one address
     */
    private static function isTestSender(string $address, array $senders): bool
    {
        if (preg_match('/^[a-z0-9._+\-]+@[a-z0-9.\-]+\z/i', $address) !== 1) {
            return false;
        }

        $address = mb_strtolower($address);

        foreach ($senders as $sender) {
            $sender = mb_strtolower(trim($sender));
            $matches = str_starts_with($sender, '@') ? str_ends_with($address, $sender) : $address === $sender;

            if ($matches && filter_var($address, FILTER_VALIDATE_EMAIL)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function senders(): array
    {
        // A site's own `mail` block replaces the package's whole key, so one that names only `from` keeps the default.
        $senders = config('core-web.mail.test_senders') ?? (require __DIR__.'/../../config/core-web.php')['mail']['test_senders'];

        return array_values(array_filter((array) $senders, fn (mixed $sender): bool => is_string($sender) && trim($sender) !== ''));
    }
}
