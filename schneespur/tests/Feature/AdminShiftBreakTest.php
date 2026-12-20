<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdmin;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\Extension\PermissionRegistry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class AdminShiftBreakTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $admin;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        config(['app.display_timezone' => 'Europe/Berlin']);
        Carbon::setTestNow('2026-12-23 12:00:00');
        $this->admin = $this->user('Chefin', 'admin');
        $this->driver = $this->user('Max Muster', 'driver');
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function user(string $name, string ...$roles): User
    {
        $user = User::create(['name' => $name, 'email' => md5($name).'@test.local', 'password' => Hash::make('password')]);
        $user->forceFill(['dsgvo_informed_at' => now(), 'confirmed_version' => 1])->save();
        foreach ($roles as $role) {
            $user->assignRole($role);
        }

        return $user->fresh();
    }

    private function shift(string $start, ?string $end, ?User $user = null, array $extra = []): WorkShift
    {
        return WorkShift::create(['user_id' => ($user ?? $this->driver)->id, 'started_at' => $start, 'ended_at' => $end] + $extra);
    }

    private function pause(WorkShift $shift, string $start, ?string $end): ShiftBreak
    {
        return ShiftBreak::create(['work_shift_id' => $shift->id, 'started_at' => $start, 'ended_at' => $end]);
    }

    /** Schicht 07:00–15:00 Ortszeit mit Pause 12:00–12:45. */
    private function shiftWithBreak(?User $user = null): ShiftBreak
    {
        return $this->pause($this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00', $user), '2026-12-21 11:00:00', '2026-12-21 11:45:00');
    }

    private function shorten(ShiftBreak $break, string $start, string $end, ?WorkShift $shift = null)
    {
        return $this->actingAs($this->admin)
            ->patch(route('admin.workshifts.breaks.shorten', [$shift ?? $break->work_shift_id, $break]), ['started_at' => $start, 'ended_at' => $end]);
    }

    private function assertBreak(ShiftBreak $break, string $start, ?string $end): void
    {
        $break->refresh();
        $this->assertSame([$start, $end], [$break->started_at->toDateTimeString(), $break->ended_at?->toDateTimeString()]);
    }

    private function report(array $query = [])
    {
        return $this->actingAs($this->admin)->get(route('admin.overview.driver-report', $query + [
            'driver' => $this->driver->id, 'from' => '2026-12-21', 'to' => '2026-12-23',
        ]))->assertOk();
    }

    public function test_admin_shortens_a_break_and_both_sides_see_the_log(): void
    {
        $break = $this->shiftWithBreak();

        $this->shorten($break, '2026-12-21T12:00', '2026-12-21T12:30')
            ->assertRedirect(route('admin.workshifts.show', $break->work_shift_id))->assertSessionHas('success');
        $this->assertBreak($break, '2026-12-21 11:00:00', '2026-12-21 11:30:00');

        $text = 'Chefin hat Pause 12:00–12:45 auf 12:00–12:30 gekürzt';
        $this->get(route('admin.workshifts.show', $break->work_shift_id))->assertOk()->assertSeeText($text)->assertSee('7:30')->assertDontSee('job.col_');
        $this->actingAs($this->driver)->get(route('driver.me.shift', $break->work_shift_id))->assertSeeText($text);
    }

    public function test_admin_deletes_a_break_and_the_log_keeps_it(): void
    {
        $break = $this->shiftWithBreak();

        $this->actingAs($this->admin)->delete(route('admin.workshifts.breaks.destroy', [$break->work_shift_id, $break]))
            ->assertRedirect(route('admin.workshifts.show', $break->work_shift_id))->assertSessionHas('success');

        $this->assertSame(0, ShiftBreak::count());
        $this->get(route('admin.workshifts.show', $break->work_shift_id))->assertSeeText('Chefin hat Pause 12:00–12:45 gelöscht');
    }

    public function test_no_admin_route_adds_or_extends_break_time(): void
    {
        $break = $this->shiftWithBreak();

        foreach ([['2026-12-21T11:50', '2026-12-21T12:45'], ['2026-12-21T12:00', '2026-12-21T13:00'], ['2026-12-21T12:30', '2026-12-21T13:00'], ['2026-12-21T12:00', '2026-12-21T12:45']] as [$start, $end]) {
            $this->shorten($break, $start, $end)->assertSessionHasErrors(['ended_at' => __('workshift.break_edit_not_shortening')]);
        }
        $this->assertBreak($break, '2026-12-21 11:00:00', '2026-12-21 11:45:00');
        $this->assertSame(0, ShiftBreakChange::count());

        $this->post("/admin/workshifts/{$break->work_shift_id}/breaks", ['started_at' => '2026-12-21T09:00', 'ended_at' => '2026-12-21T09:30'])->assertNotFound();
        $this->assertSame(['DELETE', 'PATCH'], collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'admin/') && str_contains($r->uri(), 'breaks'))
            ->flatMap(fn ($r) => $r->methods())->sort()->values()->all());
    }

    public function test_shortening_keeps_stored_seconds_and_stays_inside_the_old_break(): void
    {
        $break = $this->pause($this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00'), '2026-12-21 11:00:30', '2026-12-21 11:45:40');

        $this->shorten($break, '2026-12-21T12:00', '2026-12-21T12:30')->assertSessionHas('success');
        $this->assertBreak($break, '2026-12-21 11:00:30', '2026-12-21 11:30:00');

        $break->update(['ended_at' => '2026-12-21 11:45:40']);
        $this->shorten($break, '2026-12-21T12:10', '2026-12-21T12:45')->assertSessionHas('success');
        $this->assertBreak($break, '2026-12-21 11:10:00', '2026-12-21 11:45:40');
    }

    public function test_break_of_another_shift_is_not_found_before_the_input_is_checked(): void
    {
        $foreign = $this->shiftWithBreak();
        $own = $this->shift('2026-12-22 06:00:00', '2026-12-22 14:00:00');

        $this->shorten($foreign, 'quatsch', '', $own)->assertNotFound();
        $this->delete(route('admin.workshifts.breaks.destroy', [$own, $foreign]))->assertNotFound();
        $this->assertBreak($foreign, '2026-12-21 11:00:00', '2026-12-21 11:45:00');
    }

    public function test_without_permission_forbidden_before_not_found_and_validation(): void
    {
        $break = $this->shiftWithBreak();
        $other = $this->shift('2026-12-22 06:00:00', '2026-12-22 14:00:00');
        $role = Role::create(['slug' => 'office', 'name' => 'Büro']);
        $role->permissions()->attach(Permission::create(['slug' => 'workshifts.view', 'name' => 'Schichten anzeigen', 'group' => 'workshifts']));
        $office = $this->user('Büro');
        $office->assignRole($role);

        // EnsureAdmin läßt heute nur Administratoren durch; die Berechtigung muß auch ohne diese Tür halten.
        $this->withoutMiddleware(EnsureAdmin::class)->actingAs($office->fresh());
        foreach ([$break->work_shift_id, $other->id] as $shift) {
            $this->patch(route('admin.workshifts.breaks.shorten', [$shift, $break]), ['started_at' => 'quatsch'])->assertForbidden();
            $this->delete(route('admin.workshifts.breaks.destroy', [$shift, $break]))->assertForbidden();
        }
        $this->get(route('admin.workshifts.show', $break->work_shift_id))->assertOk()
            ->assertSee('12:00–12:45')->assertDontSee(route('admin.workshifts.breaks.shorten', [$break->work_shift_id, $break]), false);

        $role->permissions()->attach(Permission::create(['slug' => 'workshifts.edit', 'name' => 'Pausen kürzen', 'group' => 'workshifts']));
        $this->actingAs($office->fresh())
            ->patch(route('admin.workshifts.breaks.shorten', [$break->work_shift_id, $break]), ['started_at' => '2026-12-21T12:00', 'ended_at' => '2026-12-21T12:30'])
            ->assertSessionHas('success');
    }

    public function test_existing_administrator_role_may_edit_without_any_stored_permission(): void
    {
        // So sieht eine bestehende Installation aus: Rolle aus der Migration, keine Zeile in permissions.
        $this->assertSame(0, DB::table('permissions')->count());
        $this->assertArrayHasKey('workshifts.edit', app(PermissionRegistry::class)->getPermissions());
        $this->assertTrue($this->admin->can('workshifts.edit'));
        $this->assertFalse($this->driver->can('workshifts.edit'));
    }

    public function test_running_shift_shows_breaks_but_refuses_changes(): void
    {
        $shift = $this->shift('2026-12-23 06:00:00', null);
        $break = $this->pause($shift, '2026-12-23 08:00:00', '2026-12-23 08:30:00');
        $this->pause($shift, '2026-12-23 11:00:00', null);

        $this->shorten($break, '2026-12-23T09:00', '2026-12-23T09:10')->assertSessionHasErrors(['ended_at' => __('workshift.break_edit_shift_running')]);
        $this->delete(route('admin.workshifts.breaks.destroy', [$shift, $break]))->assertSessionHas('error', __('workshift.break_edit_shift_running'));
        $this->assertSame(2, ShiftBreak::count());

        $this->get(route('admin.workshifts.show', $shift))->assertOk()->assertSee('09:00–09:30')->assertSee(__('me.running'))
            ->assertDontSee(route('admin.workshifts.breaks.shorten', [$shift, $break]), false);
        $this->get(route('admin.workshifts.index'))->assertOk()->assertSee(__('workshift.status_active'));
        $this->report()->assertSee(__('overview.driver_report_running'))->assertDontSee(__('overview.driver_report_no_jobs_or_shifts'));
    }

    public function test_open_break_in_a_finished_shift_is_refused_with_a_message_not_an_error_page(): void
    {
        $shift = $this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00');
        $open = $this->pause($shift, '2026-12-21 11:00:00', null);

        $this->shorten($open, '2026-12-21T12:00', '2026-12-21T12:30')->assertSessionHasErrors(['ended_at' => __('workshift.break_edit_open')]);
        $this->actingAs($this->driver)
            ->patch(route('driver.me.breaks.extend', [$shift, $open]), ['started_at' => '2026-12-21T12:00', 'ended_at' => '2026-12-21T12:30'])
            ->assertSessionHasErrors(['ended_at' => __('workshift.break_edit_open')]);
        $this->assertBreak($open, '2026-12-21 11:00:00', null);

        // Löschen bleibt der einzige Ausweg, deshalb muß die Seite ihn anbieten.
        $this->actingAs($this->admin)->get(route('admin.workshifts.show', $shift))->assertOk()
            ->assertDontSee('name="started_at"', false)->assertSee('delete-break-'.$open->id);
    }

    public function test_refused_input_reopens_the_form_with_the_typed_values(): void
    {
        $break = $this->shiftWithBreak();
        $page = route('admin.workshifts.show', $break->work_shift_id);

        $this->actingAs($this->admin)->from($page)->followingRedirects()
            ->patch(route('admin.workshifts.breaks.shorten', [$break->work_shift_id, $break]), ['form' => $break->id, 'started_at' => '2026-12-21T12:00', 'ended_at' => '2026-12-21T13:00'])
            ->assertSee('<details open', false)->assertSee('value="2026-12-21T13:00"', false)->assertSee(__('workshift.break_edit_not_shortening'));
    }

    public function test_list_shows_breaks_work_time_and_manual_mark(): void
    {
        $break = $this->shiftWithBreak();
        $this->pause($break->workShift, '2026-12-21 08:00:00', '2026-12-21 08:10:00');
        $break->workShift->update(['paid_break_max_minutes' => 15]);
        $this->shift('2026-12-21 09:00:00', '2026-12-21 10:00:00', null, ['is_manual' => true]);

        $this->actingAs($this->admin)->get(route('admin.workshifts.index'))->assertOk()
            ->assertSee('0:55')->assertSee(__('me.breaks_deducted').' 0:45')->assertSee('7:15')
            ->assertSee('Nachgetragener Einsatz')->assertSee(__('me.contained'))->assertSee('0:00');
        $this->get(route('admin.workshifts.show', WorkShift::where('is_manual', true)->sole()))->assertOk()
            ->assertSee('Nachgetragener Einsatz')->assertSee(__('me.contained'));
        $this->get(route('admin.workshifts.show', $break->work_shift_id))
            ->assertSee(__('me.break_paid'))->assertSee('0:55, '.__('me.breaks_deducted').' 0:45');
    }

    public function test_list_values_do_not_depend_on_the_page_and_cost_no_query_per_row(): void
    {
        $anna = $this->user('Anna', 'driver');
        // Die echte Schicht liegt auf Seite 2, ihre Nachträge auf Seite 1.
        $this->shift('2026-12-01 00:00:00', '2026-12-20 00:00:00');
        for ($i = 0; $i < 24; $i++) {
            $this->shift("2026-12-10 $i:00:00", "2026-12-10 $i:30:00", null, ['is_manual' => true]);
        }
        $this->shift('2026-12-21 06:00:00', '2026-12-21 07:00:00', $anna);

        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            $queries += (int) str_contains($q->sql, 'work_shifts');
        });
        $response = $this->actingAs($this->admin)->get(route('admin.workshifts.index'))->assertOk();

        $this->assertSame(24, substr_count($response->getContent(), __('me.contained')));
        $this->assertLessThan(15, $queries);
    }

    public function test_shifts_of_an_anonymized_driver_stay_visible(): void
    {
        $break = $this->shiftWithBreak();
        $this->driver->forceFill(['anonymized_at' => now()])->save();

        $this->actingAs($this->admin)->get(route('admin.workshifts.index'))->assertOk()->assertSee($this->driver->displayName());
        $this->get(route('admin.workshifts.show', $break->work_shift_id))->assertOk()->assertSee($this->driver->displayName());
    }

    public function test_driver_report_counts_work_time_without_any_job(): void
    {
        $this->shiftWithBreak();
        $this->shift('2026-12-22 06:00:00', '2026-12-22 10:00:00');
        $this->shift('2026-12-21 07:00:00', '2026-12-21 08:00:00', null, ['is_manual' => true]);
        $this->shift('2026-12-23 06:00:00', null);

        $response = $this->report()
            ->assertSee('12:00')->assertSee('45 min')->assertSee('11:15')->assertSee('6:00')
            ->assertSee(__('overview.driver_report_no_jobs'));
        // Enthaltener Nachtrag und laufende Schicht zählen nicht als Schicht.
        $this->assertSame(['shifts' => 2, 'shift_seconds' => 43200, 'break_seconds' => 2700, 'deducted_seconds' => 2700, 'work_seconds' => 40500],
            $response->viewData('shiftTotals'));
    }

    public function test_driver_report_with_jobs_and_with_nothing(): void
    {
        $break = $this->shiftWithBreak();
        $object = CustomerObject::create(['customer_id' => Customer::create(['name' => 'Aldi Süd'])->id, 'name' => 'Parkplatz']);
        Job::create(['customer_id' => $object->customer_id, 'customer_object_id' => $object->id, 'user_id' => $this->driver->id, 'work_shift_id' => $break->work_shift_id,
            'type' => 'raumen', 'started_at' => '2026-12-21 09:00:00', 'ended_at' => '2026-12-21 10:00:20']);

        $this->report()->assertSee('Aldi Süd')->assertSee('7:15')->assertDontSee(__('overview.driver_report_no_jobs'));
        $this->report(['from' => '2026-12-01', 'to' => '2026-12-02'])->assertSee(__('overview.driver_report_no_jobs_or_shifts'));
    }
}
