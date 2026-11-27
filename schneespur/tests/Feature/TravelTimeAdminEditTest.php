<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\JobAudit;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Der Fahrer schätzt die Minuten nur; der Admin korrigiert sie, im
 * Prüfprotokoll nachvollziehbar.
 */
class TravelTimeAdminEditTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $admin;

    private CustomerObject $object;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        $this->admin = User::create(['name' => 'Admin', 'email' => 'te-admin@test.local', 'password' => Hash::make('x')]);
        $this->admin->role = UserRole::Admin;
        $this->admin->dsgvo_informed_at = now();
        $this->admin->confirmed_version = 99;
        $this->admin->save();
        $this->admin = $this->admin->fresh();
        $c = Customer::create(['name' => 'Aldi']);
        $this->object = CustomerObject::create(['customer_id' => $c->id, 'name' => 'Filiale', 'notify_recipients' => 'customer', 'track_travel' => true]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function job(?int $to = 30, ?int $from = 25): Job
    {
        $shift = WorkShift::create(['user_id' => $this->admin->id, 'started_at' => now()->subHours(2), 'ended_at' => now()->subHour()]);

        return Job::create(['work_shift_id' => $shift->id, 'user_id' => $this->admin->id, 'customer_id' => $this->object->customer_id,
            'customer_object_id' => $this->object->id, 'type' => 'raumen', 'started_at' => now()->subHours(2), 'ended_at' => now()->subHour(),
            'travel_to_minutes' => $to, 'travel_from_minutes' => $from]);
    }

    public function test_admin_can_correct_travel_minutes_and_it_is_audited(): void
    {
        $job = $this->job();

        $this->actingAs($this->admin)->put(route('admin.jobs.update', $job), ['travel_to_minutes' => '20', 'travel_from_minutes' => '25'])
            ->assertSessionHasNoErrors();

        $this->assertSame(20, $job->fresh()->travel_to_minutes);
        $audit = JobAudit::where('job_id', $job->id)->latest('id')->firstOrFail();
        $this->assertSame(30, $audit->old_values['travel_to_minutes']);
        $this->assertSame(20, $audit->new_values['travel_to_minutes']);
    }

    public function test_admin_can_clear_travel_minutes(): void
    {
        $job = $this->job();

        $this->actingAs($this->admin)->put(route('admin.jobs.update', $job), ['travel_to_minutes' => '', 'travel_from_minutes' => ''])
            ->assertSessionHasNoErrors();

        $this->assertNull($job->fresh()->travel_to_minutes);
        $this->assertNull($job->fresh()->travel_from_minutes);
    }

    public function test_fields_visible_when_values_exist_even_if_tracking_off(): void
    {
        $job = $this->job();
        $this->object->update(['track_travel' => false]);

        $this->actingAs($this->admin)->get(route('admin.jobs.edit', $job))->assertOk()
            ->assertSee('name="travel_to_minutes"', false);

        $other = $this->job(null, null);
        $this->actingAs($this->admin)->get(route('admin.jobs.edit', $other))->assertOk()
            ->assertDontSee('name="travel_to_minutes"', false);
    }

    private function lockedJob(?int $to = 30): Job
    {
        $shift = WorkShift::create(['user_id' => $this->admin->id, 'started_at' => now()->subDays(3), 'ended_at' => now()->subDays(3)->addHour()]);

        return Job::create(['work_shift_id' => $shift->id, 'user_id' => $this->admin->id, 'customer_id' => $this->object->customer_id,
            'customer_object_id' => $this->object->id, 'type' => 'raumen', 'started_at' => now()->subDays(3), 'ended_at' => now()->subDays(3)->addHour(),
            'notes' => 'Original', 'travel_to_minutes' => $to]);
    }

    /** Michael 2026-11-27: Anfahrt bleibt nach Ablauf der Frist korrigierbar, alles andere gesperrt. */
    public function test_travel_can_be_corrected_after_the_grace_period(): void
    {
        $job = $this->lockedJob();

        $this->actingAs($this->admin)->get(route('admin.jobs.edit', $job))->assertOk()
            ->assertSee('name="travel_to_minutes"', false)
            ->assertDontSee('name="notes"', false);

        $this->actingAs($this->admin)->put(route('admin.jobs.update', $job), ['travel_to_minutes' => '15', 'notes' => 'Geändert'])
            ->assertSessionHasNoErrors();

        $job->refresh();
        $this->assertSame(15, $job->travel_to_minutes);
        $this->assertSame('Original', $job->notes);
        $audit = JobAudit::where('job_id', $job->id)->latest('id')->firstOrFail();
        $this->assertSame(30, $audit->old_values['travel_to_minutes']);
        $this->assertArrayNotHasKey('notes', $audit->new_values);
    }

    public function test_locked_job_without_travel_stays_locked(): void
    {
        $this->object->update(['track_travel' => false]);
        $job = $this->lockedJob(null);

        $this->actingAs($this->admin)->get(route('admin.jobs.edit', $job))->assertForbidden();
        $this->actingAs($this->admin)->put(route('admin.jobs.update', $job), ['notes' => 'x'])->assertForbidden();
    }
}
