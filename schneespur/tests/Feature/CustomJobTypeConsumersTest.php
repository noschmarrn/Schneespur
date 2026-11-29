<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\JobTypeDefinition;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\CsvExportService;
use App\Services\Extension\JobTypeRegistry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CustomJobTypeConsumersTest extends TestCase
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
        Carbon::setTestNow('2026-11-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        @unlink(storage_path('app/installed.lock'));
        parent::tearDown();
    }

    private function user(UserRole $role, string $email): User
    {
        $u = User::create(['name' => 'U', 'email' => $email, 'password' => Hash::make('x')]);
        $u->role = $role;
        $u->dsgvo_informed_at = now();
        $u->confirmed_version = 99;
        $u->save();

        return $u->fresh();
    }

    private function object(): CustomerObject
    {
        $c = Customer::create(['name' => 'Kunde']);

        return CustomerObject::create(['customer_id' => $c->id, 'name' => 'Aldi', 'notify_recipients' => 'customer']);
    }

    private function custom(string $name = 'Gehweg schaufeln'): void
    {
        JobTypeDefinition::create(['key' => 'custom_1', 'name' => $name, 'is_builtin' => false, 'is_hidden' => false, 'sort_order' => 100]);
    }

    public function test_driver_dashboard_hides_hidden_types(): void
    {
        JobTypeDefinition::where('key', 'kontrolle')->update(['is_hidden' => true]);

        $this->actingAs($this->user(UserRole::Driver, 'd1@test.local'))
            ->get('/driver')
            ->assertOk()
            ->assertDontSee(__('job.type_kontrolle'))
            ->assertSee(__('job.type_raumen'));
    }

    public function test_driver_dashboard_shows_custom_type(): void
    {
        $this->custom();

        $this->actingAs($this->user(UserRole::Driver, 'd2@test.local'))
            ->get('/driver')
            ->assertOk()
            ->assertSee('Gehweg schaufeln');
    }

    public function test_queued_start_with_hidden_type_is_accepted(): void
    {
        JobTypeDefinition::where('key', 'raumen')->update(['is_hidden' => true]);
        $driver = $this->user(UserRole::Driver, 'd3@test.local');
        WorkShift::create(['user_id' => $driver->id, 'started_at' => '2026-11-26 08:00:00']);

        $this->actingAs($driver)->post(route('driver.job.start'), [
            'customer_object_id' => $this->object()->id,
            'type' => 'raumen',
            'client_occurred_at' => Carbon::parse('2026-11-26 08:45:00')->getTimestampMs(),
        ])->assertSessionHasNoErrors();

        $this->assertSame('raumen', Job::firstOrFail()->type->value);
    }

    private function customJob(): Job
    {
        $driver = $this->user(UserRole::Driver, 'd4@test.local');
        $shift = WorkShift::create(['user_id' => $driver->id, 'started_at' => '2026-11-26 08:00:00']);
        $obj = $this->object();

        return Job::create([
            'work_shift_id' => $shift->id, 'user_id' => $driver->id,
            'customer_id' => $obj->customer_id, 'customer_object_id' => $obj->id,
            'type' => 'custom_1', 'started_at' => '2026-11-26 09:00:00', 'ended_at' => '2026-11-26 09:30:00',
        ]);
    }

    public function test_renamed_custom_type_shows_new_name_in_daily_overview(): void
    {
        $this->custom('Alt');
        $this->customJob();
        JobTypeDefinition::where('key', 'custom_1')->update(['name' => 'Neu']);
        app(JobTypeRegistry::class)->refreshFromDatabase();

        $this->actingAs($this->user(UserRole::Admin, 'a1@test.local'))
            ->get(route('admin.overview.daily', ['date' => '2026-11-26']))
            ->assertOk()
            ->assertSee('Neu')
            ->assertDontSee('job.type_custom_1')
            ->assertDontSee('Alt');
    }

    public function test_csv_export_uses_custom_name(): void
    {
        $this->custom();
        $this->customJob();

        $this->assertStringContainsString('Gehweg schaufeln', app(CsvExportService::class)->buildCsv('all', null, null));
    }
}
