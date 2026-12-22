<?php

namespace Inly\CoreWeb\Tests\Feature;

use Illuminate\Support\Facades\File;
use Inly\CoreWeb\Mail\TestSenderEmail;
use Inly\CoreWeb\Tests\TestCase;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Form;
use Statamic\Facades\Site;
use Statamic\Forms\SendEmail;

/** A form submission from Inly's own address goes back to the tester, never to the client. */
class TestSenderEmailTest extends TestCase
{
    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scratch = sys_get_temp_dir().'/core-web-test-senders-'.uniqid();
        config(['mail.default' => 'array', 'mail.from.address' => 'site@transactional.inly.dev', 'statamic.forms.forms' => $this->scratch.'/forms']);
        Blueprint::setDirectory($this->scratch.'/blueprints');
        Blueprint::make('contact')->setNamespace('forms')->setContents(['fields' => [
            ['handle' => 'name', 'field' => ['type' => 'text']],
            ['handle' => 'e_post', 'field' => ['type' => 'text', 'input_type' => 'email']],
            ['handle' => 'message', 'field' => ['type' => 'textarea']],
            ['handle' => 'colleague', 'field' => ['type' => 'text', 'input_type' => 'email']],
        ]])->save();
        Form::make('contact')->title('Contact')->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);
        parent::tearDown();
    }

    /** @return list<array{to: list<string>, cc: list<string>, bcc: list<string>}> */
    private function send(array $data, array $config = []): array
    {
        app('mailer')->getSymfonyTransport()->flush();
        $submission = Form::find('contact')->makeSubmission()->data($data);
        $job = config('statamic.forms.send_email_job');
        (new $job($submission, Site::default(), ['to' => 'info@client.example', 'cc' => 'boss@client.example', 'bcc' => 'archive@client.example', ...$config]))->handle();

        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($sent) => [
            'to' => array_map(fn ($a) => $a->getAddress(), $sent->getOriginalMessage()->getTo()),
            'cc' => array_map(fn ($a) => $a->getAddress(), $sent->getOriginalMessage()->getCc()),
            'bcc' => array_map(fn ($a) => $a->getAddress(), $sent->getOriginalMessage()->getBcc()),
        ])->values()->all();
    }

    /** @return list<list<string>> the `to` of every email a real form POST sent */
    private function submitForm(string $address): array
    {
        config(['queue.default' => 'sync']);
        Form::find('contact')->email([
            ['to' => 'info@client.example', 'cc' => 'boss@client.example', 'subject' => 'New message'],
            ['to' => '{{ e_post }}', 'subject' => 'Thanks for your message'],
        ])->save();
        app('mailer')->getSymfonyTransport()->flush();

        $this->post(route('statamic.forms.submit', 'contact'), ['name' => 'Anna', 'e_post' => $address])->assertRedirect();

        return app('mailer')->getSymfonyTransport()->messages()
            ->map(fn ($sent) => array_map(fn ($a) => $a->getAddress(), [...$sent->getOriginalMessage()->getTo(), ...$sent->getOriginalMessage()->getCc()]))
            ->values()->all();
    }

    public function test_a_tester_s_form_post_mails_only_the_tester(): void
    {
        $this->assertSame([['anna@inly.se'], ['anna@inly.se']], $this->submitForm('anna@inly.se'));
    }

    public function test_a_visitor_s_form_post_mails_the_company_and_the_visitor(): void
    {
        $this->assertSame([['info@client.example', 'boss@client.example'], ['kund@example.com']], $this->submitForm('kund@example.com'));
    }

    public function test_core_web_sends_statamic_s_form_emails(): void
    {
        $this->assertSame(TestSenderEmail::class, config('statamic.forms.send_email_job'));
    }

    public function test_a_submission_from_a_test_sender_goes_to_the_tester_alone(): void
    {
        $this->assertSame([['to' => ['Anna@Inly.se'], 'cc' => [], 'bcc' => []]], $this->send(['name' => 'Anna', 'e_post' => 'Anna@Inly.se']));
    }

    public function test_a_visitor_s_submission_goes_to_the_form_s_recipients(): void
    {
        $this->assertSame([['to' => ['info@client.example'], 'cc' => ['boss@client.example'], 'bcc' => ['archive@client.example']]], $this->send(['e_post' => 'kund@example.com']));
    }

    public function test_only_an_address_field_and_the_whole_domain_count(): void
    {
        // A test address typed into another field, or a domain that only ends the same, is a visitor's.
        $this->assertSame(['info@client.example'], $this->send(['message' => 'anna@inly.se', 'e_post' => 'kund@example.com'])[0]['to']);
        $this->assertSame(['info@client.example'], $this->send(['e_post' => 'anna@notinly.se'])[0]['to']);
        // Only the first address field is the visitor's own.
        $this->assertSame(['info@client.example'], $this->send(['e_post' => 'kund@example.com', 'colleague' => 'anna@inly.se'])[0]['to']);
        $this->assertSame(['anna@inly.se'], $this->send(['e_post' => "anna@inly.se\n"])[0]['to']);
    }

    public function test_an_address_that_is_not_plain_goes_to_the_form_s_recipients(): void
    {
        // Laravel's email rule accepts a quoted local part; Statamic would split `to` on its commas or parse it as Antlers.
        foreach (['"x,victim@evil.example,"@inly.se', '{{site_url}}@inly.se', 'anna @inly.se', 'anna@inly.se, victim@evil.example', 'victim%evil.example@inly.se', "x@evil.example\nanna@inly.se"] as $address) {
            $this->assertSame([['to' => ['info@client.example'], 'cc' => ['boss@client.example'], 'bcc' => ['archive@client.example']]], $this->send(['e_post' => $address]), $address);
        }
    }

    public function test_the_queued_job_keeps_the_tester(): void
    {
        $submission = Form::find('contact')->makeSubmission()->data(['e_post' => 'anna@inly.se']);
        $job = unserialize(serialize(new TestSenderEmail($submission, Site::default(), ['to' => 'info@client.example'])));
        app('mailer')->getSymfonyTransport()->flush();
        $job->handle();

        $this->assertSame('anna@inly.se', app('mailer')->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public function test_a_single_address_can_be_a_test_sender(): void
    {
        config(['core-web.mail.test_senders' => ['qa@example.com']]);

        $this->assertSame(['qa@example.com'], $this->send(['e_post' => 'qa@example.com'])[0]['to']);
        $this->assertSame(['info@client.example'], $this->send(['e_post' => 'anna@inly.se'])[0]['to']);
    }

    public function test_a_site_s_own_mail_block_keeps_the_default_senders(): void
    {
        config(['core-web.mail' => ['from' => ['local_part' => 'acme']]]);

        $this->assertSame(['anna@inly.se'], $this->send(['e_post' => 'anna@inly.se'])[0]['to']);
    }

    public function test_no_test_senders_or_a_site_s_own_job_leave_statamic_s_job(): void
    {
        config(['statamic.forms.send_email_job' => SendEmail::class, 'core-web.mail.test_senders' => []]);
        TestSenderEmail::apply($this->app);
        $this->assertSame(SendEmail::class, config('statamic.forms.send_email_job'));

        config(['statamic.forms.send_email_job' => 'App\\Jobs\\SendFormEmail', 'core-web.mail.test_senders' => ['@inly.se']]);
        TestSenderEmail::apply($this->app);
        $this->assertSame('App\\Jobs\\SendFormEmail', config('statamic.forms.send_email_job'));
    }
}
