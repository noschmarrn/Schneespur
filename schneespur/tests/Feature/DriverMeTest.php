<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\DsgvoConfirmation;
use App\Models\Job;
use App\Models\Setting;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkShift;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class DriverMeTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        config(['app.display_timezone' => 'Europe/Berlin']);
        // Mittwoch
        Carbon::setTestNow('2026-12-23 12:00:00');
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

    private function add(WorkShift $shift, string $start, string $end)
    {
        return $this->actingAs($this->driver)
            ->post(route('driver.me.breaks.store', $shift), ['started_at' => $start, 'ended_at' => $end]);
    }

    private function extend(ShiftBreak $break, string $start, string $end)
    {
        return $this->actingAs($this->driver)
            ->patch(route('driver.me.breaks.extend', [$break->work_shift_id, $break]), ['started_at' => $start, 'ended_at' => $end]);
    }

    private function assertBreak(ShiftBreak $break, string $start, string $end): void
    {
        $break->refresh();
        $this->assertSame([$start, $end], [(string) $break->started_at, (string) $break->ended_at]);
    }

    public function test_shows_own_master_data_but_not_the_internal_notes(): void
    {
        $vehicle = Vehicle::create(['name' => 'Unimog 7', 'license_plate' => 'PA-X 1']);
        $this->driver->update(['phone' => '0851 4711', 'notes' => 'Geheime Chefnotiz', 'default_vehicle_id' => $vehicle->id]);

        $this->actingAs($this->driver)->get('/driver/me')->assertOk()
            ->assertSee('Max Muster')->assertSee($this->driver->email)
            ->assertSee('0851 4711')->assertSee('Unimog 7')
            ->assertDontSee('Geheime Chefnotiz');
    }

    public function test_shows_latest_confirmed_privacy_text_rendered_like_the_onboarding(): void
    {
        Setting::set('company_name', 'Winterdienst Huber');
        foreach (['2026-01-02' => 'Alter Text', '2026-11-03' => '## Neuer Text'] as $date => $text) {
            DsgvoConfirmation::create([
                'driver_id' => $this->driver->id, 'confirmed_at' => $date.' 10:00:00', 'signed_by' => 'Max',
                'notice_text_snapshot' => $text, 'notice_language' => 'de', 'template_version' => 1,
            ]);
        }

        $this->actingAs($this->driver)->get('/driver/me')
            ->assertSee('<h2>Neuer Text</h2>', false)->assertSee('03.11.2026')->assertDontSee('Alter Text');
    }

    public function test_default_period_is_the_current_week_by_configured_week_start(): void
    {
        $this->shift('2026-12-20 08:00:00', '2026-12-20 10:00:00'); // Sonntag
        $this->shift('2026-12-21 08:00:00', '2026-12-21 11:00:00'); // Montag
        $monday = WorkShift::firstWhere('started_at', '2026-12-21 08:00:00');
        $sunday = WorkShift::firstWhere('started_at', '2026-12-20 08:00:00');

        Setting::set('week_starts_on', '1');
        $this->actingAs($this->driver)->get('/driver/me')
            ->assertSee(route('driver.me.shift', $monday))->assertDontSee(route('driver.me.shift', $sunday));

        Setting::set('week_starts_on', '7');
        $this->refreshApplicationFormatter();
        $this->get('/driver/me')
            ->assertSee(route('driver.me.shift', $monday))->assertSee(route('driver.me.shift', $sunday));
    }

    private function refreshApplicationFormatter(): void
    {
        $this->app->forgetInstance(\App\Services\Format\Formatter::class);
    }

    public function test_period_filter_uses_local_days_and_survives_nonsense(): void
    {
        // 23:30 UTC am 9. ist in Berlin der 10.
        $shift = $this->shift('2026-12-09 23:30:00', '2026-12-10 03:00:00');
        $url = route('driver.me.shift', $shift);

        $this->actingAs($this->driver)->get('/driver/me?from=2026-12-10&to=2026-12-10')->assertSee($url);
        $this->get('/driver/me?from=2026-12-09&to=2026-12-09')->assertDontSee($url);
        $this->get('/driver/me?from[]=x&to=2026-99-99')->assertOk();
    }

    public function test_list_shows_work_time_total_running_and_contained_shifts(): void
    {
        $shift = $this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00');
        $this->pause($shift, '2026-12-21 10:00:00', '2026-12-21 10:45:00');
        $this->shift('2026-12-21 07:00:00', '2026-12-21 08:00:00', null, ['is_manual' => true]);
        $this->shift('2026-12-23 11:00:00', null);

        $this->actingAs($this->driver)->get('/driver/me')
            ->assertSee('7:15')->assertSee('0:00')
            ->assertSee(__('me.contained'))->assertSee(__('me.running'));
    }

    public function test_detail_shows_jobs_breaks_paid_mark_and_log(): void
    {
        $shift = $this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00', null, ['paid_break_max_minutes' => 15]);
        $this->pause($shift, '2026-12-21 08:00:00', '2026-12-21 08:10:00');
        $object = CustomerObject::create(['customer_id' => Customer::create(['name' => 'Aldi Süd'])->id, 'name' => 'Parkplatz']);
        Job::create(['customer_id' => $object->customer_id, 'customer_object_id' => $object->id, 'user_id' => $this->driver->id, 'work_shift_id' => $shift->id,
            'type' => 'raumen', 'started_at' => '2026-12-21 09:00:00', 'ended_at' => '2026-12-21 10:00:00']);
        $this->add($shift, '2026-12-21T12:00', '2026-12-21T12:30')->assertSessionHas('success');

        $this->get(route('driver.me.shift', $shift))->assertOk()
            ->assertSee('Aldi Süd')->assertSee('09:00')->assertSee(__('me.break_paid'))
            ->assertSee('7:30')
            ->assertSeeText('Max Muster hat Pause 12:00–12:30 nachgetragen');
    }

    public function test_foreign_shifts_and_breaks_are_not_found_even_for_a_driving_admin(): void
    {
        $foreign = $this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00', $this->user('Andere', 'driver'));
        $foreignBreak = $this->pause($foreign, '2026-12-21 08:00:00', '2026-12-21 08:30:00');
        $times = ['started_at' => '2026-12-21T09:00', 'ended_at' => '2026-12-21T10:00'];

        foreach ([$this->driver, $this->user('Chef', 'admin', 'driver')] as $user) {
            $own = $this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00', $user);
            $this->actingAs($user);
            $this->get(route('driver.me.shift', $foreign))->assertNotFound();
            $this->post(route('driver.me.breaks.store', $foreign), $times)->assertNotFound();
            $this->patch(route('driver.me.breaks.extend', [$foreign, $foreignBreak]), $times)->assertNotFound();
            $this->patch(route('driver.me.breaks.extend', [$own, $foreignBreak]), $times)->assertNotFound();
        }
        $this->assertSame(1, ShiftBreak::count());
        $this->assertBreak($foreignBreak, '2026-12-21 08:00:00', '2026-12-21 08:30:00');
    }

    public function test_extending_works_shortening_is_refused_and_no_delete_route_exists(): void
    {
        $break = $this->pause($this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00'), '2026-12-21 11:00:00', '2026-12-21 11:30:00');

        $this->extend($break, '2026-12-21T12:00', '2026-12-21T12:45')->assertSessionHas('success');
        $this->assertBreak($break, '2026-12-21 11:00:00', '2026-12-21 11:45:00');

        $this->extend($break, '2026-12-21T12:10', '2026-12-21T12:45')
            ->assertSessionHasErrors(['ended_at' => __('workshift.break_edit_not_extending')]);
        $this->assertBreak($break, '2026-12-21 11:00:00', '2026-12-21 11:45:00');

        $this->delete(route('driver.me.breaks.extend', [$break->work_shift_id, $break]))->assertStatus(405);
        $this->assertEmpty(collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'driver/me') && in_array('DELETE', $r->methods())));
    }

    public function test_break_stored_with_seconds_is_extendable_from_the_prefilled_minutes(): void
    {
        $break = $this->pause($this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00'), '2026-12-21 11:00:30', '2026-12-21 11:30:45');

        $this->actingAs($this->driver)->get(route('driver.me.shift', $break->work_shift_id))
            ->assertSee('value="2026-12-21T12:00"', false)->assertSee('value="2026-12-21T12:30"', false);

        $this->extend($break, '2026-12-21T12:00', '2026-12-21T12:40')->assertSessionHas('success');
        $this->assertBreak($break, '2026-12-21 11:00:30', '2026-12-21 11:40:00');
        $this->extend($break, '2026-12-21T11:50', '2026-12-21T12:40')->assertSessionHas('success');
        $this->assertBreak($break, '2026-12-21 10:50:00', '2026-12-21 11:40:00');
    }

    public function test_break_over_midnight(): void
    {
        $shift = $this->shift('2026-12-21 18:00:00', '2026-12-22 04:00:00');
        $this->add($shift, '2026-12-21T23:50', '2026-12-22T00:20')->assertSessionHas('success');

        $this->assertBreak(ShiftBreak::sole(), '2026-12-21 22:50:00', '2026-12-21 23:20:00');
        $this->get(route('driver.me.shift', $shift))->assertSee('21.12.2026 23:50–22.12.2026 00:20');
    }

    public function test_double_hour_is_read_so_that_the_break_fits(): void
    {
        // 25.10.2026: 02:00–03:00 gibt es zweimal, erst 00:xx UTC, dann 01:xx UTC.
        $second = $this->shift('2026-10-25 01:00:00', '2026-10-25 06:00:00');
        $this->add($second, '2026-10-25T02:15', '2026-10-25T02:45')->assertSessionHas('success');
        $this->assertBreak(ShiftBreak::sole(), '2026-10-25 01:15:00', '2026-10-25 01:45:00');

        // 02:50 bis 02:10 geht nur über die Umstellung hinweg.
        $second->delete();
        $both = $this->shift('2026-10-24 20:00:00', '2026-10-25 06:00:00');
        $this->add($both, '2026-10-25T02:50', '2026-10-25T02:10')->assertSessionHas('success');
        $break = ShiftBreak::sole();
        $this->assertBreak($break, '2026-10-25 00:50:00', '2026-10-25 01:10:00');

        // Unveränderter Beginn bleibt in der ersten Stunde, das neue Ende liegt in der zweiten.
        $this->extend($break, '2026-10-25T02:50', '2026-10-25T02:55')->assertSessionHas('success');
        $this->assertBreak($break, '2026-10-25 00:50:00', '2026-10-25 01:55:00');
    }

    public function test_time_skipped_by_the_clock_change_is_refused(): void
    {
        $shift = $this->shift('2026-03-28 20:00:00', '2026-03-29 06:00:00');
        $this->add($shift, '2026-03-29T02:30', '2026-03-29T03:30')->assertSessionHasErrors(['started_at' => __('me.time_skipped')]);
        $this->assertSame(0, ShiftBreak::count());
    }

    public function test_bad_input_is_refused_with_input_kept(): void
    {
        $shift = $this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00');

        $this->add($shift, 'gestern', '2026-12-21T12:30')->assertSessionHasErrors('started_at');
        $this->add($shift, '2026-12-21T12:30', '2026-12-21T12:30')
            ->assertSessionHasErrors(['ended_at' => __('workshift.break_edit_end_not_after_start')])
            ->assertSessionHasInput('started_at', '2026-12-21T12:30');
        $this->assertSame(0, ShiftBreak::count());
    }

    public function test_running_shift_offers_no_editing_and_refuses_it(): void
    {
        $shift = $this->shift('2026-12-23 06:00:00', null);
        $this->pause($shift, '2026-12-23 11:00:00', null);

        $this->actingAs($this->driver)->get(route('driver.me.shift', $shift))->assertOk()
            ->assertSee(__('me.running'))->assertDontSee(route('driver.me.breaks.store', $shift));
        $this->add($shift, '2026-12-23T08:00', '2026-12-23T08:30')
            ->assertSessionHasErrors(['ended_at' => __('workshift.break_edit_shift_running')]);
    }

    public function test_twelve_hour_format_shows_midnight_and_noon(): void
    {
        Setting::set('time_format', '12h');
        $shift = $this->shift('2026-12-20 23:00:00', '2026-12-21 11:00:00');

        $this->actingAs($this->driver)->get(route('driver.me.shift', $shift))
            ->assertSee('12:00 AM')->assertSee('12:00 PM');
    }

    public function test_log_component_handles_deleted_and_anonymized_actors(): void
    {
        $shift = $this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00');
        $times = ['old_started_at' => '2026-12-21 11:00:00', 'old_ended_at' => '2026-12-21 11:30:00'];
        $gone = $this->user('Anna Weg');
        $gone->forceFill(['anonymized_at' => now()])->save();
        ShiftBreakChange::create(['work_shift_id' => $shift->id, 'user_id' => null, 'action' => 'delete'] + $times);
        ShiftBreakChange::create(['work_shift_id' => $shift->id, 'user_id' => $gone->id, 'action' => 'shorten',
            'new_started_at' => '2026-12-21 11:00:00', 'new_ended_at' => '2026-12-21 11:10:00'] + $times);

        $text = strip_tags(Blade::render('<x-shift-break-log :shift="$shift" />', ['shift' => $shift]));

        $this->assertStringContainsString(__('workshift.log_deleted_user').' hat Pause 12:00–12:30 gelöscht', $text);
        $this->assertStringContainsString($gone->displayName().' hat Pause 12:00–12:30 auf 12:00–12:10 gekürzt', $text);
        $this->assertStringNotContainsString('Anna', $text);
    }

    public function test_old_profile_page_is_closed_for_pure_drivers_only(): void
    {
        $this->actingAs($this->driver)->get('/profile')->assertRedirect(route('driver.me'));
        $this->patch('/profile', ['name' => 'Neu', 'email' => 'neu@test.local'])->assertForbidden();
        $this->delete('/profile', ['password' => 'password'])->assertForbidden();
        $this->assertSame('Max Muster', $this->driver->fresh()->name);

        $this->actingAs($this->user('Chef', 'admin', 'driver'))->get('/profile')->assertOk();
    }

    public function test_person_icon_leads_to_the_area(): void
    {
        $this->actingAs($this->driver)->get('/driver')
            ->assertSee('href="'.route('driver.me').'"', false)->assertSee('aria-label="'.__('me.title').'"', false);
    }

    public function test_badge_in_the_header_shows_a_running_shift_on_every_driver_page(): void
    {
        $this->actingAs($this->driver)->get('/driver/me')->assertSee(__('driver.shift_inactive'));
        $this->shift('2026-12-23 06:00:00', null);
        foreach (['/driver', '/driver/me', '/driver/jobs'] as $page) {
            $this->get($page)->assertSeeInOrder(['data-shift-text', __('driver.shift_active'), '</nav>'], false);
        }
    }

    private function makeJob(WorkShift $shift, string $start, string $end): void
    {
        $object = CustomerObject::first() ?? CustomerObject::create(['customer_id' => Customer::create(['name' => 'K'])->id, 'name' => 'O']);
        Job::create(['customer_id' => $object->customer_id, 'customer_object_id' => $object->id, 'user_id' => $shift->user_id,
            'work_shift_id' => $shift->id, 'type' => 'raumen', 'started_at' => $start, 'ended_at' => $end]);
    }

    public function test_typed_minutes_meet_shift_start_and_end_with_seconds(): void
    {
        $shift = $this->shift('2026-12-21 05:00:30', '2026-12-21 13:00:30');

        $this->add($shift, '2026-12-21T06:00', '2026-12-21T06:20')->assertSessionHas('success');
        $this->assertBreak(ShiftBreak::latest('id')->first(), '2026-12-21 05:00:30', '2026-12-21 05:20:00');
        $this->add($shift, '2026-12-21T13:30', '2026-12-21T14:00')->assertSessionHas('success');
        $this->assertBreak(ShiftBreak::latest('id')->first(), '2026-12-21 12:30:00', '2026-12-21 13:00:30');
    }

    public function test_typed_minutes_meet_jobs_of_any_shift_of_the_driver(): void
    {
        $shift = $this->shift('2026-12-21 05:00:00', '2026-12-21 14:00:00');
        $manual = $this->shift('2026-12-21 09:00:00', '2026-12-21 11:00:30', null, ['is_manual' => true]);
        $this->makeJob($manual, '2026-12-21 09:00:00', '2026-12-21 11:00:30');
        $this->makeJob($shift, '2026-12-21 11:30:30', '2026-12-21 12:30:30');

        $this->add($shift, '2026-12-21T12:00', '2026-12-21T12:30')->assertSessionHas('success');
        $break = ShiftBreak::sole();
        $this->assertBreak($break, '2026-12-21 11:00:30', '2026-12-21 11:30:30');

        $break->update(['started_at' => '2026-12-21 11:10:00', 'ended_at' => '2026-12-21 11:20:00']);
        $this->extend($break, '2026-12-21T12:00', '2026-12-21T12:30')->assertSessionHas('success');
        $this->assertBreak($break, '2026-12-21 11:00:30', '2026-12-21 11:30:30');
    }

    public function test_typed_minutes_meet_other_breaks(): void
    {
        $shift = $this->shift('2026-12-21 05:00:00', '2026-12-21 14:00:00');
        $this->pause($shift, '2026-12-21 08:50:00', '2026-12-21 09:00:30');
        $this->pause($shift, '2026-12-21 09:30:30', '2026-12-21 09:40:00');

        $this->add($shift, '2026-12-21T10:00', '2026-12-21T10:30')->assertSessionHas('success');
        $this->assertBreak(ShiftBreak::latest('id')->first(), '2026-12-21 09:00:30', '2026-12-21 09:30:30');
    }

    public function test_no_snapping_where_it_would_turn_the_period_around(): void
    {
        $shift = $this->shift('2026-12-21 05:00:00', '2026-12-21 14:00:00');
        $this->makeJob($shift, '2026-12-21 11:00:30', '2026-12-21 11:30:30');

        // Gleiche Minute bleibt leer, auch wenn das Einsatzende sie zu 30 Sekunden strecken könnte.
        $this->add($shift, '2026-12-21T12:00', '2026-12-21T12:00')
            ->assertSessionHasErrors(['ended_at' => __('workshift.break_edit_end_not_after_start')]);
        // Eine Minute früher ist eine echte Überschneidung.
        $this->add($shift, '2026-12-21T12:29', '2026-12-21T12:40')->assertSessionHasErrors('ended_at');
        $this->assertSame(0, ShiftBreak::count());
    }

    public function test_breaks_with_seconds_add_up_on_the_page(): void
    {
        $this->assertSame(['0:59', '1:00', '1:00', '9:00', '0:00'], array_map(format_hours(...), [3569, 3570, 3600, 32370, 29]));
    }

    public function test_foreign_shift_is_not_found_before_the_input_is_checked(): void
    {
        $foreign = $this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00', $this->user('Andere', 'driver'));
        $this->add($foreign, 'quatsch', '')->assertNotFound();
        $this->extend($this->pause($foreign, '2026-12-21 08:00:00', '2026-12-21 08:30:00'), 'quatsch', '')->assertNotFound();
    }

    public function test_badge_shows_a_running_break_on_every_driver_page(): void
    {
        $this->pause($this->shift('2026-12-23 06:00:00', null), '2026-12-23 11:00:00', null);
        $this->actingAs($this->driver);
        foreach (['/driver', '/driver/me', '/driver/jobs'] as $page) {
            $this->get($page)->assertSeeInOrder(['data-shift-badge', 'bg-amber-900', 'data-shift-text', __('driver.break_active'), '</nav>'], false);
        }
    }

    public function test_log_is_in_the_order_of_the_changes(): void
    {
        $this->assertStringContainsString('order by "id"', WorkShift::make()->breakChanges()->toSql());
    }
}
