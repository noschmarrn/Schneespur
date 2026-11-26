<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\WeatherMoment;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\GpsPoint;
use App\Models\Job;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\JobLifecycleService;
use App\Services\Weather\WeatherDispatcher;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Hat das Objekt keine Koordinaten, holte der Start nie Wetter — das Ende
 * fiel schon immer auf den letzten GPS-Punkt zurück, der Start nicht.
 */
class StartWeatherGpsFallbackTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Carbon::setTestNow('2026-01-15 10:00:00');
        $this->dispatcher = $this->spy(WeatherDispatcher::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function driver(): User
    {
        $u = User::create(['name' => 'Fahrer', 'email' => 'gps-driver@test.local', 'password' => Hash::make('x')]);
        $u->role = UserRole::Driver;
        $u->save();

        return $u;
    }

    private function runningJob(User $driver, bool $objectCoordinates): Job
    {
        $c = Customer::create(['name' => 'Kunde']);
        $o = CustomerObject::create(['customer_id' => $c->id, 'name' => 'Objekt', 'notify_recipients' => 'customer']
            + ($objectCoordinates ? ['lat' => 48.57, 'lon' => 13.46] : []));
        WorkShift::create(['user_id' => $driver->id, 'started_at' => '2026-01-15 08:00:00']);

        return app(JobLifecycleService::class)->startJob($driver, $o, 'raumen');
    }

    private function gps(Job $job, float $lat, float $lon, string $at): void
    {
        GpsPoint::create(['user_id' => $job->user_id, 'job_id' => $job->id, 'lat' => $lat, 'lon' => $lon, 'timestamp' => Carbon::parse($at)->timestamp]);
    }


    public function test_end_job_fetches_start_weather_from_first_gps_point(): void
    {
        $driver = $this->driver();
        $job = $this->runningJob($driver, false);
        $this->gps($job, 48.2, 13.2, '2026-01-15 10:20:00');
        $this->gps($job, 48.1, 13.1, '2026-01-15 10:05:00');
        Carbon::setTestNow('2026-01-15 10:30:00');

        app(JobLifecycleService::class)->endJob($driver);

        $this->dispatcher->shouldHaveReceived('dispatch')
            ->withArgs(fn ($id, $moment, $lat, $lon, $at = null) => $id === $job->id
                && $moment === WeatherMoment::Start
                && abs($lat - 48.1) < 1e-6 && abs($lon - 13.1) < 1e-6
                && $at instanceof CarbonInterface && $at->equalTo($job->started_at))
            ->once();
    }

    public function test_object_with_coordinates_does_not_fetch_start_twice(): void
    {
        $driver = $this->driver();
        $job = $this->runningJob($driver, true);
        $this->gps($job, 48.1, 13.1, '2026-01-15 10:05:00');

        app(JobLifecycleService::class)->endJob($driver);

        $this->dispatcher->shouldHaveReceived('dispatch')
            ->withArgs(fn ($id, $moment) => $moment === WeatherMoment::Start)
            ->once();
    }

    public function test_no_coordinates_and_no_gps_ends_cleanly(): void
    {
        $driver = $this->driver();
        $job = $this->runningJob($driver, false);

        app(JobLifecycleService::class)->endJob($driver);

        $this->assertNotNull($job->fresh()->ended_at);
        $this->dispatcher->shouldNotHaveReceived('dispatch', [Mockery::any(), WeatherMoment::Start, Mockery::any(), Mockery::any(), Mockery::any()]);
    }

    public function test_retry_start_uses_earliest_gps_point(): void
    {
        $driver = $this->driver();
        $job = $this->runningJob($driver, false);
        $this->gps($job, 48.2, 13.2, '2026-01-15 10:20:00');
        $this->gps($job, 48.1, 13.1, '2026-01-15 10:05:00');
        Carbon::setTestNow('2026-01-15 10:30:00');
        app(JobLifecycleService::class)->endJob($driver);

        $admin = User::create(['name' => 'Admin', 'email' => 'gps-admin@test.local', 'password' => Hash::make('x')]);
        $admin->assignRole('admin');
        $admin->dsgvo_informed_at = now();
        $admin->confirmed_version = 99;
        $admin->save();

        $this->actingAs($admin->fresh())->post(route('admin.jobs.weather-retry', [$job, 'start']));

        $this->dispatcher->shouldHaveReceived('dispatch')
            ->withArgs(fn ($id, $moment, $lat, $lon) => $moment === WeatherMoment::Start && abs($lat - 48.1) < 1e-6)
            ->atLeast()->once();
        $this->dispatcher->shouldNotHaveReceived('dispatch', [Mockery::any(), WeatherMoment::Start, Mockery::on(fn ($lat) => abs($lat - 48.2) < 1e-6), Mockery::any(), Mockery::any()]);
    }
}
