<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Offline erfaßte Aktionen kommen über die Warteschlange mit der Gerätezeit
 * (client_occurred_at, ms). Vorher galt die Zeit, zu der das Handy wieder
 * Netz hatte — Dauer, Stundenpreis und Wetterzeitpunkt waren falsch.
 */
class OfflineTimestampTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    private CustomerObject $object;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Carbon::setTestNow('2026-11-26 10:00:00');

        $this->driver = User::create(['name' => 'Fahrer', 'email' => 'offline-driver@test.local', 'password' => Hash::make('x')]);
        $this->driver->role = UserRole::Driver;
        $this->driver->dsgvo_informed_at = now();
        $this->driver->confirmed_version = 99;
        $this->driver->save();
        $this->driver = $this->driver->fresh();

        $customer = Customer::create(['name' => 'Kunde']);
        $this->object = CustomerObject::create([
            'customer_id' => $customer->id, 'name' => 'Aldi', 'notify_recipients' => 'customer',
            'price_amount_cents' => 6000, 'price_unit' => 'per_hour',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function ms(string $time): int
    {
        return Carbon::parse('2026-11-26 '.$time)->getTimestampMs();
    }

    private function shift(string $from = '08:00:00'): WorkShift
    {
        return WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-11-26 '.$from]);
    }

    private function runningJob(WorkShift $shift, string $from = '09:00:00'): Job
    {
        return Job::create([
            'work_shift_id' => $shift->id, 'user_id' => $this->driver->id,
            'customer_id' => $this->object->customer_id, 'customer_object_id' => $this->object->id,
            'type' => 'raumen', 'started_at' => '2026-11-26 '.$from,
        ]);
    }

    private function send(string $route, array $data = [])
    {
        return $this->actingAs($this->driver)->post(route($route), $data);
    }

    public function test_offline_job_end_uses_device_time(): void
    {
        $job = $this->runningJob($this->shift());

        $this->send('driver.job.end', ['client_occurred_at' => $this->ms('09:30:00')])->assertSessionHas('success');

        $job->refresh();
        $this->assertSame('2026-11-26 09:30:00', $job->ended_at->format('Y-m-d H:i:s'));
        // 30 min zu 60 €/h — nicht 60 min bis zum Sync um 10:00.
        $this->assertSame(3000, $job->price_amount_cents);
    }

    public function test_offline_job_start_uses_device_time(): void
    {
        $this->shift();

        $this->send('driver.job.start', ['customer_object_id' => $this->object->id, 'type' => 'raumen', 'client_occurred_at' => $this->ms('08:45:00')])
            ->assertSessionHas('success');

        $this->assertSame('2026-11-26 08:45:00', Job::firstOrFail()->started_at->format('Y-m-d H:i:s'));
    }

    public function test_job_start_before_shift_is_clamped_to_shift_start(): void
    {
        $this->shift();

        $this->send('driver.job.start', ['customer_object_id' => $this->object->id, 'type' => 'raumen', 'client_occurred_at' => $this->ms('07:30:00')]);

        $this->assertSame('2026-11-26 08:00:00', Job::firstOrFail()->started_at->format('Y-m-d H:i:s'));
    }

    public function test_end_before_start_is_clamped(): void
    {
        $job = $this->runningJob($this->shift());

        $this->send('driver.job.end', ['client_occurred_at' => $this->ms('08:50:00')]);

        $this->assertSame('2026-11-26 09:00:00', $job->fresh()->ended_at->format('Y-m-d H:i:s'));
    }

    public function test_future_device_time_falls_back_to_now(): void
    {
        $job = $this->runningJob($this->shift());

        $this->send('driver.job.end', ['client_occurred_at' => $this->ms('11:00:00')]);

        $this->assertSame('2026-11-26 10:00:00', $job->fresh()->ended_at->format('Y-m-d H:i:s'));
    }

    public function test_online_request_without_field_behaves_as_before(): void
    {
        $job = $this->runningJob($this->shift());

        $this->send('driver.job.end');

        $this->assertSame('2026-11-26 10:00:00', $job->fresh()->ended_at->format('Y-m-d H:i:s'));
    }

    public function test_offline_shift_start_uses_device_time(): void
    {
        $this->send('driver.shift.start', ['client_occurred_at' => $this->ms('07:55:00')])->assertSessionHas('success');

        $this->assertSame('2026-11-26 07:55:00', WorkShift::firstOrFail()->started_at->format('Y-m-d H:i:s'));
    }

    public function test_offline_shift_end_not_before_last_job_end(): void
    {
        $shift = $this->shift();
        $job = $this->runningJob($shift);
        $job->update(['ended_at' => '2026-11-26 09:40:00']);

        $this->send('driver.shift.end', ['client_occurred_at' => $this->ms('09:20:00')])->assertSessionHas('success');

        $this->assertSame('2026-11-26 09:40:00', $shift->fresh()->ended_at->format('Y-m-d H:i:s'));
    }

    public function test_garbage_value_is_rejected_by_validation(): void
    {
        $this->runningJob($this->shift());

        $this->send('driver.job.end', ['client_occurred_at' => 'gestern'])->assertSessionHasErrors('client_occurred_at');
    }

    /** Abschlußreview: ein offline gestarteter Einsatz darf nicht vor dem Ende des vorigen liegen. */
    public function test_job_start_not_before_previous_job_end(): void
    {
        $shift = $this->shift();
        $this->runningJob($shift)->update(['ended_at' => '2026-11-26 09:30:00']);

        $this->send('driver.job.start', ['customer_object_id' => $this->object->id, 'type' => 'raumen', 'client_occurred_at' => $this->ms('09:10:00')]);

        $this->assertSame('2026-11-26 09:30:00', Job::latest('id')->firstOrFail()->started_at->format('Y-m-d H:i:s'));
    }

    /** Abschlußreview: eine neue Schicht darf nicht vor dem Ende der vorigen liegen. */
    public function test_shift_start_not_before_previous_shift_end(): void
    {
        // Innerhalb der vorigen Schicht gilt der Start seit 1.4.0 als Wiederholung (ShiftBreakLifecycleTest).
        WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-11-26 06:00:00', 'ended_at' => '2026-11-26 07:50:00']);

        $this->send('driver.shift.start', ['client_occurred_at' => $this->ms('05:30:00')])->assertSessionHas('success');

        $this->assertSame('2026-11-26 07:50:00', WorkShift::latest('id')->firstOrFail()->started_at->format('Y-m-d H:i:s'));
    }

    /**
     * Review Plan 3: ein nachgesendeter Start, den der Server ablehnt, darf
     * nicht als „synchronisiert" gelten — sonst verschwindet ein geleisteter
     * Einsatz ohne Spur. 422 läßt den Eintrag in der Warteschlange als
     * fehlgeschlagen stehen.
     */
    public function test_rejected_replay_answers_422_instead_of_redirect(): void
    {
        // Keine Schicht → noActiveShift.
        $this->send('driver.job.start', ['customer_object_id' => $this->object->id, 'type' => 'raumen', 'client_occurred_at' => $this->ms('09:00:00')])
            ->assertStatus(422);
        $this->send('driver.job.end', ['client_occurred_at' => $this->ms('09:30:00')])
            ->assertStatus(422);
    }

    public function test_rejected_online_request_still_redirects_with_message(): void
    {
        $this->send('driver.job.end')->assertRedirect()->assertSessionHas('error');
    }

    /** Michael 2026-11-26: ein Tag später synchronisiert — kein über 24 h langer Einsatz. */
    public function test_late_sync_of_job_end_keeps_device_time(): void
    {
        $shift = WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-11-25 08:00:00']);
        $job = Job::create([
            'work_shift_id' => $shift->id, 'user_id' => $this->driver->id,
            'customer_id' => $this->object->customer_id, 'customer_object_id' => $this->object->id,
            'type' => 'raumen', 'started_at' => '2026-11-25 09:00:00',
        ]);

        $this->send('driver.job.end', ['client_occurred_at' => Carbon::parse('2026-11-25 09:40:00')->getTimestampMs()])->assertSessionHas('success');

        $this->assertSame('2026-11-25 09:40:00', $job->fresh()->ended_at->format('Y-m-d H:i:s'));
    }
}
