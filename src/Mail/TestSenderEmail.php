<?php

namespace Inly\CoreWeb\Mail;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Arr;
use Inly\CoreWeb\CoreWebServiceProvider;
use Statamic\Contracts\Forms\Submission;
use Statamic\Forms\SendEmail;

/**
 * Statamic's form email job (`statamic.forms.send_email_job`), except that a
 * submission from an address listed under Utilities > Form debugging, or in
 * `core-web.mail.test_senders`, goes to that address alone: testing a form on
 * a live site never reaches the client.
 */
class TestSenderEmail extends SendEmail
{
    /** Puts this job in Statamic's place, unless the site names a job of its own. */
    public static function apply(Application $app): void
    {
        $config = $app['config'];

        if (! self::isStatamicsJob($config->get('statamic.forms.send_email_job'))) {
            return;
        }

        $config->set('statamic.forms.send_email_job', self::class);
    }

    /** Whether form emails go through this job, so the listed addresses are used. */
    public static function active(): bool
    {
        return ltrim((string) config('statamic.forms.send_email_job'), '\\') === self::class;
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
        foreach ($submission->form()->blueprint()->fields()->all() as $handle => $field) {
            if (($field->config()['input_type'] ?? null) !== 'email') {
                continue;
            }

            $value = $submission->get($handle);
            $address = is_string($value) ? trim($value) : '';

            return $address !== '' && self::isTestSender($address) ? $address : null;
        }

        return null;
    }

    /**
     * Only a plain address: the email's `to` is parsed as Antlers and split on
     * commas, so a quoted local part (`"x,victim@example.com,"@inly.se`), which
     * Laravel's `email` rule accepts, would mail whoever the visitor names.
     */
    public static function isPlainAddress(string $address): bool
    {
        return preg_match('/^[a-z0-9._+\-]+@[a-z0-9.\-]+\z/i', $address) === 1
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return list<string> `@domain` for a whole domain, or one address */
    public static function configuredSenders(): array
    {
        // A site's own `mail` block replaces the package's whole key, so one that names only `from` keeps the default.
        $senders = config('core-web.mail.test_senders') ?? (require __DIR__.'/../../config/core-web.php')['mail']['test_senders'];

        return array_values(array_filter((array) $senders, fn (mixed $sender): bool => is_string($sender) && trim($sender) !== ''));
    }

    private static function isTestSender(string $address): bool
    {
        if (! self::isPlainAddress($address)) {
            return false;
        }

        $address = mb_strtolower($address);

        foreach (self::configuredSenders() as $sender) {
            $sender = mb_strtolower(trim($sender));

            if (str_starts_with($sender, '@') ? str_ends_with($address, $sender) : $address === $sender) {
                return true;
            }
        }

        return CoreWebServiceProvider::enabled('form_debugging') && FormDebugging::lists($address);
    }

    private static function isStatamicsJob(mixed $job): bool
    {
        return ltrim((string) $job, '\\') === SendEmail::class;
    }
}
