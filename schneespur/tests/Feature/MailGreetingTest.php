<?php

namespace Tests\Feature;

use App\Mail\CustomerReportMail;
use App\Mail\JobCompletedMail;
use App\Mail\PortalCredentialsMail;
use App\Models\Job;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class MailGreetingTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    /** @return array{0: Job, 1: list<\Illuminate\Mail\Mailable>} */
    private function mails(?string $objectContact, ?string $customerContact): array
    {
        $job = $this->job($this->admin());
        $job->customer->update(['name' => 'Hausverwaltung Nord', 'contact_name' => $customerContact, 'locale' => 'de', 'email' => 'k@test.local']);
        $job->customerObject->update(['name' => 'Garage 7', 'contact_name' => $objectContact]);

        return [$job, [
            new JobCompletedMail($job, false),
            new CustomerReportMail($job->customer, Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31'), customerObject: $job->customerObject),
        ]];
    }

    private function assertGreeting(string $name, array $mails): void
    {
        foreach ($mails as $mail) {
            $mail->assertSeeInHtml("Guten Tag {$name},");
            $mail->assertSeeInText("Guten Tag {$name},");
        }
    }

    public function test_greets_the_contact_of_the_object(): void
    {
        $this->assertGreeting('Frau Objekt', $this->mails('Frau Objekt', 'Herr Kunde')[1]);
    }

    public function test_falls_back_to_the_contact_of_the_customer(): void
    {
        $this->assertGreeting('Herr Kunde', $this->mails('', 'Herr Kunde')[1]);
    }

    public function test_falls_back_to_the_customer_never_to_the_object(): void
    {
        $this->assertGreeting('Hausverwaltung Nord', $this->mails(null, '')[1]);
    }

    public function test_portal_credentials_treat_an_empty_contact_as_missing(): void
    {
        [$job] = $this->mails(null, '');

        $this->assertGreeting('Hausverwaltung Nord', [new PortalCredentialsMail($job->customer, 'geheim')]);
    }
}
