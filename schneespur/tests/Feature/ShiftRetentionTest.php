<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\RetentionService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ShiftRetentionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $user;

    private CustomerObject $object;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['name' => 'D', 'email' => 'sr@test.local', 'password' => Hash::make('x')]);
        $customer = Customer::create(['name' => 'C']);
        $this->object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'O']);
    }

    private function shift(string $start, ?string $end, bool $manual = false): WorkShift
    {
        return WorkShift::create([
            'user_id' => $this->user->id,
            'started_at' => Carbon::parse($start),
            'ended_at' => $end ? Carbon::parse($end) : null,
            'is_manual' => $manual,
        ]);
    }

    private function job(WorkShift $shift, string $start, string $end): Job
    {
        return Job::create([
            'work_shift_id' => $shift->id,
            'customer_id' => $this->object->customer_id,
            'customer_object_id' => $this->object->id,
            'user_id' => $this->user->id,
            'type' => 'raumen',
            'started_at' => Carbon::parse($start),
            'ended_at' => Carbon::parse($end),
            'is_manual' => false,
        ]);
    }

    public function test_deleting_last_job_keeps_real_shift_but_removes_manual_shift(): void
    {
        $real = $this->shift('2026-12-01 08:00', '2026-12-01 16:00');
        $manual = $this->shift('2026-12-02 08:00', '2026-12-02 16:00', true);
        $realJob = $this->job($real, '2026-12-01 09:00', '2026-12-01 10:00');
        $manualJob = $this->job($manual, '2026-12-02 09:00', '2026-12-02 10:00');

        $service = app(RetentionService::class);
        $service->deleteJob($realJob);
        $service->deleteJob($manualJob);

        $this->assertNotNull(WorkShift::find($real->id));
        $this->assertNull(WorkShift::find($manual->id));
    }

    public function test_purge_deletes_old_finished_shifts_without_jobs_with_breaks_and_log(): void
    {
        $old = $this->shift('2020-01-10 08:00', '2020-01-10 16:00');
        $b = ShiftBreak::create(['work_shift_id' => $old->id, 'started_at' => Carbon::parse('2020-01-10 12:00'), 'ended_at' => Carbon::parse('2020-01-10 12:30')]);
        ShiftBreakChange::create(['work_shift_id' => $old->id, 'user_id' => $this->user->id, 'action' => 'created', 'new_started_at' => $b->started_at, 'new_ended_at' => $b->ended_at]);

        $young = $this->shift(now()->subYear()->toDateTimeString(), now()->subYear()->addHours(8)->toDateTimeString());
        $running = $this->shift('2019-01-10 08:00', null);

        app(RetentionService::class)->purge();

        $this->assertNull(WorkShift::find($old->id));
        $this->assertSame(0, ShiftBreak::where('work_shift_id', $old->id)->count());
        $this->assertSame(0, ShiftBreakChange::where('work_shift_id', $old->id)->count());
        $this->assertNotNull(WorkShift::find($young->id));
        $this->assertNotNull(WorkShift::find($running->id));
    }

    public function test_shift_with_unexpired_job_stays_and_shift_emptied_by_same_run_goes(): void
    {
        $kept = $this->shift('2020-03-01 08:00', '2020-03-01 16:00');
        $this->job($kept, now()->subDay()->toDateTimeString(), now()->subDay()->addHour()->toDateTimeString());

        $emptied = $this->shift('2020-03-02 08:00', '2020-03-02 16:00');
        $this->job($emptied, '2020-03-02 09:00', '2020-03-02 10:00');

        app(RetentionService::class)->purge();

        $this->assertNotNull(WorkShift::find($kept->id));
        $this->assertSame(1, Job::where('work_shift_id', $kept->id)->count());
        $this->assertNull(WorkShift::find($emptied->id));
    }

    public function test_purge_works_in_blocks_of_the_limit(): void
    {
        foreach (range(1, 5) as $i) {
            $this->shift("2020-02-0{$i} 08:00", "2020-02-0{$i} 16:00");
        }

        $service = app(RetentionService::class);
        $service->purge(2);
        $this->assertSame(3, WorkShift::count());
        $service->purge(2);
        $service->purge(2);
        $this->assertSame(0, WorkShift::count());
    }

    public function test_command_deletes_shifts_only_when_auto_delete_is_on(): void
    {
        $old = $this->shift('2020-01-10 08:00', '2020-01-10 16:00');

        Setting::set('retention_auto_delete', false);
        $this->artisan('jobs:retention-delete')->assertExitCode(0);
        $this->assertNotNull(WorkShift::find($old->id));

        $this->artisan('jobs:retention-delete', ['--dry-run' => true])->assertExitCode(0);
        $this->assertNotNull(WorkShift::find($old->id));

        Setting::set('retention_auto_delete', true);
        $this->artisan('jobs:retention-delete')->assertExitCode(0);
        $this->assertNull(WorkShift::find($old->id));
    }

    public function test_anonymising_a_driver_keeps_shifts_and_breaks(): void
    {
        $s = $this->shift('2026-12-01 08:00', '2026-12-01 16:00');
        ShiftBreak::create(['work_shift_id' => $s->id, 'started_at' => Carbon::parse('2026-12-01 12:00'), 'ended_at' => Carbon::parse('2026-12-01 12:30')]);

        app(\App\Services\DriverAnonymizationService::class)->anonymize($this->user, 'test');

        $this->assertNotNull(WorkShift::find($s->id));
        $this->assertSame(1, ShiftBreak::where('work_shift_id', $s->id)->count());
    }

    public function test_job_attached_after_selection_is_not_deleted_with_the_shift(): void
    {
        $shift = $this->shift('2020-01-10 08:00', '2020-01-10 16:00');
        $job = null;

        // Wie ein Einsatz, der zwischen Auswahl und Loeschen an die Schicht gehaengt wird.
        WorkShift::retrieved(function (WorkShift $s) use (&$job) {
            $job ??= $this->job($s, now()->toDateTimeString(), now()->addHour()->toDateTimeString());
        });

        $this->assertSame(0, app(RetentionService::class)->purgeShifts());
        $this->assertNotNull(WorkShift::find($shift->id));
        $this->assertNotNull(Job::find($job->id));
    }

    public function test_failing_shift_deletion_does_not_stop_the_others(): void
    {
        $bad = $this->shift('2020-01-01 08:00', '2020-01-01 16:00');
        $good = $this->shift('2020-01-02 08:00', '2020-01-02 16:00');
        WorkShift::deleting(fn (WorkShift $s) => $s->id === $bad->id ? throw new \RuntimeException('boom') : null);

        $this->assertSame(1, app(RetentionService::class)->purgeShifts());
        $this->assertNotNull(WorkShift::find($bad->id));
        $this->assertNull(WorkShift::find($good->id));
    }

    public function test_dashboard_stats_count_expired_shifts_and_command_reports_them(): void
    {
        $this->assertNull(app(RetentionService::class)->getRetentionStats());
        $this->shift('2020-01-10 08:00', '2020-01-10 16:00');

        $stats = app(RetentionService::class)->getRetentionStats();
        $this->assertSame(0, $stats->count);
        $this->assertSame(1, $stats->shiftCount);

        Setting::set('retention_auto_delete', true);
        $this->artisan('jobs:retention-delete')->expectsOutputToContain('1 Schichten ohne Einsatz gelöscht')->assertExitCode(0);
    }
}
