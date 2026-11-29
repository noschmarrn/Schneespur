<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkShift;
use App\Services\Extension\FilterRegistry;
use App\Services\JobLifecycleService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Filter schneespur.job.vehicle_required: Fahrzeugpflicht für Start und Fahrer-Nachtrag. */
class VehicleRequiredFilterTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $driver;

    private CustomerObject $object;

    protected function setUp(): void
    {
        parent::setUp();
        $lock = storage_path('app/installed.lock');
        if (! file_exists($lock)) {
            @mkdir(dirname($lock), 0755, true);
            file_put_contents($lock, 'test');
        }

        $this->driver = User::create(['name' => 'Fahrer', 'email' => 'veh-driver@test.local', 'password' => Hash::make('x')]);
        $this->driver->role = UserRole::Driver;
        $this->driver->dsgvo_informed_at = now();
        $this->driver->confirmed_version = 99;
        $this->driver->save();
        $this->driver = $this->driver->fresh();

        $customer = Customer::create(['name' => 'Kunde']);
        $this->object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Aldi']);
        WorkShift::create(['user_id' => $this->driver->id, 'started_at' => now()->subHour()]);
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/installed.lock'));
        parent::tearDown();
    }

    private function require(?array &$seen = null): void
    {
        app(FilterRegistry::class)->register('schneespur.job.vehicle_required', function ($value, $user, $context) use (&$seen) {
            $seen = [$user->id, $context];

            return true;
        });
    }

    private function start(array $extra = [])
    {
        return $this->actingAs($this->driver)->post(route('driver.job.start'), array_merge(
            ['customer_object_id' => $this->object->id, 'type' => 'raumen'], $extra
        ));
    }

    private function manual(array $extra = []): array
    {
        return array_merge([
            'customer_object_id' => $this->object->id,
            'type' => 'raumen',
            'started_at' => now()->subHours(3)->format('Y-m-d\TH:i'),
            'ended_at' => now()->subHours(2)->format('Y-m-d\TH:i'),
        ], $extra);
    }

    public function test_default_is_optional(): void
    {
        $this->assertFalse(app(JobLifecycleService::class)->vehicleRequired($this->driver, 'start'));
        $this->start()->assertSessionHasNoErrors();
        $this->assertSame(1, Job::count());
    }

    public function test_filter_receives_driver_and_context(): void
    {
        $this->require($seen);

        $this->assertTrue(app(JobLifecycleService::class)->vehicleRequired($this->driver, 'start'));
        $this->assertSame([$this->driver->id, 'start'], $seen);
    }

    public function test_live_start_without_vehicle_rejected_when_required(): void
    {
        $this->require();

        $this->start()->assertSessionHasErrors('vehicle_id');
        $this->assertSame(0, Job::count());
    }

    public function test_live_start_with_vehicle_accepted_when_required(): void
    {
        $this->require();
        $vehicle = Vehicle::create(['name' => 'LKW 1']);

        $this->start(['vehicle_id' => $vehicle->id])->assertSessionHasNoErrors();
        $this->assertSame($vehicle->id, Job::firstOrFail()->vehicle_id);
    }

    public function test_queued_start_without_vehicle_accepted_when_required(): void
    {
        $this->require();

        $this->start(['client_occurred_at' => now()->subMinutes(10)->getTimestampMs()])->assertSessionHasNoErrors();
        $this->assertNull(Job::firstOrFail()->vehicle_id);
    }

    public function test_driver_manual_entry_requires_vehicle_when_required(): void
    {
        $this->require();

        $this->actingAs($this->driver)->post(route('driver.job.manual.store'), $this->manual())
            ->assertSessionHasErrors('vehicle_id');
    }

    public function test_admin_manual_entry_stays_optional(): void
    {
        $this->require();
        $admin = User::create(['name' => 'Admin', 'email' => 'veh-admin@test.local', 'password' => Hash::make('x')]);
        $admin->assignRole('admin');

        $this->actingAs($admin->fresh())->post('/admin/jobs/manual', $this->manual(['user_id' => $this->driver->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Job::count());
    }

    public function test_dashboard_hides_no_vehicle_option_when_required(): void
    {
        Vehicle::create(['name' => 'LKW 1']);
        $this->actingAs($this->driver)->get('/driver')->assertDontSee(__('driver.dash_vehicle_required'));
        $this->require();

        $this->actingAs($this->driver)->get('/driver')
            ->assertDontSee(__('driver.dash_vehicle_none'))
            ->assertSee(__('driver.dash_vehicle_required'));
    }

    public function test_dashboard_shows_hint_when_required_but_no_vehicles(): void
    {
        $this->require();

        $this->actingAs($this->driver)->get('/driver')
            ->assertSee(__('driver.dash_vehicle_required_none'));
    }

    public function test_rejected_start_shows_error_on_dashboard(): void
    {
        $this->require();

        $msg = trans('validation.required', ['attribute' => trans('validation.attributes.vehicle_id') === 'validation.attributes.vehicle_id' ? 'vehicle id' : trans('validation.attributes.vehicle_id')]);
        $this->actingAs($this->driver)->from('/driver')->followingRedirects()
            ->post(route('driver.job.start'), ['customer_object_id' => $this->object->id, 'type' => 'raumen'])
            ->assertSee($msg);
    }

    public function test_manual_form_shows_hint_when_required_but_no_vehicles(): void
    {
        $this->require();

        $this->actingAs($this->driver)->get(route('driver.job.manual.create'))
            ->assertSee(__('driver.dash_vehicle_required_none'));
    }
}
