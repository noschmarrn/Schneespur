<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\WeatherMoment;
use App\Events\JobCompleted;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\User;
use App\Models\WeatherSnapshot;
use App\Models\WorkShift;
use App\Services\Extension\FilterRegistry;
use App\Services\NotificationLogService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Nach „Wetter erneut abrufen" war der korrigierte Nachweis nur im System
 * sichtbar; der Kunde behielt die erste Mail. Der Knopf schickt einmal den
 * aktualisierten Nachweis — nie doppelt, nie ohne Bestätigung.
 */
class CorrectedProofTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private Job $job;

    private array $sentTo = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Mail::fake();
        Carbon::setTestNow('2026-01-15 12:00:00');

        $driver = User::create(['name' => 'Fahrer', 'email' => 'proof-driver@test.local', 'password' => Hash::make('x')]);
        $driver->role = UserRole::Driver;
        $driver->save();
        $customer = Customer::create(['name' => 'Aldi', 'email' => 'filiale@kunde.test']);
        $object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Parkplatz', 'notify_recipients' => 'customer', 'auto_notify_email' => true]);
        $shift = WorkShift::create(['user_id' => $driver->id, 'started_at' => '2026-01-15 08:00:00', 'ended_at' => '2026-01-15 10:00:00']);
        $this->job = Job::create([
            'work_shift_id' => $shift->id, 'user_id' => $driver->id, 'customer_id' => $customer->id,
            'customer_object_id' => $object->id, 'type' => 'raumen',
            'started_at' => '2026-01-15 08:10:00', 'ended_at' => '2026-01-15 08:40:00',
        ]);

        // Erste Nachweis-Mail um 09:00.
        Carbon::setTestNow('2026-01-15 09:00:00');
        app(NotificationLogService::class)->logSent($this->job, 'job_completed', 'filiale@kunde.test');
        Carbon::setTestNow('2026-01-15 12:00:00');

        app(FilterRegistry::class)->register('schneespur.job.notification.recipients', function (array $r) {
            $this->sentTo[] = $r;

            return $r;
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function snapshotAt(string $at): void
    {
        WeatherSnapshot::create(['job_id' => $this->job->id, 'moment' => WeatherMoment::End, 'provider' => 'open-meteo', 'temperature' => -3.5, 'fetched_at' => $at]);
    }

    private function admin(): User
    {
        $u = User::where('email', 'proof-admin@test.local')->first();
        if ($u) {
            return $u;
        }
        $u = User::create(['name' => 'Admin', 'email' => 'proof-admin@test.local', 'password' => Hash::make('x')]);
        $u->assignRole('admin');
        $u->dsgvo_informed_at = now();
        $u->confirmed_version = 99;
        $u->save();

        return $u->fresh();
    }

    public function test_button_hidden_without_newer_weather(): void
    {
        $this->snapshotAt('2026-01-15 08:41:00');

        $this->actingAs($this->admin())->get(route('admin.jobs.show', $this->job))->assertOk()
            ->assertDontSee(route('admin.jobs.corrected-proof', $this->job), false);
    }

    public function test_button_shown_after_weather_update(): void
    {
        $this->snapshotAt('2026-01-15 11:00:00');

        $this->actingAs($this->admin())->get(route('admin.jobs.show', $this->job))->assertOk()
            ->assertSee(route('admin.jobs.corrected-proof', $this->job), false)
            ->assertSee('filiale@kunde.test');
    }

    public function test_resend_sends_updated_proof_once(): void
    {
        $this->snapshotAt('2026-01-15 11:00:00');

        $this->actingAs($this->admin())->post(route('admin.jobs.corrected-proof', $this->job), ['confirmed' => '1'])
            ->assertSessionHas('success');
        $this->assertSame([['filiale@kunde.test']], $this->sentTo);
        $this->assertTrue($this->job->notificationLogs()->where('type', 'job_completed_updated')->where('status', 'sent')->exists());

        Carbon::setTestNow('2026-01-15 12:00:05');
        $this->actingAs($this->admin())->post(route('admin.jobs.corrected-proof', $this->job), ['confirmed' => '1'])
            ->assertSessionHas('error', __('job.corrected_proof_not_needed'));
        $this->assertCount(1, $this->sentTo);
    }

    public function test_resend_requires_confirmation(): void
    {
        $this->snapshotAt('2026-01-15 11:00:00');

        $this->actingAs($this->admin())->post(route('admin.jobs.corrected-proof', $this->job))
            ->assertSessionHasErrors('confirmed');
        $this->assertSame([], $this->sentTo);
    }

    public function test_resend_requires_permission(): void
    {
        $this->snapshotAt('2026-01-15 11:00:00');
        $driver = User::where('email', 'proof-driver@test.local')->first();
        $driver->dsgvo_informed_at = now();
        $driver->confirmed_version = 99;
        $driver->save();

        $response = $this->actingAs($driver->fresh())->post(route('admin.jobs.corrected-proof', $this->job), ['confirmed' => '1']);

        $this->assertContains($response->status(), [302, 403]);
        $this->assertSame([], $this->sentTo);
    }

    public function test_does_not_fire_job_completed_event(): void
    {
        $this->snapshotAt('2026-01-15 11:00:00');
        Event::fake([JobCompleted::class]);

        $this->actingAs($this->admin())->post(route('admin.jobs.corrected-proof', $this->job), ['confirmed' => '1']);

        Event::assertNotDispatched(JobCompleted::class);
        $this->assertCount(1, $this->sentTo);
    }

    /** Abschlußreview: Benachrichtigung inzwischen aus → kein Knopf, keine Erfolgsmeldung. */
    public function test_no_resend_when_notifications_were_switched_off(): void
    {
        $this->snapshotAt('2026-01-15 11:00:00');
        $this->job->customerObject->update(['auto_notify_email' => false]);

        $this->actingAs($this->admin())->post(route('admin.jobs.corrected-proof', $this->job), ['confirmed' => '1'])
            ->assertSessionMissing('success')
            ->assertSessionHas('error');
        $this->assertSame([], $this->sentTo);
    }

    /** Abschlußreview: scheitert der Versand (kein sent-Log), darf nicht „verschickt" erscheinen. */
    public function test_failed_delivery_is_reported_as_failure(): void
    {
        $this->snapshotAt('2026-01-15 11:00:00');
        // Der Filter-Haken leert die Liste: der Listener protokolliert dann
        // nur „skipped_no_email" — es entsteht kein sent-Log.
        app(FilterRegistry::class)->register('schneespur.job.notification.recipients', fn () => [], 200);

        $this->actingAs($this->admin())->post(route('admin.jobs.corrected-proof', $this->job), ['confirmed' => '1'])
            ->assertSessionMissing('success')
            ->assertSessionHas('error', __('job.corrected_proof_failed'));
    }

    /** Abschlußreview: ein zweiter Versand, während der erste noch läuft, wird abgewiesen. */
    public function test_concurrent_resend_is_rejected_while_locked(): void
    {
        $this->snapshotAt('2026-01-15 11:00:00');
        $lock = \Illuminate\Support\Facades\Cache::lock('corrected-proof:'.$this->job->id, 60);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs($this->admin())->post(route('admin.jobs.corrected-proof', $this->job), ['confirmed' => '1'])
                ->assertSessionHas('error', __('job.corrected_proof_not_needed'));
        } finally {
            $lock->release();
        }
        $this->assertSame([], $this->sentTo);
    }
}
