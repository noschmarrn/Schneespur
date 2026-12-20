<?php

namespace Tests\Feature;

use App\Enums\LifecyclePoint;
use App\Enums\UserRole;
use App\Events\Shift\ShiftBreakEnded;
use App\Events\Shift\ShiftBreakStarted;
use App\Events\Shift\WorkShiftEnded;
use App\Events\Shift\WorkShiftStarted;
use App\Exceptions\JobLifecycleException;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\ShiftBreak;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\Extension\LifecycleFieldRegistry;
use App\Services\JobLifecycleService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Pausen im Dienst: Drücken, Nachsenden aus dem Funkloch und das automatische
 * Ende durch Einsatzstart und Schichtende. Grundsatz: dieselbe Zeit ist nie
 * zugleich Pause und Einsatz, und eine Wiederholung ändert nichts.
 */
class ShiftBreakLifecycleTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    private CustomerObject $object;

    private JobLifecycleService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Carbon::setTestNow('2026-11-26 16:00:00');

        $this->driver = User::create(['name' => 'Fahrer', 'email' => 'break-driver@test.local', 'password' => Hash::make('x')]);
        $this->driver->role = UserRole::Driver;
        $this->driver->dsgvo_informed_at = now();
        $this->driver->confirmed_version = 99;
        $this->driver->save();
        $this->driver = $this->driver->fresh();

        $customer = Customer::create(['name' => 'Kunde']);
        $this->object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Aldi']);
        $this->service = app(JobLifecycleService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse('2026-11-26 '.$time);
    }

    private function shift(string $from = '08:00', ?string $to = null): WorkShift
    {
        return WorkShift::create(['user_id' => $this->driver->id, 'started_at' => $this->at($from), 'ended_at' => $to ? $this->at($to) : null]);
    }

    private function job(WorkShift $shift, string $from, ?string $to = null): Job
    {
        return Job::create([
            'work_shift_id' => $shift->id, 'user_id' => $this->driver->id,
            'customer_id' => $this->object->customer_id, 'customer_object_id' => $this->object->id,
            'type' => 'raumen', 'started_at' => $this->at($from), 'ended_at' => $to ? $this->at($to) : null,
        ]);
    }

    private function pause(WorkShift $shift, string $from, ?string $to = null): ShiftBreak
    {
        return $shift->breaks()->create(['started_at' => $this->at($from), 'ended_at' => $to ? $this->at($to) : null]);
    }

    /** Wie aus der Offline-Warteschlange: mit Gerätezeit. */
    private function replay(string $route, string $time, array $data = [])
    {
        return $this->send($route, $data + ['client_occurred_at' => $this->at($time)->getTimestampMs()]);
    }

    private function send(string $route, array $data = [])
    {
        return $this->actingAs($this->driver)->post(route($route), $data);
    }

    /** @param list<string> $expected z. B. ['12:00:00-12:40:00', '13:00:00-'] */
    private function assertBreaks(array $expected): void
    {
        $this->assertSame($expected, ShiftBreak::orderBy('started_at')->orderBy('id')->get()
            ->map(fn (ShiftBreak $b) => $b->started_at->format('H:i:s').'-'.$b->ended_at?->format('H:i:s'))->all());
    }

    // --- online ---

    public function test_break_needs_a_running_shift(): void
    {
        $this->shift('08:00', '15:00');

        $this->send('driver.break.start')->assertRedirect()->assertSessionHas('error');
        $this->assertBreaks([]);
    }

    public function test_break_is_refused_during_a_running_job(): void
    {
        $this->job($this->shift(), '09:00');

        $this->send('driver.break.start')->assertRedirect()->assertSessionHas('error', __('workshift.break_error_job_running'));
        $this->assertBreaks([]);
    }

    public function test_start_and_end_a_break(): void
    {
        Event::fake([ShiftBreakStarted::class, ShiftBreakEnded::class]);
        $this->shift();

        $this->send('driver.break.start')->assertSessionHas('success', __('workshift.break_started'));
        Carbon::setTestNow('2026-11-26 16:20:00');
        $this->send('driver.break.end')->assertSessionHas('success', __('workshift.break_ended'));

        $this->assertBreaks(['16:00:00-16:20:00']);
        Event::assertDispatched(ShiftBreakStarted::class, fn ($e) => $e->user->id === $this->driver->id && $e->break->id === ShiftBreak::first()->id);
        Event::assertDispatchedTimes(ShiftBreakEnded::class, 1);
    }

    public function test_second_start_returns_the_same_break(): void
    {
        $shift = $this->shift();
        Event::fake([ShiftBreakStarted::class]);
        $first = $this->service->startBreak($this->driver);
        Carbon::setTestNow('2026-11-26 16:01:00');

        $this->assertTrue($first->is($this->service->startBreak($this->driver)));
        $this->send('driver.break.start')->assertSessionHas('success');
        $this->assertBreaks(['16:00:00-']);
        $this->assertTrue($first->is($this->service->findActiveBreak($this->driver)));
        Event::assertDispatchedTimes(ShiftBreakStarted::class, 1);
    }

    public function test_end_without_break_changes_nothing(): void
    {
        Event::fake([ShiftBreakEnded::class]);
        $this->pause($this->shift(), '12:00', '12:30');

        $this->send('driver.break.end')->assertSessionHas('success');

        $this->assertNull($this->service->endBreak($this->driver));
        $this->assertBreaks(['12:00:00-12:30:00']);
        Event::assertNotDispatched(ShiftBreakEnded::class);
    }

    public function test_end_shift_closes_the_open_break_at_the_same_moment(): void
    {
        Event::fake([ShiftBreakEnded::class]);
        $shift = $this->shift();
        $this->pause($shift, '15:30');

        $this->replay('driver.shift.end', '15:45')->assertSessionHas('success');

        $this->assertBreaks(['15:30:00-15:45:00']);
        $this->assertTrue($shift->fresh()->ended_at->equalTo($this->at('15:45')));
        Event::assertDispatchedTimes(ShiftBreakEnded::class, 1);
    }

    public function test_job_start_closes_the_open_break_and_says_so(): void
    {
        Event::fake([ShiftBreakEnded::class]);
        $this->pause($this->shift(), '15:30');

        $this->send('driver.job.start', ['customer_object_id' => $this->object->id, 'type' => 'raumen'])
            ->assertSessionHas('warning', __('driver.break_ended_by_job'));

        $this->assertBreaks(['15:30:00-16:00:00']);
        $this->assertSame('16:00', Job::firstOrFail()->started_at->format('H:i'));
        Event::assertDispatchedTimes(ShiftBreakEnded::class, 1);
    }

    /** Das Modul „tour“ setzt den Einsatzbeginn erst im Lifecycle-Feld auf die echte Zeit. */
    public function test_break_ends_at_the_job_start_a_module_handler_wrote(): void
    {
        app(LifecycleFieldRegistry::class)->registerField(
            LifecyclePoint::JobStart, 'real_start',
            ['critical' => true, 'persist' => fn ($job) => $job->update(['started_at' => $this->at('15:40')])],
        );
        $this->pause($this->shift(), '15:30');

        $this->service->startJob($this->driver, $this->object, 'raumen');

        $this->assertBreaks(['15:30:00-15:40:00']);
    }

    public function test_shift_start_freezes_the_paid_break_limit(): void
    {
        Setting::set('paid_break_max_minutes', 15, 'int');
        $shift = $this->service->startShift($this->driver);
        Setting::set('paid_break_max_minutes', 0, 'int');

        $this->assertSame(15, (int) $shift->fresh()->paid_break_max_minutes);
    }

    public function test_manual_job_inside_a_break_is_refused_with_the_period(): void
    {
        $this->pause($this->shift(), '12:00', '12:30');

        try {
            $this->service->createManualJob($this->driver, $this->object, 'raumen', $this->at('12:10'), $this->at('13:00'));
            $this->fail('Nachtrag in der Pause wurde angenommen.');
        } catch (JobLifecycleException $e) {
            $this->assertStringContainsString(format_datetime($this->at('12:00')), $e->getMessage());
            $this->assertStringContainsString(format_datetime($this->at('12:30')), $e->getMessage());
        }
        $this->assertSame(0, Job::count());
        $this->assertSame(1, WorkShift::count());
    }

    public function test_manual_job_inside_a_running_break_is_refused(): void
    {
        $this->pause($this->shift(), '12:00');

        $this->expectException(JobLifecycleException::class);
        $this->service->createManualJob($this->driver, $this->object, 'raumen', $this->at('12:10'), $this->at('13:00'));
    }

    public function test_manual_job_next_to_a_break_or_around_an_empty_one_is_fine(): void
    {
        $shift = $this->shift();
        $this->pause($shift, '12:00', '12:30');
        $this->pause($shift, '13:00', '13:00');

        $this->service->createManualJob($this->driver, $this->object, 'raumen', $this->at('12:30'), $this->at('13:30'));

        $this->assertSame(1, Job::count());
    }

    // --- Untergrenzen ---

    public function test_end_before_start_is_clamped(): void
    {
        $this->pause($this->shift(), '12:00');

        $this->replay('driver.break.end', '11:50')->assertSessionHas('success');

        $this->assertBreaks(['12:00:00-12:00:00']);
    }

    public function test_job_start_and_shift_end_are_not_before_the_last_break_end(): void
    {
        $shift = $this->shift();
        $this->pause($shift, '12:00', '12:30');

        $this->replay('driver.job.start', '12:10', ['customer_object_id' => $this->object->id, 'type' => 'raumen']);
        $job = Job::firstOrFail();
        $this->assertSame('12:30', $job->started_at->format('H:i'));

        $job->delete();
        $this->replay('driver.shift.end', '12:10');
        $this->assertSame('12:30', $shift->fresh()->ended_at->format('H:i'));
    }

    public function test_job_start_and_shift_end_are_not_before_an_open_break(): void
    {
        $shift = $this->shift();
        $this->pause($shift, '12:00');

        $this->replay('driver.job.start', '11:50', ['customer_object_id' => $this->object->id, 'type' => 'raumen']);
        $this->assertSame('12:00', Job::firstOrFail()->started_at->format('H:i'));
        $this->assertBreaks(['12:00:00-12:00:00']);

        Job::query()->delete();
        ShiftBreak::query()->delete();
        $this->pause($shift, '13:00');
        $this->replay('driver.shift.end', '12:50');
        $this->assertSame('13:00', $shift->fresh()->ended_at->format('H:i'));
        $this->assertBreaks(['13:00:00-13:00:00']);
    }

    public function test_service_applies_the_bound_itself(): void
    {
        // Der Controller rechnet vor der Sperre; inzwischen kann eine Pause dazugekommen sein.
        $shift = $this->shift();
        $this->pause($shift, '12:00', '12:30');

        $this->assertSame('12:30', $this->service->startJob($this->driver, $this->object, 'raumen', at: $this->at('12:10'))->started_at->format('H:i'));
        Job::query()->delete();
        $this->assertSame('12:30', $this->service->endShift($this->driver, at: $this->at('12:10'))->ended_at->format('H:i'));
    }

    // --- Nachzügler ---

    public function test_late_break_ends_at_the_job_start_that_followed(): void
    {
        Event::fake([ShiftBreakStarted::class, ShiftBreakEnded::class]);
        $this->job($this->shift(), '12:40');

        $this->replay('driver.break.start', '12:00')->assertSessionHas('success');

        $this->assertBreaks(['12:00:00-12:40:00']);
        Event::assertDispatchedTimes(ShiftBreakStarted::class, 1);
        Event::assertDispatchedTimes(ShiftBreakEnded::class, 1);
    }

    public function test_late_break_lands_in_the_shift_of_its_moment_and_can_be_ended_there(): void
    {
        $old = $this->shift('08:00', '15:00');
        $this->shift('15:30');

        $this->replay('driver.break.start', '12:00')->assertSessionHas('success');
        $this->assertBreaks(['12:00:00-15:00:00']);
        $this->assertSame($old->id, ShiftBreak::firstOrFail()->work_shift_id);

        Event::fake([ShiftBreakEnded::class]);
        $this->replay('driver.break.end', '12:30')->assertSessionHas('success');
        $this->assertBreaks(['12:00:00-12:30:00']);
        Event::assertDispatchedTimes(ShiftBreakEnded::class, 1);

        // Beide noch einmal: keine Änderung.
        $this->replay('driver.break.start', '12:00')->assertSessionHas('success');
        $this->replay('driver.break.end', '12:30')->assertSessionHas('success');
        $this->assertBreaks(['12:00:00-12:30:00']);
        Event::assertDispatchedTimes(ShiftBreakEnded::class, 1);
    }

    public function test_late_resume_older_than_a_day_keeps_its_moment(): void
    {
        $shift = WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-11-25 08:00:00']);
        $shift->breaks()->create(['started_at' => '2026-11-25 12:00:00']);

        $this->send('driver.break.end', ['client_occurred_at' => Carbon::parse('2026-11-25 12:30:00')->getTimestampMs()]);

        $this->assertSame('2026-11-25 12:30:00', ShiftBreak::firstOrFail()->ended_at->format('Y-m-d H:i:s'));
    }

    /** Sonst könnte der Fahrer eine selbst beendete Pause nachträglich kürzen. */
    public function test_late_resume_does_not_shorten_a_break_the_driver_ended(): void
    {
        $this->pause($this->shift(), '12:00', '12:30');

        $this->replay('driver.break.end', '12:10')->assertSessionHas('success');

        $this->assertBreaks(['12:00:00-12:30:00']);
    }

    /** Ein erneut gesendetes „Weiterarbeiten“ gehört zur alten Pause, nicht zur laufenden. */
    public function test_resent_resume_of_an_earlier_break_leaves_the_open_one_alone(): void
    {
        $shift = $this->shift();
        $this->pause($shift, '12:00', '12:30');
        $this->pause($shift, '14:00');

        $this->replay('driver.break.end', '12:30')->assertSessionHas('success');

        $this->assertBreaks(['12:00:00-12:30:00', '14:00:00-']);
    }

    public function test_start_inside_an_existing_break_creates_no_second_one(): void
    {
        $shift = $this->shift();
        $this->pause($shift, '12:00', '12:30');
        $this->pause($shift, '13:00', '13:00');

        $this->replay('driver.break.start', '12:10')->assertSessionHas('success');
        $this->send('driver.break.start', ['client_occurred_at' => $this->at('13:00')->getTimestampMs() + 400]);

        $this->assertBreaks(['12:00:00-12:30:00', '13:00:00-13:00:00']);
    }

    public function test_late_break_ends_where_the_next_break_begins(): void
    {
        $this->pause($this->shift(), '14:00');

        $this->replay('driver.break.start', '12:00');
        $this->replay('driver.break.end', '12:20');

        $this->assertBreaks(['12:00:00-12:20:00', '14:00:00-']);
    }

    /** Geräteuhr geht nach: gedrückt wurde nach dem Einsatzende, gemeldet wird ein Moment davor. */
    public function test_break_inside_a_finished_job_moves_to_its_end_and_is_recognised_again(): void
    {
        $shift = $this->shift();
        $this->job($shift, '11:00', '12:00');

        $this->replay('driver.break.start', '11:55')->assertSessionHas('success');
        $this->assertBreaks(['12:00:00-']);

        $this->replay('driver.break.end', '12:20');
        $this->replay('driver.break.start', '11:55')->assertSessionHas('success');
        $this->assertBreaks(['12:00:00-12:20:00']);
    }

    public function test_break_moved_out_of_a_job_never_reaches_into_the_next(): void
    {
        $shift = $this->shift();
        $this->job($shift, '11:00', '12:00');
        $this->job($shift, '12:00', '13:00');

        $this->replay('driver.break.start', '11:55');
        $this->replay('driver.break.start', '11:55');

        $this->assertBreaks(['12:00:00-12:00:00']);
    }

    public function test_late_break_inside_the_running_job_is_rejected(): void
    {
        $this->job($this->shift(), '12:00');

        $this->replay('driver.break.start', '12:30')->assertStatus(422);

        $this->assertBreaks([]);
    }

    public function test_break_never_overlaps_a_manual_job_of_another_shift(): void
    {
        $this->shift();
        $this->service->createManualJob($this->driver, $this->object, 'raumen', $this->at('12:15'), $this->at('13:00'));

        $this->replay('driver.break.start', '12:00');

        $this->assertBreaks(['12:00:00-12:15:00']);
    }

    public function test_rejected_replay_answers_422_and_online_redirects(): void
    {
        $this->replay('driver.break.start', '12:00')->assertStatus(422);
        $this->replay('driver.shift.end', '12:00')->assertStatus(422);
        $this->send('driver.shift.end')->assertRedirect()->assertSessionHas('error');

        $this->shift();
        $this->replay('driver.shift.start', '12:00')->assertStatus(422);
        $this->send('driver.shift.start')->assertRedirect()->assertSessionHas('error');
    }

    // --- Wiederholungen und alte Einträge ---

    private function day(string $date, string $time): int
    {
        return Carbon::parse("$date $time")->getTimestampMs();
    }

    /** @return list<string> */
    private function shifts(): array
    {
        return WorkShift::orderBy('id')->get()
            ->map(fn (WorkShift $s) => $s->started_at->format('d H:i').'-'.$s->ended_at?->format('d H:i'))->all();
    }

    public function test_whole_offline_chain_replays_in_order_and_again_without_change(): void
    {
        $start = ['customer_object_id' => $this->object->id, 'type' => 'raumen'];
        $chain = [
            ['driver.shift.start', '08:00:00', []],
            ['driver.job.start', '08:30:00', $start + ['client_ref' => 'a']],
            ['driver.job.end', '09:30:00', ['client_ref' => 'a']],
            ['driver.break.start', '09:30:00', []],
            ['driver.break.end', '10:00:00', []],
            ['driver.job.start', '10:00:00', $start + ['client_ref' => 'b']],
            ['driver.job.end', '11:00:00', ['client_ref' => 'b']],
            ['driver.shift.end', '11:10:00', []],
        ];

        foreach ([1, 2] as $round) {
            Event::fake([WorkShiftStarted::class, WorkShiftEnded::class, ShiftBreakStarted::class, ShiftBreakEnded::class]);
            foreach ($chain as [$route, $time, $data]) {
                $this->replay($route, $time, $data)->assertSessionHas('success');
            }

            $this->assertSame(['26 08:00-26 11:10'], $this->shifts());
            $this->assertBreaks(['09:30:00-10:00:00']);
            $this->assertSame(['08:30-09:30', '10:00-11:00'], Job::orderBy('id')->get()
                ->map(fn (Job $j) => $j->started_at->format('H:i').'-'.$j->ended_at->format('H:i'))->all());
            foreach ([WorkShiftStarted::class, WorkShiftEnded::class, ShiftBreakStarted::class, ShiftBreakEnded::class] as $event) {
                Event::assertDispatchedTimes($event, $round === 1 ? 1 : 0);
            }
        }
    }

    public function test_resent_shift_start_is_recognised(): void
    {
        $this->replay('driver.shift.start', '08:00')->assertSessionHas('success');
        Event::fake([WorkShiftStarted::class]);

        // Läuft noch: dieselbe Sekunde ist die Wiederholung, alles andere eine Ablehnung.
        $this->send('driver.shift.start', ['client_occurred_at' => $this->at('08:00')->getTimestampMs() + 700])->assertSessionHas('success');
        $this->replay('driver.shift.start', '08:05')->assertStatus(422);

        // Schon beendet: keine Geisterschicht ab 15:00, auch nicht am nächsten Tag.
        $this->replay('driver.shift.end', '15:00');
        $this->replay('driver.shift.start', '08:00')->assertSessionHas('success');
        Carbon::setTestNow('2026-11-28 09:00:00');
        $this->replay('driver.shift.start', '08:00')->assertSessionHas('success');

        $this->assertSame(['26 08:00-26 15:00'], $this->shifts());
        Event::assertNotDispatched(WorkShiftStarted::class);
    }

    /** Geräteuhr geht nach: die vorige Schicht endete online, die neue beginnt offline „davor“. */
    public function test_real_start_with_a_slow_clock_opens_a_shift_and_its_repeat_does_not(): void
    {
        $this->shift('08:00', '15:00');

        $this->replay('driver.shift.start', '14:58')->assertSessionHas('success');
        $this->assertSame(['26 08:00-26 15:00', '26 15:00-'], $this->shifts());
        $this->replay('driver.job.start', '14:59', ['customer_object_id' => $this->object->id, 'type' => 'raumen'])->assertSessionHas('success');
        $this->assertSame('15:00', Job::firstOrFail()->started_at->format('H:i'));
        $this->replay('driver.job.end', '15:20');

        // Wiederholung des verschobenen Starts: während der Schicht und danach.
        Event::fake([WorkShiftStarted::class]);
        $this->replay('driver.shift.start', '14:58')->assertSessionHas('success');
        $this->replay('driver.shift.end', '15:30');
        $this->replay('driver.shift.start', '14:58')->assertSessionHas('success');

        $this->assertSame(['26 08:00-26 15:00', '26 15:00-26 15:30'], $this->shifts());
        Event::assertNotDispatched(WorkShiftStarted::class);
    }

    public function test_new_shift_may_start_in_the_second_the_last_one_ended(): void
    {
        $this->shift('08:00', '15:00');

        $this->replay('driver.shift.start', '15:00')->assertSessionHas('success');

        $this->assertSame(['26 08:00-26 15:00', '26 15:00-'], $this->shifts());

        // Das Ende der ersten Schicht noch einmal: die neue läuft weiter.
        $this->replay('driver.shift.end', '15:00')->assertSessionHas('success');
        $this->assertSame(['26 08:00-26 15:00', '26 15:00-'], $this->shifts());
    }

    public function test_resent_shift_end_never_ends_todays_shift(): void
    {
        WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-11-25 08:00:00', 'ended_at' => '2026-11-25 15:00:00']);
        Event::fake([WorkShiftEnded::class]);

        $this->send('driver.shift.end', ['client_occurred_at' => $this->day('2026-11-25', '15:00')])->assertSessionHas('success');

        $this->shift('08:00');
        $this->send('driver.shift.end', ['client_occurred_at' => $this->day('2026-11-25', '15:00')])->assertSessionHas('success');
        $this->send('driver.shift.end', ['client_occurred_at' => $this->day('2026-11-25', '18:00')])->assertStatus(422);

        $this->assertSame(['25 08:00-25 15:00', '26 08:00-'], $this->shifts());
        Event::assertNotDispatched(WorkShiftEnded::class);
    }

    public function test_shift_repeats_ignore_manual_shifts_and_other_drivers(): void
    {
        $this->service->createManualJob($this->driver, $this->object, 'raumen', $this->at('12:00'), $this->at('13:00'));
        $other = User::create(['name' => 'B', 'email' => 'b@test.local', 'password' => Hash::make('x')]);
        WorkShift::create(['user_id' => $other->id, 'started_at' => $this->at('12:00'), 'ended_at' => $this->at('13:00')]);

        $this->replay('driver.shift.end', '12:30')->assertStatus(422);
        $this->replay('driver.shift.start', '12:30')->assertSessionHas('success');

        $this->assertNotNull($this->service->findActiveShift($this->driver));
    }

    public function test_break_older_than_a_day_stays_in_its_shift_while_another_runs(): void
    {
        $old = WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-11-24 08:00:00', 'ended_at' => '2026-11-24 15:00:00']);
        $today = $this->shift();

        $this->send('driver.break.start', ['client_occurred_at' => $this->day('2026-11-24', '12:00')])->assertSessionHas('success');
        $this->assertBreaks(['12:00:00-15:00:00']);
        $this->send('driver.break.end', ['client_occurred_at' => $this->day('2026-11-24', '12:30')])->assertSessionHas('success');

        $this->assertBreaks(['12:00:00-12:30:00']);
        $this->assertSame($old->id, ShiftBreak::firstOrFail()->work_shift_id);
        $this->assertSame(0, $today->breaks()->count());
    }

    public function test_old_break_actions_outside_any_shift_never_reach_todays_shift(): void
    {
        $this->pause($this->shift(), '12:00');

        $this->send('driver.break.start', ['client_occurred_at' => $this->day('2026-11-24', '12:00')])->assertStatus(422);
        $this->send('driver.break.end', ['client_occurred_at' => $this->day('2026-11-24', '12:30')])->assertSessionHas('success');

        $this->assertBreaks(['12:00:00-']);
    }

    /** Vor der ersten Pause des Fahrers: früher wurde der Zeitpunkt auf sie angehoben und kürzte sie auf null. */
    public function test_break_end_before_the_first_break_leaves_it_alone(): void
    {
        $this->pause($this->shift('08:00', '14:00'), '12:00', '14:00');
        $this->pause($this->shift('14:30'), '15:00');

        $this->replay('driver.break.end', '10:00')->assertSessionHas('success');

        $this->assertBreaks(['12:00:00-14:00:00', '15:00:00-']);
    }

    public function test_moved_break_is_recognised_after_the_following_job_started(): void
    {
        $this->job($this->shift(), '11:00', '12:00');
        $this->replay('driver.break.start', '11:55');
        $this->replay('driver.job.start', '12:40', ['customer_object_id' => $this->object->id, 'type' => 'raumen']);
        $this->assertBreaks(['12:00:00-12:40:00']);

        $this->replay('driver.break.start', '11:55')->assertSessionHas('success');

        $this->assertBreaks(['12:00:00-12:40:00']);
    }

    // --- JSON ---

    public function test_active_reports_break_state(): void
    {
        $shift = $this->shift();
        $this->actingAs($this->driver)->getJson(route('driver.job.active'))->assertOk()
            ->assertJsonPath('break', null)
            ->assertJsonPath('shift.last_break_ended_at', null)
            ->assertJsonPath('break_reminder_minutes', 0);

        Setting::set('break_reminder_minutes', 345, 'int');
        $this->pause($shift, '10:00', '10:15');
        $open = $this->pause($shift, '12:00');
        $this->actingAs($this->driver)->getJson(route('driver.job.active'))->assertOk()
            ->assertJsonPath('break', ['id' => $open->id, 'started_at' => $this->at('12:00')->toIso8601String()])
            ->assertJsonPath('shift.last_break_ended_at', $this->at('10:15')->toIso8601String())
            ->assertJsonPath('break_reminder_minutes', 345);
    }
}
