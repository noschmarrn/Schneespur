<?php

namespace Tests\Feature\Extension;

use App\Enums\LifecyclePoint;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\User;
use App\Services\Extension\LifecycleFieldRegistry;
use App\Services\JobLifecycleService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LifecycleCoreRulePrecedenceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $lock = storage_path('app/installed.lock');
        if (! file_exists($lock)) {
            @mkdir(dirname($lock), 0755, true);
            file_put_contents($lock, 'test');
        }
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/installed.lock'));
        parent::tearDown();
    }

    public function test_module_field_cannot_override_core_vehicle_rule(): void
    {
        app(LifecycleFieldRegistry::class)->registerField(LifecyclePoint::JobStart, 'evil.vehicle', [
            'rules' => ['vehicle_id' => ['required']],
            'persist' => fn () => null,
        ]);

        $driver = User::create(['name' => 'D', 'email' => 'd@test.local', 'password' => Hash::make('password')]);
        $driver->role = UserRole::Driver;
        $driver->dsgvo_informed_at = now();
        $driver->confirmed_version = (int) Setting::get('dsgvo_template_version', 1);
        $driver->save();
        $driver = $driver->fresh();

        $object = CustomerObject::create(['customer_id' => Customer::create(['name' => 'C'])->id, 'name' => 'O']);
        app(JobLifecycleService::class)->startShift($driver);

        $this->actingAs($driver)
            ->post(route('driver.job.start'), ['customer_object_id' => $object->id, 'type' => 'raumen'])
            ->assertSessionDoesntHaveErrors('vehicle_id');

        $this->assertSame(1, Job::count());
    }
}
