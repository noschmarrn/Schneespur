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
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class TravelTimeInputTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    private User $admin;

    private CustomerObject $tracked;

    private CustomerObject $plain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 200)]);
        Carbon::setTestNow('2026-11-26 10:00:00');
        $this->driver = $this->user('t-driver@test.local', UserRole::Driver);
        $this->admin = $this->user('t-admin@test.local', UserRole::Admin);
        $c = Customer::create(['name' => 'Aldi']);
        $this->tracked = CustomerObject::create(['customer_id' => $c->id, 'name' => 'Filiale', 'notify_recipients' => 'customer', 'track_travel' => true]);
        $this->plain = CustomerObject::create(['customer_id' => $c->id, 'name' => 'Lager', 'notify_recipients' => 'customer']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function user(string $email, UserRole $role): User
    {
        $u = User::create(['name' => 'U '.$email, 'email' => $email, 'password' => Hash::make('x')]);
        $u->role = $role;
        $u->dsgvo_informed_at = now();
        $u->confirmed_version = 99;
        $u->save();

        return $u->fresh();
    }

    private function runningJob(CustomerObject $o): Job
    {
        $shift = WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-11-26 08:00:00']);

        return Job::create(['work_shift_id' => $shift->id, 'user_id' => $this->driver->id, 'customer_id' => $o->customer_id,
            'customer_object_id' => $o->id, 'type' => 'raumen', 'started_at' => '2026-11-26 09:00:00']);
    }

    public function test_object_form_saves_track_travel(): void
    {
        $c = Customer::first();
        $this->actingAs($this->admin)->post(route('admin.customers.objects.store', $c), [
            'name' => 'Neu', 'notify_recipients' => 'customer', 'track_travel' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(CustomerObject::where('name', 'Neu')->firstOrFail()->track_travel);
    }

    public function test_driver_end_form_offers_travel_for_tracking_objects(): void
    {
        $this->runningJob($this->tracked);

        $this->actingAs($this->driver)->get(route('driver.home'))->assertOk()
            ->assertSee('"track_travel":true', false)
            ->assertSee('name="travel_to_minutes"', false)
            ->assertSee('name="travel_from_minutes"', false);
    }

    public function test_end_job_stores_travel_minutes(): void
    {
        $job = $this->runningJob($this->tracked);

        $this->actingAs($this->driver)->post(route('driver.job.end'), ['travel_to_minutes' => '30', 'travel_from_minutes' => '25'])
            ->assertSessionHas('success');

        $this->assertSame([30, 25], [$job->fresh()->travel_to_minutes, $job->fresh()->travel_from_minutes]);
    }

    public function test_travel_ignored_for_objects_without_tracking(): void
    {
        $job = $this->runningJob($this->plain);

        $this->actingAs($this->driver)->post(route('driver.job.end'), ['travel_to_minutes' => '30']);

        $this->assertNull($job->fresh()->travel_to_minutes);
    }

    public function test_invalid_travel_values_are_rejected(): void
    {
        $job = $this->runningJob($this->tracked);

        foreach (['-5', '601', 'abc'] as $bad) {
            $this->actingAs($this->driver)->post(route('driver.job.end'), ['travel_to_minutes' => $bad])
                ->assertSessionHasErrors('travel_to_minutes');
        }
        $this->assertNull($job->fresh()->ended_at);
    }

    public function test_offline_replay_carries_travel_minutes(): void
    {
        $job = $this->runningJob($this->tracked);

        $this->actingAs($this->driver)->post(route('driver.job.end'), [
            'travel_to_minutes' => '30', 'client_occurred_at' => Carbon::parse('2026-11-26 09:40:00')->getTimestampMs(),
        ]);

        $job->refresh();
        $this->assertSame(30, $job->travel_to_minutes);
        $this->assertSame('2026-11-26 09:40:00', $job->ended_at->format('Y-m-d H:i:s'));
    }

    public function test_driver_manual_job_stores_travel(): void
    {
        $this->actingAs($this->driver)->post(route('driver.job.manual.store'), [
            'customer_object_id' => $this->tracked->id, 'type' => 'raumen',
            'started_at' => '2026-11-26T08:00', 'ended_at' => '2026-11-26T08:30',
            'travel_to_minutes' => '15', 'travel_from_minutes' => '20',
        ])->assertSessionHasNoErrors();

        $this->assertSame([15, 20], [Job::firstOrFail()->travel_to_minutes, Job::firstOrFail()->travel_from_minutes]);
    }

    public function test_admin_manual_job_stores_travel(): void
    {
        $this->actingAs($this->admin)->post(route('admin.jobs.manual.store'), [
            'user_id' => $this->driver->id, 'customer_object_id' => $this->tracked->id, 'type' => 'raumen',
            'started_at' => '2026-11-26T08:00', 'ended_at' => '2026-11-26T08:30',
            'travel_to_minutes' => '15',
        ])->assertSessionHasNoErrors();

        $this->assertSame(15, Job::firstOrFail()->travel_to_minutes);
    }

    public function test_manual_forms_know_track_travel(): void
    {
        $this->actingAs($this->driver)->get(route('driver.job.manual.create'))->assertOk()
            ->assertSee('name="travel_to_minutes"', false);
        $this->actingAs($this->admin)->get(route('admin.jobs.manual.create'))->assertOk()
            ->assertSee('name="travel_to_minutes"', false);
    }
}
