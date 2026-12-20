<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\WeatherMoment;
use App\Events\GpsPointReceived;
use App\Jobs\FetchWeather;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\GpsPoint;
use App\Models\Job;
use App\Models\PendingGpsPoint;
use App\Models\User;
use App\Services\DriverAnonymizationService;
use App\Services\JobLifecycleService;
use App\Services\PendingGpsPoints;
use App\Services\Scheduler\ScheduledTaskRegistry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/** Komplett ohne Netz gefahrene Einsätze: die Punkte kommen an, bevor der Server den Einsatz kennt. */
class PendingGpsPointTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    private CustomerObject $object;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $this->driver = $this->driver('fahrer');
        $customer = Customer::create(['name' => 'Kunde']);
        $this->object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Aldi']);
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function driver(string $name): User
    {
        $user = User::create(['name' => $name, 'email' => $name.'@test.local', 'password' => Hash::make('password'), 'owntracks_username' => $name]);
        $user->role = UserRole::Driver;
        $user->owntracks_password_hash = Hash::make('secret');
        $user->save();

        return $user->fresh();
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse('2026-12-20 '.$time, 'UTC');
    }

    private function ping(string $at, array $extra = [], string $username = 'fahrer'): void
    {
        $this->call('POST', '/api/owntracks', [], [], [], [
            'PHP_AUTH_USER' => $username, 'PHP_AUTH_PW' => 'secret', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode($extra + ['_type' => 'location', 'lat' => 48.5667, 'lon' => 13.4319, 'tst' => $this->at($at)->timestamp, 'batt' => 77, 'acc' => 12]))->assertOk();
    }

    /** @return list<string> */
    private function times(iterable $timestamps): array
    {
        return collect($timestamps)->sort()->map(fn ($t) => Carbon::createFromTimestampUTC($t)->format('H:i:s'))->values()->all();
    }

    private function pending(): array
    {
        return $this->times(PendingGpsPoint::pluck('timestamp'));
    }

    public function test_points_of_jobs_driven_completely_offline_reach_their_jobs(): void
    {
        $life = app(JobLifecycleService::class);

        // Zurück im Netz: OwnTracks ist schneller als die Warteschlange der Fahreransicht.
        foreach (['08:00:00', '08:10:00', '08:30:00', '08:35:00', '08:40:00', '08:50:00', '08:50:00', '09:30:00'] as $time) {
            $this->ping($time);
        }
        $this->assertSame(0, GpsPoint::count());
        $this->assertCount(7, $this->pending());

        $life->startShift($this->driver, at: $this->at('07:50:00'));
        $first = $life->startJob($this->driver, $this->object, 'raumen', at: $this->at('08:05:00'));
        $this->assertSame(['08:10:00', '08:30:00', '08:35:00', '08:40:00', '08:50:00', '09:30:00'], $this->times($first->gpsPoints()->pluck('timestamp')));
        $life->endJob($this->driver, at: $this->at('08:30:00'));
        $second = $life->startJob($this->driver, $this->object, 'raumen', at: $this->at('08:40:30'));
        $ended = $life->endJob($this->driver, at: $this->at('08:55:00'));

        $this->assertSame(['08:10:00', '08:30:00'], $this->times($first->gpsPoints()->pluck('timestamp')));
        $this->assertSame(['08:40:00', '08:50:00'], $this->times($second->gpsPoints()->pluck('timestamp')));
        $this->assertSame(2, $ended->gps_points_count);
        $this->assertSame(['08:00:00', '08:35:00', '09:30:00'], $this->pending());

        $point = $first->gpsPoints()->first();
        $this->assertSame([$this->driver->id, 48.5667, 13.4319, 77, 12], [$point->user_id, $point->lat, $point->lon, $point->battery, $point->accuracy]);

        // Erneut gesendet: weder im Einsatz noch im Zwischenspeicher doppelt.
        $this->ping('08:10:00');
        $this->ping('08:40:00');
        $this->ping('08:35:00');
        $this->assertSame(4, GpsPoint::count());
        $this->assertCount(3, $this->pending());
    }

    public function test_punctual_points_outside_a_job_are_never_stored(): void
    {
        $this->ping('10:00:00');
        $this->ping('09:58:00');
        $this->ping('10:05:00'); // Uhr geht vor
        // Frisch gesendet, nur der Standort ist alt (Handy liegt still): keine Verspätung.
        $this->ping('09:00:00', ['created_at' => $this->at('09:59:30')->timestamp]);
        // Über 24 Stunden alt.
        $this->ping('09:00:00', ['tst' => $this->at('09:59:59')->subDay()->timestamp]);

        $this->assertSame(0, PendingGpsPoint::count());
        $this->assertSame(0, GpsPoint::count());

        $this->ping('09:57:59', ['created_at' => $this->at('09:57:59')->timestamp]);
        $this->assertSame(['09:57:59'], $this->pending());
    }

    public function test_late_end_moves_later_points_to_the_buffer_and_old_ones_are_deleted(): void
    {
        $life = app(JobLifecycleService::class);
        $life->startShift($this->driver, at: $this->at('08:00:00')->subDays(2));
        $job = $life->startJob($this->driver, $this->object, 'raumen', at: $this->at('08:00:00')->subDays(2));
        foreach ([$this->at('08:10:00')->subDays(2), $this->at('08:30:00')->subDays(2), $this->at('09:00:00')] as $at) {
            GpsPoint::create(['user_id' => $this->driver->id, 'job_id' => $job->id, 'lat' => 48.5, 'lon' => 13.4, 'timestamp' => $at->timestamp]);
        }

        $life->endJob($this->driver, at: $this->at('08:20:00')->subDays(2));

        $this->assertSame(1, GpsPoint::count());
        $this->assertSame(['09:00:00'], $this->pending());
    }

    public function test_points_never_go_to_another_driver_or_a_job_added_afterwards(): void
    {
        $life = app(JobLifecycleService::class);
        $other = $this->driver('andere');
        $this->ping('08:10:00');

        $life->createManualJob($this->driver, $this->object, 'raumen', $this->at('08:00:00'), $this->at('08:30:00'));
        $life->startShift($other, at: $this->at('08:00:00'));
        $life->startJob($other, $this->object, 'raumen', at: $this->at('08:00:00'));
        $life->endJob($other, at: $this->at('08:30:00'));

        $this->assertSame(0, GpsPoint::count());
        $this->assertSame(['08:10:00'], $this->pending());
    }

    /** Start und Punkt gleichzeitig: der Punkt lag schon im Puffer, als der Start ihn suchte, oder kam knapp danach. */
    public function test_point_left_behind_by_a_simultaneous_start_is_taken_at_the_end_once(): void
    {
        $life = app(JobLifecycleService::class);
        $life->startShift($this->driver, at: $this->at('08:00:00'));
        $job = $life->startJob($this->driver, $this->object, 'raumen', at: $this->at('08:05:00'));
        $this->ping('08:10:00');
        foreach (['08:10:00', '08:20:00'] as $time) {
            PendingGpsPoint::create(['user_id' => $this->driver->id, 'lat' => 48.5, 'lon' => 13.4, 'timestamp' => $this->at($time)->timestamp]);
        }

        $life->endJob($this->driver, at: $this->at('08:30:00'));

        $this->assertSame(['08:10:00', '08:20:00'], $this->times($job->gpsPoints()->pluck('timestamp')));
        $this->assertSame([], $this->pending());
    }

    public function test_job_that_starts_while_the_point_is_being_buffered_still_gets_it(): void
    {
        $life = app(JobLifecycleService::class);
        $life->startShift($this->driver, at: $this->at('08:00:00'));
        $buffer = new class($life, $this->driver, $this->object, $this->at('08:05:00')) extends PendingGpsPoints
        {
            public function __construct(private $life, private $driver, private $object, private $start) {}

            public function hold(User $user, array $point, ?int $sentAt): bool
            {
                // Der Start wird fertig, nachdem der Ping nach einem Einsatz gesucht hat, und sieht den Punkt noch nicht.
                $this->life->startJob($this->driver, $this->object, 'raumen', at: $this->start);

                return parent::hold($user, $point, $sentAt);
            }
        };
        $this->app->instance(PendingGpsPoints::class, $buffer);

        $this->ping('08:10:00');

        $this->assertSame(['08:10:00'], $this->times(Job::first()->gpsPoints()->pluck('timestamp')));
        $this->assertSame([], $this->pending());
    }

    /** Der Ping hat den laufenden Einsatz schon gefunden, dann kommt das nachgereichte Ende (und der Folgeeinsatz) dazwischen. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_point_stored_while_its_job_is_ended_late_does_not_stay_there(bool $next): void
    {
        $life = app(JobLifecycleService::class);
        $life->startShift($this->driver, at: $this->at('08:00:00'));
        $first = $life->startJob($this->driver, $this->object, 'raumen', at: $this->at('08:05:00'));
        Event::listen(GpsPointReceived::class, function () use ($life, $first, $next) {
            if ($first->fresh()->ended_at === null) {
                $life->endJob($this->driver, at: $this->at('08:30:00'));
                $next && $life->startJob($this->driver, $this->object, 'raumen', at: $this->at('08:40:00'));
            }
        });

        $this->ping('09:59:50');

        $this->assertSame(0, $first->gpsPoints()->count());
        $this->assertSame($next ? ['09:59:50'] : [], $this->times(GpsPoint::pluck('timestamp')));
        $this->assertSame($next ? [] : ['09:59:50'], $this->pending());
    }

    /** Sonst löschte das Aufräumen einen Punkt mit, den ein zweiter Ping zwischen Lesen und Löschen schreibt. */
    public function test_cleanup_after_a_late_end_runs_in_a_transaction(): void
    {
        $life = app(JobLifecycleService::class);
        $life->startShift($this->driver, at: $this->at('08:00:00'));
        $job = $life->startJob($this->driver, $this->object, 'raumen', at: $this->at('08:05:00'));
        $life->endJob($this->driver, at: $this->at('08:30:00'));
        $outside = DB::transactionLevel();
        $levels = [];
        DB::listen(function ($query) use (&$levels) {
            if (str_starts_with($query->sql, 'delete') && str_contains($query->sql, 'gps_points')) {
                $levels[] = DB::transactionLevel();
            }
        });

        $this->assertTrue(app(PendingGpsPoints::class)->endedBefore($job, $this->at('09:00:00')->getTimestamp()));

        $this->assertSame([$outside + 1], $levels);
    }

    /** Pünktlich beendet bleibt alles wie gehabt: eine vorgehende Handyuhr kostet nicht die letzten Punkte. */
    public function test_point_stored_while_its_job_is_ended_on_time_stays(): void
    {
        $life = app(JobLifecycleService::class);
        $life->startShift($this->driver, at: $this->at('08:00:00'));
        $job = $life->startJob($this->driver, $this->object, 'raumen', at: $this->at('08:05:00'));
        Event::listen(GpsPointReceived::class, fn () => $life->endJob($this->driver));

        $this->ping('10:00:05');

        $this->assertSame(['10:00:05'], $this->times($job->gpsPoints()->pluck('timestamp')));
    }

    /** Nachtrag und Pausenkorrektur sperren Nutzer → Schicht; alles andere muß dieselbe Reihenfolge nehmen. */
    public function test_every_lifecycle_step_reads_the_user_before_the_shift(): void
    {
        $life = app(JobLifecycleService::class);
        $steps = [
            fn () => $life->startShift($this->driver),
            fn () => $life->startBreak($this->driver),
            fn () => $life->endBreak($this->driver),
            fn () => $life->startJob($this->driver, $this->object, 'raumen'),
            fn () => $life->endJob($this->driver),
            fn () => $life->endShift($this->driver),
        ];
        foreach ($steps as $i => $step) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $step();
            $this->assertStringContainsString('from "users"', DB::getQueryLog()[0]['query'], "Schritt {$i}");
        }
    }

    public function test_weather_at_the_end_uses_points_taken_over(): void
    {
        Queue::fake();
        cache()->put('cron.last_run', now());
        $life = app(JobLifecycleService::class);
        $this->ping('08:10:00');
        $life->startShift($this->driver, at: $this->at('08:00:00'));
        $life->startJob($this->driver, $this->object, 'raumen', at: $this->at('08:05:00'));
        $life->endJob($this->driver, at: $this->at('08:30:00'));

        // Das Objekt hat keine Koordinaten, beide Abrufe brauchen also den Punkt.
        Queue::assertPushed(FetchWeather::class, count(WeatherMoment::cases()));
    }

    public function test_expired_points_are_neither_used_nor_kept(): void
    {
        $life = app(JobLifecycleService::class);
        $fill = function () {
            PendingGpsPoint::query()->delete();
            foreach ([now()->subDay()->subSecond(), now()->subDay()] as $at) {
                PendingGpsPoint::create(['user_id' => $this->driver->id, 'lat' => 48.5, 'lon' => 13.4, 'timestamp' => $at->timestamp]);
            }
        };

        $fill();
        app(ScheduledTaskRegistry::class)->resolve('purge-pending-gps')->handle();
        $this->assertSame(1, PendingGpsPoint::count());

        // Ohne Cron: der nächste verspätete Punkt und die beiden Startseiten räumen auf.
        $fill();
        $this->ping('09:00:00');
        $this->assertSame(2, PendingGpsPoint::count());

        $this->driver->forceFill(['dsgvo_informed_at' => now(), 'confirmed_version' => 99])->save();
        $fill();
        $this->actingAs($this->driver)->get('/driver')->assertOk();
        $this->assertSame(1, PendingGpsPoint::count());

        $admin = User::create(['name' => 'Chef', 'email' => 'chef@test.local', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $fill();
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
        $this->assertSame(1, PendingGpsPoint::count());

        // Noch nicht aufgeräumt heißt nicht noch verwendbar.
        $fill();
        $life->startShift($this->driver, at: now()->subDay()->subMinute());
        $job = $life->startJob($this->driver, $this->object, 'raumen', at: now()->subDay()->subMinute());
        $this->assertSame([now()->subDay()->timestamp], $job->gpsPoints()->pluck('timestamp')->all());
    }

    public function test_anonymizing_or_deleting_a_driver_deletes_the_buffer(): void
    {
        $other = $this->driver('andere');
        $third = $this->driver('dritte');
        foreach (['fahrer', 'andere', 'dritte'] as $name) {
            $this->ping('08:10:00', username: $name);
        }

        app(DriverAnonymizationService::class)->anonymize($this->driver, 'Austritt');
        $other->delete();

        $this->assertSame([$third->id], PendingGpsPoint::pluck('user_id')->all());
    }

    /** Läuft bei jedem Ping: mit laufendem Einsatz und pünktlich ohne Einsatz wird der Zwischenspeicher nicht angefaßt. */
    public function test_normal_pings_do_not_touch_the_buffer(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $touched = function () use (&$queries) {
            return array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'pending_gps_points')));
        };
        $this->ping('10:00:00');
        $this->assertSame([], $touched());

        $life = app(JobLifecycleService::class);
        $life->startShift($this->driver);
        $life->startJob($this->driver, $this->object, 'raumen');
        $queries = [];
        $this->ping('10:00:00');

        $this->assertSame(1, GpsPoint::count());
        $this->assertSame([], $touched());
    }
}
