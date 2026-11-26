<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AlertService;
use App\Support\LocalDay;
use App\Support\Timezones;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/** Abschlußreview Plan 5. */
class LocalDayReviewFixesTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Setting::set('display_timezone', 'America/Chicago');
        Timezones::apply();
        Setting::set('season_from', '11-01');
        Setting::set('season_to', '03-31');

        $driver = User::create(['name' => 'F', 'email' => 'rf@test.local', 'password' => Hash::make('x')]);
        $driver->role = UserRole::Driver;
        $driver->save();
        $this->customer = Customer::create(['name' => 'K', 'email' => 'rk@test.local', 'password' => Hash::make('x'), 'portal_enabled' => true]);
        $o = CustomerObject::create(['customer_id' => $this->customer->id, 'name' => 'O', 'notify_recipients' => 'customer']);
        // 31.03. 22:00 Chicago = 01.04. 03:00 UTC — ohne GPS (für die Warnung).
        $shift = WorkShift::create(['user_id' => $driver->id, 'started_at' => '2026-04-01 03:00:00', 'ended_at' => '2026-04-01 03:30:00']);
        Job::create(['work_shift_id' => $shift->id, 'user_id' => $driver->id, 'customer_id' => $this->customer->id, 'customer_object_id' => $o->id,
            'type' => 'raumen', 'started_at' => '2026-04-01 03:00:00', 'ended_at' => '2026-04-01 03:30:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    /** Ein Datum in lokaler Zone vermischte sich mit UTC-Daten (Pauschalen im April). */
    public function test_today_is_a_plain_date_in_the_app_zone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-02-01 03:00:00', 'UTC'));

        $today = LocalDay::today();
        $this->assertSame('2026-01-31 00:00:00', $today->format('Y-m-d H:i:s'));
        $this->assertSame(config('app.timezone'), $today->getTimezone()->getName());
    }

    public function test_portal_season_statistics_count_the_local_last_evening(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-04-10 12:00:00', 'UTC'));

        $this->actingAs($this->customer, 'customer')->get(route('portal.home'))->assertOk()
            ->assertViewHas('totalJobs', 1);
    }

    public function test_alert_list_until_includes_the_whole_local_day(): void
    {
        $count = app(AlertService::class)->missingGpsQuery(Carbon::parse('2026-03-31'), Carbon::parse('2026-03-31'))->count();

        $this->assertSame(1, $count);
    }
}
