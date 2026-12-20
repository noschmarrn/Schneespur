<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\JobCompleted;
use App\Events\JobStarted;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\JobLifecycleService;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/** Einsatzstart und -ende aus der Warteschlange treffen immer genau ihren Einsatz. */
class JobClientRefTest extends TestCase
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
        $this->driver = $this->driver('ref-driver@test.local');
        $customer = Customer::create(['name' => 'Kunde']);
        $this->object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Aldi']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function driver(string $email): User
    {
        $driver = User::create(['name' => 'Fahrer', 'email' => $email, 'password' => Hash::make('x')]);
        $driver->role = UserRole::Driver;
        $driver->dsgvo_informed_at = now();
        $driver->confirmed_version = 99;
        $driver->save();
        WorkShift::create(['user_id' => $driver->id, 'started_at' => '2026-11-26 08:00:00']);

        return $driver->fresh();
    }

    private function start(array $data = [], ?User $driver = null)
    {
        return $this->actingAs($driver ?? $this->driver)->post(route('driver.job.start'), $data + [
            'customer_object_id' => $this->object->id, 'type' => 'raumen',
            'client_occurred_at' => Carbon::parse('2026-11-26 09:00:00')->getTimestampMs(),
        ]);
    }

    private function finish(array $data = [], bool $queued = true)
    {
        return $this->actingAs($this->driver)->post(route('driver.job.end'), $data
            + ($queued ? ['client_occurred_at' => Carbon::parse('2026-11-26 09:30:00')->getTimestampMs()] : []));
    }

    public function test_resent_start_creates_one_job(): void
    {
        Event::fake([JobStarted::class]);

        $this->start(['client_ref' => 'abc'])->assertSessionHas('success');
        $this->start(['client_ref' => 'abc'])->assertSessionHas('success');

        $this->assertSame(1, Job::count());
        Event::assertDispatchedTimes(JobStarted::class, 1);

        // Auch wenn Einsatz und Schicht inzwischen zu Ende sind.
        $this->finish(['client_ref' => 'abc']);
        app(JobLifecycleService::class)->endShift($this->driver);
        $this->start(['client_ref' => 'abc'])->assertSessionHas('success');
        $this->assertSame(1, Job::count());
    }

    /** Nachgestellt: der andere Request schreibt seinen Einsatz zwischen unserer Prüfung und unserem INSERT. */
    public function test_start_losing_the_race_returns_the_existing_job(): void
    {
        Event::fake([JobStarted::class]);
        $attributes = null;
        Job::creating(function (Job $job) use (&$attributes) {
            if ($attributes === null) {
                $attributes = $job->getAttributes();
                throw new UniqueConstraintViolationException('sqlite', 'insert', [], new \PDOException('UNIQUE'));
            }
        });
        Event::listen(TransactionRolledBack::class, function () use (&$attributes, &$winner) {
            $winner ??= Job::create($attributes);
        });

        $job = app(JobLifecycleService::class)->startJob($this->driver, $this->object, 'raumen', clientRef: 'abc');

        $this->assertTrue($winner->is($job));
        $this->assertSame(1, Job::count());
        Event::assertNotDispatched(JobStarted::class);
    }

    public function test_same_ref_of_another_driver_is_independent(): void
    {
        $this->start(['client_ref' => 'abc']);
        $this->start(['client_ref' => 'abc'], $this->driver('other@test.local'))->assertSessionHas('success');

        $this->assertSame(2, Job::count());
    }

    public function test_end_with_unknown_or_foreign_reference_leaves_the_running_job_open(): void
    {
        $other = $this->driver('other@test.local');
        $this->start(['client_ref' => 'theirs'], $other);
        $foreign = Job::firstOrFail();
        $this->start(['client_ref' => 'mine']);

        $this->finish(['client_ref' => 'lost'])->assertStatus(422);
        $this->finish(['client_ref' => 'theirs'])->assertStatus(422);
        $this->finish(['job_id' => $foreign->id])->assertStatus(422);
        $this->finish(['job_id' => $foreign->id], queued: false)->assertRedirect()->assertSessionHas('error');

        $this->assertSame(2, Job::whereNull('ended_at')->count());
    }

    public function test_end_matches_by_ref_or_id(): void
    {
        $this->start(['client_ref' => 'a']);
        $this->finish(['client_ref' => 'a'])->assertSessionHas('success');
        $this->start(['client_ref' => 'b', 'client_occurred_at' => Carbon::parse('2026-11-26 09:40:00')->getTimestampMs()]);
        $this->finish(['job_id' => Job::latest('id')->value('id')], queued: false)->assertSessionHas('success');

        $this->assertSame(['09:30', '10:00'], Job::orderBy('id')->get()->map(fn ($j) => $j->ended_at->format('H:i'))->all());
    }

    public function test_end_of_an_ended_job_changes_nothing_even_while_another_runs(): void
    {
        Event::fake([JobCompleted::class]);
        $this->start(['client_ref' => 'a']);
        $this->finish(['client_ref' => 'a', 'notes' => 'erste']);
        $first = Job::firstOrFail();
        $this->start(['client_ref' => 'b', 'client_occurred_at' => Carbon::parse('2026-11-26 09:40:00')->getTimestampMs()]);

        Carbon::setTestNow('2026-11-26 11:00:00');
        $this->finish(['client_ref' => 'a', 'notes' => 'zweite'], queued: false)->assertSessionHas('success');
        $this->finish(['job_id' => $first->id])->assertSessionHas('success');

        $this->assertSame('erste', $first->fresh()->notes);
        $this->assertSame('09:30', $first->fresh()->ended_at->format('H:i'));
        $this->assertSame(1, Job::whereNull('ended_at')->count());
        Event::assertDispatchedTimes(JobCompleted::class, 1);
    }

    public function test_end_without_reference_works_as_before(): void
    {
        $this->start(['client_ref' => 'a']);
        $this->finish()->assertSessionHas('success');
        $this->finish()->assertStatus(422);

        $this->assertNotNull(Job::firstOrFail()->ended_at);
    }

    public function test_active_reports_the_ref(): void
    {
        $this->start(['client_ref' => 'abc']);

        $this->actingAs($this->driver)->getJson(route('driver.job.active'))->assertJsonPath('job.client_ref', 'abc');
    }
}
