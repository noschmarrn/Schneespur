<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\JobCompleted;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\JobLifecycleService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Anfahrt/Abfahrt (Julian, Aldi: 10 min gestreut, 30 min Anfahrt). Eigene
 * Spalten — started_at/ended_at sind der Nachweis und bleiben unberührt,
 * der Preis ebenso.
 */
class TravelTimeModelTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $driver;

    private CustomerObject $object;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 10:00:00');
        $this->driver = User::create(['name' => 'Fahrer', 'email' => 'travel@test.local', 'password' => Hash::make('x')]);
        $this->driver->role = UserRole::Driver;
        $this->driver->save();
        $c = Customer::create(['name' => 'Aldi']);
        $this->object = CustomerObject::create(['customer_id' => $c->id, 'name' => 'Filiale', 'notify_recipients' => 'customer',
            'track_travel' => true, 'price_amount_cents' => 6000, 'price_unit' => 'per_hour']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function job(?int $to, ?int $from): Job
    {
        return new Job(['travel_to_minutes' => $to, 'travel_from_minutes' => $from]);
    }

    public function test_summary(): void
    {
        $this->assertNull($this->job(null, null)->travelSummary());
        $this->assertSame(__('job.travel_to', ['minutes' => 30]), $this->job(30, null)->travelSummary());
        $this->assertSame(__('job.travel_from', ['minutes' => 25]), $this->job(null, 25)->travelSummary());
        $this->assertSame(__('job.travel_to', ['minutes' => 30]).__('job.travel_separator').__('job.travel_from', ['minutes' => 25]), $this->job(30, 25)->travelSummary());
        $this->assertSame(__('job.travel_to', ['minutes' => 0]), $this->job(0, null)->travelSummary());
    }

    public function test_end_job_stores_travel_before_job_completed_and_keeps_times_and_price(): void
    {
        WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-11-26 09:00:00']);
        $job = app(JobLifecycleService::class)->startJob($this->driver, $this->object, 'raumen', null, [], Carbon::parse('2026-11-26 09:30:00'));

        $seen = null;
        Event::listen(JobCompleted::class, function (JobCompleted $e) use (&$seen) {
            $seen = [$e->job->travel_to_minutes, $e->job->travel_from_minutes];
        });

        app(JobLifecycleService::class)->endJob($this->driver, null, [], null, null, 30, 25);

        $job->refresh();
        $this->assertSame([30, 25], [$job->travel_to_minutes, $job->travel_from_minutes]);
        $this->assertSame([30, 25], $seen);
        $this->assertSame('2026-11-26 09:30:00', $job->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-26 10:00:00', $job->ended_at->format('Y-m-d H:i:s'));
        // 30 min Arbeit zu 60 €/h — die 55 min An-/Abfahrt zählen nicht.
        $this->assertSame(3000, $job->price_amount_cents);
    }

    public function test_manual_job_stores_travel(): void
    {
        $job = app(JobLifecycleService::class)->createManualJob(
            $this->driver, $this->object, 'raumen',
            Carbon::parse('2026-11-26 07:00:00'), Carbon::parse('2026-11-26 07:20:00'),
            null, null, null, 15, 20,
        );

        $this->assertSame([15, 20], [$job->fresh()->travel_to_minutes, $job->fresh()->travel_from_minutes]);
    }
}
