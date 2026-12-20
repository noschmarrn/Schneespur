<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdmin;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ShiftBreak;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class OnDutyWidgetTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        config(['app.display_timezone' => 'UTC']);
        $this->travelTo('2026-12-20 12:00:00');
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function shift(string $name, string $start = '2026-12-20 06:10:00', ?string $end = null): WorkShift
    {
        $driver = User::create(['name' => $name, 'email' => strtolower($name).'@test.local', 'password' => 'x']);
        $driver->assignRole('driver');

        return WorkShift::create(['user_id' => $driver->id, 'started_at' => $start, 'ended_at' => $end]);
    }

    private function startJob(WorkShift $shift, string $start, ?string $end = null): void
    {
        $customer = Customer::create(['name' => 'Aldi '.$shift->id]);
        $object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Parkplatz '.$shift->id]);
        Job::create(['work_shift_id' => $shift->id, 'user_id' => $shift->user_id, 'customer_id' => $customer->id,
            'customer_object_id' => $object->id, 'type' => 'raumen', 'started_at' => $start, 'ended_at' => $end]);
    }

    private function dashboard(?User $user = null)
    {
        return $this->actingAs($user ?? $this->admin())->get(route('admin.dashboard'))->assertOk();
    }

    public function test_shows_every_open_shift_with_its_state_on_top(): void
    {
        $working = $this->shift('Anna');
        $this->startJob($working, '2026-12-20 07:00:00', '2026-12-20 07:30:00');
        $this->startJob($working, '2026-12-20 11:20:00');
        $pausing = $this->shift('Bernd');
        ShiftBreak::create(['work_shift_id' => $pausing->id, 'started_at' => '2026-12-20 11:45:00']);
        $waiting = $this->shift('Clara', '2026-12-19 19:59:00');
        ShiftBreak::create(['work_shift_id' => $waiting->id, 'started_at' => '2026-12-20 01:00:00', 'ended_at' => '2026-12-20 01:30:00']);
        $this->shift('Dieter', '2026-12-20 05:00:00', '2026-12-20 10:00:00');

        $this->dashboard()
            ->assertSee('<meta http-equiv="refresh" content="60">', false)
            ->assertSeeInOrder([
                __('dashboard.on_duty'),
                'Clara', __('dashboard.on_duty_since', ['time' => '19.12.2026 19:59']), __('dashboard.on_duty_forgotten'), __('dashboard.on_duty_idle'),
                'Anna', __('dashboard.on_duty_since', ['time' => '06:10']),
                __('dashboard.on_duty_job', ['place' => "Aldi {$working->id}, Parkplatz {$working->id}", 'time' => '11:20']),
                'Bernd', __('dashboard.on_duty_break', ['time' => '11:45']),
                __('dashboard.recent_jobs'),
            ])
            ->assertSee(route('admin.workshifts.show', $working))
            ->assertDontSee(route('admin.workshifts.show', WorkShift::whereNotNull('ended_at')->first()));
    }

    public function test_a_shift_is_only_called_forgotten_after_16_hours(): void
    {
        $this->shift('Anna', '2026-12-19 20:00:00');

        $this->dashboard()->assertSee('Anna')->assertDontSee(__('dashboard.on_duty_forgotten'));
    }

    public function test_nobody_on_duty_is_one_line(): void
    {
        $this->dashboard()->assertSee(__('dashboard.on_duty_none'));
    }

    public function test_needs_the_permission_of_the_shift_list(): void
    {
        $shift = $this->shift('Anna');
        $role = Role::create(['slug' => 'buero', 'name' => 'Büro']);
        $role->permissions()->attach(Permission::create(['slug' => 'dashboard.view', 'name' => 'Dashboard', 'group' => 'dashboard']));
        $user = User::create(['name' => 'B', 'email' => 'b@test.local', 'password' => 'x']);
        $user->assignRole('buero');

        // EnsureAdmin läßt heute nur Administratoren durch; die Berechtigung muß auch ohne diese Tür halten.
        $this->withoutMiddleware(EnsureAdmin::class);
        $this->dashboard($user->fresh())->assertDontSee(__('dashboard.on_duty'))->assertDontSee(route('admin.workshifts.show', $shift));
    }

    public function test_query_count_does_not_grow_with_the_shifts(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->dashboard(User::firstWhere('email', 'admin@test.local'));

            // Ohne settings: BrandedTranslator liest app_brand bei jedem __(), auf jeder Seite.
            return count(array_filter(DB::getQueryLog(), fn ($q) => ! str_contains($q['query'], 'from "settings"')));
        };
        $this->admin();
        $this->startJob($this->shift('A'), '2026-12-20 11:00:00');
        $one = $count();
        foreach (['B', 'C', 'D'] as $name) {
            $this->startJob($this->shift($name), '2026-12-20 11:00:00');
        }

        $this->assertSame($one, $count());
    }
}
