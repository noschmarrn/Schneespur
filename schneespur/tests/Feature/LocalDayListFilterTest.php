<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\Timezones;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * „bis 26.11." ließ den 26. ganz heraus (`<= '2026-11-26'` = Mitternacht),
 * und die Grenzen lagen auf UTC-Mitternacht statt auf lokaler.
 */
class LocalDayListFilterTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $admin;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Setting::set('display_timezone', 'America/Chicago');
        Timezones::apply();

        $this->admin = User::create(['name' => 'Admin', 'email' => 'lf-admin@test.local', 'password' => Hash::make('x')]);
        $this->admin->role = UserRole::Admin;
        $this->admin->dsgvo_informed_at = now();
        $this->admin->confirmed_version = 99;
        $this->admin->save();
        $this->admin = $this->admin->fresh();

        $this->customer = Customer::create(['name' => 'Kunde', 'email' => 'k@test.local', 'password' => Hash::make('x'), 'portal_enabled' => true]);
        $o = CustomerObject::create(['customer_id' => $this->customer->id, 'name' => 'Objekt', 'notify_recipients' => 'customer']);
        // 15:00 lokal am 26. = 21:00 UTC; 20:00 lokal am 25. = 02:00 UTC am 26.
        foreach (['afternoon26' => '2026-11-26 21:00:00', 'evening25' => '2026-11-26 02:00:00'] as $name => $utc) {
            $shift = WorkShift::create(['user_id' => $this->admin->id, 'started_at' => $utc, 'ended_at' => $utc]);
            Job::create(['work_shift_id' => $shift->id, 'user_id' => $this->admin->id, 'customer_id' => $this->customer->id,
                'customer_object_id' => $o->id, 'type' => 'raumen', 'started_at' => $utc, 'ended_at' => $utc, 'notes' => $name]);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function jobIds(string $route, array $query, string $guard = 'web'): array
    {
        $actor = $guard === 'customer' ? $this->customer : $this->admin;
        $response = $this->actingAs($actor, $guard)->get(route($route, $query))->assertOk();

        return $response->viewData('jobs')->pluck('notes')->sort()->values()->all();
    }

    public function test_job_list_until_includes_the_whole_local_day(): void
    {
        $this->assertSame(['afternoon26', 'evening25'], $this->jobIds('admin.jobs.index', ['started_before' => '2026-11-26']));
    }

    public function test_job_list_from_excludes_previous_local_evening(): void
    {
        $this->assertSame(['afternoon26'], $this->jobIds('admin.jobs.index', ['started_after' => '2026-11-26']));
    }

    public function test_shift_list_uses_local_days(): void
    {
        $shifts = $this->actingAs($this->admin)->get(route('admin.workshifts.index', ['started_after' => '2026-11-26', 'started_before' => '2026-11-26']))
            ->assertOk()->viewData('shifts');

        $this->assertCount(1, $shifts);
    }

    public function test_portal_list_uses_local_days(): void
    {
        $this->assertSame(['evening25'], $this->jobIds('portal.jobs.index', ['started_before' => '2026-11-25'], 'customer'));
    }
}
