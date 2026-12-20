<?php

namespace Tests\Feature\Events;

use App\Enums\JobType;
use App\Enums\UserRole;
use App\Events\GpsPointReceived;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\GpsPoint;
use App\Models\Job;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\JobLifecycleService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class GpsPointReceivedTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $lockFile = storage_path('app/installed.lock');
        if (! file_exists($lockFile)) {
            @mkdir(dirname($lockFile), 0755, true);
            file_put_contents($lockFile, 'test');
        }
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/installed.lock'));
        parent::tearDown();
    }

    private function createDriverWithOwntracks(string $username = 'driver-ot', string $password = 'secret'): User
    {
        $user = User::create([
            'name' => 'Driver User',
            'email' => 'driver@test.local',
            'password' => Hash::make('password'),
            'owntracks_username' => $username,
        ]);
        $user->role = UserRole::Driver;
        // owntracks_password_hash is $hidden (not fillable); set it explicitly like prod does.
        $user->owntracks_password_hash = Hash::make($password);
        $user->save();

        return $user->fresh();
    }

    private function postOwntracks(array $payload, string $username = 'driver-ot', string $password = 'secret'): \Illuminate\Testing\TestResponse
    {
        return $this->call(
            'POST',
            '/api/owntracks',
            [],
            [],
            [],
            [
                'PHP_AUTH_USER' => $username,
                'PHP_AUTH_PW' => $password,
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            json_encode($payload),
        );
    }

    private function postLocation(string $username, string $password, array $payload = []): \Illuminate\Testing\TestResponse
    {
        return $this->postOwntracks(array_merge([
            '_type' => 'location',
            'lat' => 48.5667,
            'lon' => 13.4319,
            'tst' => 1719500000,
            'acc' => 12,
        ], $payload), $username, $password);
    }

    public function test_idle_ping_dispatches_event_without_creating_gps_point(): void
    {
        Event::fake([GpsPointReceived::class]);

        $driver = $this->createDriverWithOwntracks();

        $response = $this->postLocation('driver-ot', 'secret');

        $response->assertOk();

        // Idle behaviour preserved: no GpsPoint persisted when no active job.
        $this->assertSame(0, GpsPoint::count());

        Event::assertDispatched(GpsPointReceived::class, function (GpsPointReceived $e) use ($driver) {
            return $e->user->id === $driver->id
                && abs($e->lat - 48.5667) < 0.00001
                && abs($e->lon - 13.4319) < 0.00001
                && $e->timestamp === 1719500000
                && $e->accuracy === 12
                && $e->activeJob === null;
        });
    }

    public function test_active_ping_dispatches_event_and_creates_gps_point(): void
    {
        Event::fake([GpsPointReceived::class]);

        $driver = $this->createDriverWithOwntracks();

        $customer = Customer::create(['name' => 'Test Customer']);
        $object = CustomerObject::create([
            'customer_id' => $customer->id,
            'name' => 'Test Object',
        ]);

        $service = app(JobLifecycleService::class);
        $service->startShift($driver);
        $job = $service->startJob($driver, $object, JobType::Raumen->value);

        $response = $this->postLocation('driver-ot', 'secret', ['tst' => time()]);

        $response->assertOk();

        $this->assertSame(1, GpsPoint::count());
        $this->assertSame($job->id, GpsPoint::first()->job_id);

        Event::assertDispatched(GpsPointReceived::class, function (GpsPointReceived $e) use ($driver, $job) {
            return $e->user->id === $driver->id && $e->activeJob?->id === $job->id;
        });
    }

    public function test_non_location_payload_dispatches_nothing(): void
    {
        Event::fake([GpsPointReceived::class]);

        $this->createDriverWithOwntracks();

        $response = $this->postOwntracks(['_type' => 'transition']);

        $response->assertOk();
        Event::assertNotDispatched(GpsPointReceived::class);
    }

    private function job(User $driver, string $started, ?string $ended, bool $manual = false): Job
    {
        $object = CustomerObject::create([
            'customer_id' => Customer::create(['name' => 'Kunde '.$started])->id,
            'name' => 'Objekt '.$started,
        ]);
        $shift = WorkShift::create(['user_id' => $driver->id, 'started_at' => $started, 'ended_at' => $ended, 'is_manual' => $manual]);

        return Job::create([
            'work_shift_id' => $shift->id,
            'customer_id' => $object->customer_id,
            'customer_object_id' => $object->id,
            'user_id' => $driver->id,
            'type' => JobType::Raumen->value,
            'started_at' => $started,
            'ended_at' => $ended,
            'is_manual' => $manual,
        ]);
    }

    private function ping(string $at): void
    {
        $this->postLocation('driver-ot', 'secret', ['tst' => Carbon::parse($at, 'UTC')->timestamp])->assertOk();
    }

    public function test_late_ping_is_stored_with_the_finished_job_it_was_recorded_in(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        Event::fake([GpsPointReceived::class]);
        $job = $this->job($this->createDriverWithOwntracks(), '2026-12-20 08:00:00', '2026-12-20 08:30:00');

        foreach (['07:59:59', '08:00:00', '08:30:00', '08:30:01'] as $at) {
            $this->ping("2026-12-20 {$at}");
        }

        $this->assertSame(
            [Carbon::parse('2026-12-20 08:00:00', 'UTC')->timestamp, Carbon::parse('2026-12-20 08:30:00', 'UTC')->timestamp],
            $job->gpsPoints()->orderBy('timestamp')->pluck('timestamp')->all(),
        );
        $this->assertSame(2, GpsPoint::count());
        // Vertrag für Module: activeJob ist der laufende Einsatz, nicht der des Punktes.
        Event::assertDispatched(GpsPointReceived::class, 4);
        Event::assertNotDispatched(GpsPointReceived::class, fn ($e) => $e->activeJob !== null);
    }

    public function test_late_ping_does_not_land_at_the_next_customer(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        Event::fake([GpsPointReceived::class]);
        $driver = $this->createDriverWithOwntracks();
        $first = $this->job($driver, '2026-12-20 08:00:00', '2026-12-20 08:30:00');
        $running = $this->job($driver, '2026-12-20 08:30:30', null);

        $this->ping('2026-12-20 08:29:50'); // in der Toleranz vor dem laufenden, aber im ersten Einsatz
        $this->ping('2026-12-20 08:30:10'); // Uhrabweichung kurz vor dem laufenden
        $this->ping('2026-12-20 09:00:00');

        $this->assertSame(1, $first->gpsPoints()->count());
        $this->assertSame(2, $running->gpsPoints()->count());
        Event::assertDispatched(GpsPointReceived::class, fn ($e) => $e->activeJob?->id === $running->id);
        Event::assertNotDispatched(GpsPointReceived::class, fn ($e) => $e->activeJob?->id !== $running->id);
    }

    public function test_ping_from_before_the_running_job_is_not_stored(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $driver = $this->createDriverWithOwntracks();
        $this->job($driver, '2026-12-20 09:00:00', null);

        $this->ping('2026-12-20 08:58:59');

        $this->assertSame(0, GpsPoint::count());
    }

    public function test_ping_is_not_stored_with_a_job_added_afterwards_or_of_another_driver(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $driver = $this->createDriverWithOwntracks();
        $this->job($driver, '2026-12-20 08:00:00', '2026-12-20 08:30:00', manual: true);
        $other = User::create(['name' => 'Andere', 'email' => 'other@test.local', 'password' => 'x']);
        $this->job($other, '2026-12-20 08:10:00', '2026-12-20 08:20:00');

        $this->ping('2026-12-20 08:15:00');

        $this->assertSame(0, GpsPoint::count());
    }

    /** Ohne Netz beendet: die Punkte von danach kamen an, bevor das Ende übertragen war. */
    public function test_offline_end_removes_points_recorded_after_it(): void
    {
        $driver = $this->createDriverWithOwntracks();
        $now = now()->startOfSecond();
        $job = $this->job($driver, $now->copy()->subHour()->toDateTimeString(), null);
        $end = $now->copy()->subMinutes(20);
        foreach ([$end->copy()->subMinutes(5), $end, $end->copy()->addMinutes(10)] as $at) {
            GpsPoint::create(['user_id' => $driver->id, 'job_id' => $job->id, 'lat' => 48.5, 'lon' => 13.4, 'timestamp' => $at->getTimestamp()]);
        }

        app(JobLifecycleService::class)->endJob($driver, at: $end);

        $this->assertSame(2, $job->gpsPoints()->count());
        $this->assertSame($end->getTimestamp(), (int) $job->gpsPoints()->max('timestamp'));
    }

    public function test_redelivered_ping_is_stored_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $this->job($this->createDriverWithOwntracks(), '2026-12-20 09:00:00', null);

        $this->ping('2026-12-20 09:30:00');
        $this->ping('2026-12-20 09:30:00');

        $this->assertSame(1, GpsPoint::count());
    }
}
