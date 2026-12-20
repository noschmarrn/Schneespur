<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exceptions\ShiftBreakException;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\ShiftBreakEditor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class ShiftBreakEditorTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    private User $admin;

    private WorkShift $shift;

    private CustomerObject $object;

    private ShiftBreakEditor $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Carbon::setTestNow('2026-12-22 12:00:00');
        $this->driver = User::create(['name' => 'Fahrer', 'email' => 'ed-driver@test.local', 'password' => Hash::make('x')]);
        $this->admin = User::create(['name' => 'Chef', 'email' => 'ed-admin@test.local', 'password' => Hash::make('x')]);
        $this->shift = $this->makeShift('2026-12-21 06:00:00', '2026-12-21 16:00:00');
        $this->object = CustomerObject::create(['customer_id' => Customer::create(['name' => 'K'])->id, 'name' => 'Aldi']);
        $this->editor = app(ShiftBreakEditor::class);
    }

    private function makeShift(string $from, ?string $to): WorkShift
    {
        return WorkShift::create(['user_id' => $this->driver->id, 'started_at' => $from, 'ended_at' => $to]);
    }

    private function makeBreak(string $from, ?string $to, ?WorkShift $shift = null): ShiftBreak
    {
        return ShiftBreak::create(['work_shift_id' => ($shift ?? $this->shift)->id, 'started_at' => $from, 'ended_at' => $to]);
    }

    private function t(string $s): Carbon
    {
        return Carbon::parse($s, 'UTC');
    }

    private function makeJob(string $from, ?string $to, ?WorkShift $shift = null): Job
    {
        return Job::create([
            'work_shift_id' => ($shift ?? $this->shift)->id, 'customer_id' => $this->object->customer_id,
            'customer_object_id' => $this->object->id, 'user_id' => $this->driver->id, 'type' => 'snow',
            'started_at' => $from, 'ended_at' => $to,
        ]);
    }

    public function test_add_creates_break_and_log(): void
    {
        $b = $this->editor->add($this->shift, $this->driver, $this->t('2026-12-21 12:00:00.7'), $this->t('2026-12-21 12:30:00'));

        $this->assertSame('2026-12-21 12:00:00', $b->fresh()->started_at->format('Y-m-d H:i:s'));
        $log = ShiftBreakChange::sole();
        $this->assertSame(['add', $this->driver->id, $this->shift->id], [$log->action, $log->user_id, $log->work_shift_id]);
        $this->assertNull($log->old_started_at);
        $this->assertSame('2026-12-21 12:30:00', $log->new_ended_at->format('Y-m-d H:i:s'));
    }

    public function test_add_across_midnight_and_touching_allowed(): void
    {
        $shift = $this->makeShift('2026-12-22 20:00:00', '2026-12-23 04:00:00');
        $this->makeJob('2026-12-22 20:00:00', '2026-12-22 23:00:00', $shift);
        $this->editor->add($shift, $this->driver, $this->t('2026-12-22 23:00:00'), $this->t('2026-12-23 00:30:00'));
        $this->assertSame(1, ShiftBreakChange::count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badAdds')]
    public function test_add_rejects(string $from, string $to): void
    {
        $this->makeBreak('2026-12-21 10:00:00', '2026-12-21 10:30:00');
        $this->makeJob('2026-12-21 13:00:00', '2026-12-21 14:00:00');
        $other = $this->makeShift('2026-12-21 17:00:00', '2026-12-21 19:00:00');
        $this->makeJob('2026-12-21 17:30:00', null, $other);

        $this->expectException(ShiftBreakException::class);
        $this->editor->add($this->shift, $this->driver, $this->t($from), $this->t($to));
    }

    public static function badAdds(): array
    {
        return [
            'end before start' => ['2026-12-21 12:30:00', '2026-12-21 12:00:00'],
            'empty' => ['2026-12-21 12:00:00', '2026-12-21 12:00:00'],
            'before shift' => ['2026-12-21 05:00:00', '2026-12-21 06:30:00'],
            'after shift' => ['2026-12-21 15:30:00', '2026-12-21 16:30:00'],
            'in job' => ['2026-12-21 13:30:00', '2026-12-21 14:30:00'],
            'in other break' => ['2026-12-21 10:15:00', '2026-12-21 11:00:00'],
        ];
    }

    public function test_add_rejects_running_shift_and_job_of_other_shift(): void
    {
        $running = $this->makeShift('2026-12-22 08:00:00', null);
        try {
            $this->editor->add($running, $this->driver, $this->t('2026-12-22 09:00:00'), $this->t('2026-12-22 09:30:00'));
            $this->fail('running shift');
        } catch (ShiftBreakException) {
        }

        $manual = $this->makeShift('2026-12-21 11:00:00', '2026-12-21 12:00:00');
        $this->makeJob('2026-12-21 11:00:00', '2026-12-21 12:00:00', $manual);
        $this->expectException(ShiftBreakException::class);
        $this->editor->add($this->shift, $this->driver, $this->t('2026-12-21 11:30:00'), $this->t('2026-12-21 12:30:00'));
    }

    public function test_add_ignores_zero_length_break(): void
    {
        $this->makeBreak('2026-12-21 12:10:00', '2026-12-21 12:10:00');
        $this->editor->add($this->shift, $this->driver, $this->t('2026-12-21 12:00:00'), $this->t('2026-12-21 12:30:00'));
        $this->assertSame(1, ShiftBreakChange::count());
    }

    public function test_extend_logs_and_rejects_wrong_direction(): void
    {
        $b = $this->makeBreak('2026-12-21 12:00:00', '2026-12-21 12:30:00');
        $this->editor->extend($b, $this->driver, $this->t('2026-12-21 11:50:00'), $this->t('2026-12-21 12:40:00'));
        $this->assertSame('11:50:00', $b->fresh()->started_at->format('H:i:s'));
        $log = ShiftBreakChange::sole();
        $this->assertSame('extend', $log->action);
        $this->assertSame('12:00:00', $log->old_started_at->format('H:i:s'));
        $this->assertSame('12:40:00', $log->new_ended_at->format('H:i:s'));

        foreach ([['11:55', '12:40'], ['11:50', '12:35'], ['11:50', '12:40']] as [$f, $e]) {
            try {
                $this->editor->extend($b, $this->driver, $this->t("2026-12-21 $f:00"), $this->t("2026-12-21 $e:00"));
                $this->fail("$f-$e");
            } catch (ShiftBreakException) {
            }
        }
        $this->assertSame(1, ShiftBreakChange::count());
    }

    public function test_extend_rejects_overlap_with_other_break_and_shift_bounds(): void
    {
        $b = $this->makeBreak('2026-12-21 12:00:00', '2026-12-21 12:30:00');
        $this->makeBreak('2026-12-21 12:45:00', '2026-12-21 13:00:00');
        foreach ([['12:00', '12:50'], ['05:00', '12:30']] as [$f, $e]) {
            try {
                $this->editor->extend($b, $this->driver, $this->t("2026-12-21 $f:00"), $this->t("2026-12-21 $e:00"));
                $this->fail("$f-$e");
            } catch (ShiftBreakException) {
            }
        }
        $this->editor->extend($b, $this->driver, $this->t('2026-12-21 12:00:00'), $this->t('2026-12-21 12:45:00'));
        $this->assertSame(1, ShiftBreakChange::count());
    }

    public function test_shorten_and_delete_log_and_keep_log_after_delete(): void
    {
        $b = $this->makeBreak('2026-12-21 12:00:00', '2026-12-21 13:00:00');
        $this->editor->shorten($b, $this->admin, $this->t('2026-12-21 12:10:00'), $this->t('2026-12-21 12:50:00'));
        $this->assertSame('12:50:00', $b->fresh()->ended_at->format('H:i:s'));
        $this->assertSame('shorten', ShiftBreakChange::first()->action);

        foreach ([['12:00', '12:50'], ['12:10', '12:50'], ['12:30', '12:30'], ['12:20', '12:20']] as [$f, $e]) {
            try {
                $this->editor->shorten($b, $this->admin, $this->t("2026-12-21 $f:00"), $this->t("2026-12-21 $e:00"));
                $this->fail("$f-$e");
            } catch (ShiftBreakException) {
            }
        }

        $this->editor->delete($b, $this->admin);
        $this->assertNull(ShiftBreak::find($b->id));
        $this->assertSame(['shorten', 'delete'], ShiftBreakChange::orderBy('id')->pluck('action')->all());
        $del = ShiftBreakChange::orderByDesc('id')->first();
        $this->assertSame($this->admin->id, $del->user_id);
        $this->assertSame('12:10:00', $del->old_started_at->format('H:i:s'));
        $this->assertNull($del->new_started_at);
    }

    public function test_stale_model_is_reread(): void
    {
        $b = $this->makeBreak('2026-12-21 12:00:00', '2026-12-21 13:00:00');
        $stale = ShiftBreak::find($b->id);
        $b->update(['ended_at' => '2026-12-21 12:30:00']);
        $this->expectException(ShiftBreakException::class);
        $this->editor->shorten($stale, $this->admin, $this->t('2026-12-21 12:00:00'), $this->t('2026-12-21 12:45:00'));
    }

    public function test_running_shift_blocks_extend_shorten_delete(): void
    {
        $running = $this->makeShift('2026-12-22 08:00:00', null);
        $b = $this->makeBreak('2026-12-22 09:00:00', '2026-12-22 09:30:00', $running);
        foreach ([
            fn () => $this->editor->extend($b, $this->driver, $this->t('2026-12-22 08:50:00'), $this->t('2026-12-22 09:30:00')),
            fn () => $this->editor->shorten($b, $this->admin, $this->t('2026-12-22 09:10:00'), $this->t('2026-12-22 09:30:00')),
            fn () => $this->editor->delete($b, $this->admin),
        ] as $call) {
            try {
                $call();
                $this->fail('running');
            } catch (ShiftBreakException) {
            }
        }
        $this->assertSame(0, ShiftBreakChange::count());
    }

    public function test_non_utc_input_is_stored_and_checked_as_utc(): void
    {
        $this->makeJob('2026-12-21 13:00:00', '2026-12-21 14:00:00');
        $local = fn (string $s) => Carbon::parse($s, 'UTC')->setTimezone('Europe/Berlin');

        // 13:30-14:30 Berlin = 12:30-13:30 UTC: frei, und so gespeichert.
        $b = $this->editor->add($this->shift, $this->driver, $local('2026-12-21 12:30:00'), $local('2026-12-21 12:45:00'));
        $this->assertSame('2026-12-21 12:30:00', $b->fresh()->started_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-21 12:45:00', ShiftBreakChange::sole()->new_ended_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-21 12:30:00', DB::table('shift_breaks')->value('started_at'));

        // 13:30 UTC in Berlin geschrieben liegt im Einsatz (13:00-14:00 UTC).
        $this->expectException(ShiftBreakException::class);
        $this->editor->add($this->shift, $this->driver, $local('2026-12-21 13:30:00'), $local('2026-12-21 13:45:00'));
    }

    public function test_open_break_on_finished_shift_blocks_extend_and_shorten_but_not_delete(): void
    {
        $b = $this->makeBreak('2026-12-21 12:00:00', null);
        foreach ([
            fn () => $this->editor->extend($b, $this->driver, $this->t('2026-12-21 11:50:00'), $this->t('2026-12-21 12:30:00')),
            fn () => $this->editor->shorten($b, $this->admin, $this->t('2026-12-21 12:10:00'), $this->t('2026-12-21 12:30:00')),
        ] as $call) {
            try {
                $call();
                $this->fail('open break');
            } catch (ShiftBreakException) {
            }
        }
        $this->editor->delete($b, $this->admin);
        $this->assertNull(ShiftBreak::find($b->id));
    }
}
