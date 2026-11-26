<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\JobCompleted;
use App\Jobs\SendCustomerReportEmail;
use App\Listeners\SendJobCompletedNotification;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\Extension\FilterRegistry;
use App\Services\Notification\NotificationRecipients;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Das Feld „Benachrichtigungs-E-Mail" am Objekt wurde erfaßt und gespeichert,
 * aber an drei Stellen (Nachweis-Mail, Bericht-Mail, deren Vorprüfung) nie
 * gelesen — verschickt wurde an die Kontaktadresse.
 */
class ObjectNotificationEmailTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private Customer $customer;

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

    private function object(array $overrides = []): CustomerObject
    {
        $this->customer = Customer::create([
            'name' => 'Hausverwaltung Donaublick',
            'email' => 'kunde@kunde.test',
        ]);

        return CustomerObject::create(array_merge([
            'customer_id' => $this->customer->id,
            'name' => 'Wohnanlage',
            'notify_recipients' => 'object',
            'auto_notify_email' => true,
            'contact_email' => 'kontakt@objekt.test',
            'notification_email' => 'nachweis@objekt.test',
        ], $overrides));
    }

    public function test_object_mode_uses_notification_email(): void
    {
        $object = $this->object();

        $this->assertSame(['nachweis@objekt.test'], NotificationRecipients::forObject($object, $this->customer));
    }

    public function test_object_mode_falls_back_to_contact_email(): void
    {
        $object = $this->object(['notification_email' => null]);

        $this->assertSame(['kontakt@objekt.test'], NotificationRecipients::forObject($object, $this->customer));
    }

    public function test_object_mode_treats_empty_string_as_missing(): void
    {
        $object = $this->object();
        DB::table('customer_objects')->where('id', $object->id)->update(['notification_email' => '']);

        $this->assertSame(['kontakt@objekt.test'], NotificationRecipients::forObject($object->fresh(), $this->customer));
    }

    public function test_both_mode_sends_customer_and_notification_email(): void
    {
        $object = $this->object(['notify_recipients' => 'both']);

        $this->assertSame(
            ['kunde@kunde.test', 'nachweis@objekt.test'],
            NotificationRecipients::forObject($object, $this->customer),
        );
    }

    public function test_without_object_the_customer_address_is_used(): void
    {
        $this->object();

        $this->assertSame(['kunde@kunde.test'], NotificationRecipients::forObject(null, $this->customer));
    }

    public function test_job_completed_listener_addresses_notification_email(): void
    {
        $object = $this->object();
        $driver = User::create(['name' => 'Fahrer', 'email' => 'f@test.local', 'password' => Hash::make('x')]);
        $driver->role = UserRole::Driver;
        $driver->save();
        $shift = WorkShift::create(['user_id' => $driver->id, 'started_at' => now()->subHour(), 'ended_at' => now()]);
        $job = Job::create([
            'work_shift_id' => $shift->id,
            'user_id' => $driver->id,
            'customer_id' => $this->customer->id,
            'customer_object_id' => $object->id,
            'type' => 'raumen',
            'started_at' => now()->subHour(),
            'ended_at' => now(),
        ]);

        // Der Filter-Haken sieht die aufgelöste Liste; ein leeres Ergebnis
        // beendet den Listener vor PDF und Versand.
        $seen = null;
        app(FilterRegistry::class)->register('schneespur.job.notification.recipients', function (array $r) use (&$seen) {
            $seen = $r;

            return [];
        });

        app(SendJobCompletedNotification::class)->handle(new JobCompleted($job, true));

        $this->assertSame(['nachweis@objekt.test'], $seen);
    }

    public function test_report_email_accepts_object_with_only_notification_email(): void
    {
        Queue::fake();
        $object = $this->object(['contact_email' => null]);
        // Ohne Kundenadresse bleibt allein die Benachrichtigungs-E-Mail am
        // Objekt — die alte Vorprüfung kannte sie nicht und lehnte ab.
        $this->customer->update(['email' => null]);
        $admin = User::create(['name' => 'Admin', 'email' => 'a@test.local', 'password' => Hash::make('x')]);
        $admin->role = UserRole::Admin;
        $admin->dsgvo_informed_at = now();
        $admin->confirmed_version = 99;
        $admin->save();

        $this->actingAs($admin->fresh())
            ->post(route('admin.overview.customer-report.email'), [
                'customer_id' => $this->customer->id,
                'customer_object_id' => $object->id,
                'from' => '2026-01-01',
                'to' => '2026-01-31',
            ])
            ->assertSessionHas('success');

        Queue::assertPushed(SendCustomerReportEmail::class);
    }
}
