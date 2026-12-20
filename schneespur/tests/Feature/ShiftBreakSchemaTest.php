<?php

namespace Tests\Feature;

use App\Events\Shift\WorkShiftEnded;
use App\Events\Shift\WorkShiftStarted;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\JobLifecycleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ShiftBreakSchemaTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_21_100200_mark_manual_shifts.php');
    }

    private function driver(): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Fahrer', 'email' => uniqid().'@test.local', 'password' => bcrypt('x'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param list<array{0:string,1:string,2:bool}> $jobs Einsätze der Schicht (Beginn, Ende, manuell) */
    private function seedShift(string $shiftStart, string $shiftEnd, array $jobs): int
    {
        $userId = $this->driver();
        $customerId = DB::table('customers')->insertGetId([
            'name' => 'Kunde', 'email' => uniqid().'@test.local', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $objectId = DB::table('customer_objects')->insertGetId([
            'customer_id' => $customerId, 'name' => 'Objekt', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shiftId = DB::table('work_shifts')->insertGetId([
            'user_id' => $userId, 'started_at' => $shiftStart, 'ended_at' => $shiftEnd,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($jobs as [$start, $end, $manual]) {
            DB::table('service_jobs')->insert([
                'work_shift_id' => $shiftId, 'user_id' => $userId, 'customer_id' => $customerId,
                'customer_object_id' => $objectId, 'type' => 'raumen', 'is_manual' => $manual,
                'started_at' => $start, 'ended_at' => $end, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $shiftId;
    }

    private function shift(int $id): object
    {
        return DB::table('work_shifts')->find($id);
    }

    public function test_deleting_a_shift_removes_breaks_and_changes(): void
    {
        $user = User::create(['name' => 'F', 'email' => 'f@test.local', 'password' => 'x']);
        $shift = WorkShift::create(['user_id' => $user->id, 'started_at' => now()->subHours(2)]);
        ShiftBreak::create(['work_shift_id' => $shift->id, 'started_at' => now()->subHour()]);
        ShiftBreakChange::create(['work_shift_id' => $shift->id, 'user_id' => $user->id, 'action' => 'created']);

        $this->assertCount(1, $shift->breaks);
        $this->assertCount(1, $shift->breakChanges);
        $this->assertSame($user->id, $shift->breakChanges->first()->user->id);

        $shift->delete();

        $this->assertSame(0, ShiftBreak::count());
        $this->assertSame(0, ShiftBreakChange::count());
    }

    public function test_changes_are_insert_only(): void
    {
        $user = User::create(['name' => 'F', 'email' => 'f@test.local', 'password' => 'x']);
        $shift = WorkShift::create(['user_id' => $user->id, 'started_at' => now()]);
        $change = ShiftBreakChange::create(['work_shift_id' => $shift->id, 'user_id' => $user->id, 'action' => 'created']);

        $this->expectException(\LogicException::class);
        $change->update(['action' => 'deleted']);
    }

    public function test_manual_job_marks_its_shift(): void
    {
        $user = User::create(['name' => 'F', 'email' => 'f@test.local', 'password' => 'x']);
        $customerId = DB::table('customers')->insertGetId([
            'name' => 'Kunde', 'email' => 'k@test.local', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $object = CustomerObject::create(['customer_id' => $customerId, 'name' => 'Objekt']);

        $job = app(JobLifecycleService::class)->createManualJob(
            $user, $object, 'raumen', Carbon::parse('2026-01-10 08:00:00'), Carbon::parse('2026-01-10 09:00:00'),
        );

        $this->assertTrue($job->workShift->is_manual);
    }

    public function test_client_ref_index_is_added_after_an_aborted_run_and_rollback_tolerates_its_absence(): void
    {
        $migration = require database_path('migrations/2026_12_21_100100_add_break_columns.php');
        $columns = ['user_id', 'client_ref'];
        $dropIndex = fn () => Schema::table('service_jobs', fn (Blueprint $table) => $table->dropUnique($columns));

        $dropIndex();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('service_jobs', $columns, 'unique'));

        $dropIndex();
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('service_jobs', 'client_ref'));
    }

    /** Pausenprüfung, Schicht und Einsatz gehören in eine Transaktion. */
    public function test_failed_manual_job_leaves_no_shift_behind(): void
    {
        $user = User::create(['name' => 'F', 'email' => 'f@test.local', 'password' => 'x']);
        $customerId = DB::table('customers')->insertGetId([
            'name' => 'Kunde', 'email' => 'k@test.local', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $object = CustomerObject::create(['customer_id' => $customerId, 'name' => 'Objekt']);
        Event::fake([WorkShiftStarted::class, WorkShiftEnded::class]);
        Job::creating(fn () => throw new \RuntimeException('abgebrochen'));

        try {
            app(JobLifecycleService::class)->createManualJob(
                $user, $object, 'raumen', Carbon::parse('2026-01-10 08:00:00'), Carbon::parse('2026-01-10 09:00:00'),
            );
            $this->fail('Der Abbruch fehlt.');
        } catch (\RuntimeException $e) {
            $this->assertSame('abgebrochen', $e->getMessage());
        }

        $this->assertSame(0, WorkShift::count());
        Event::assertNotDispatched(WorkShiftStarted::class);
    }

    public function test_backfill_marks_manual_shift_with_equal_times(): void
    {
        $id = $this->seedShift('2026-01-10 08:00:00', '2026-01-10 09:00:00', [['2026-01-10 08:00:00', '2026-01-10 09:00:00', true]]);

        $this->migration()->up();

        $this->assertSame(1, (int) $this->shift($id)->is_manual);
        $this->assertStringStartsWith('2026-01-10 08:00', (string) $this->shift($id)->started_at);
    }

    public function test_backfill_repairs_shift_displaced_by_timezone(): void
    {
        Setting::set('display_timezone', 'Europe/Berlin');
        $id = $this->seedShift('2026-01-15 10:00:00', '2026-01-15 11:00:00', [['2026-01-15 09:00:00', '2026-01-15 10:00:00', true]]);

        $this->migration()->up();

        $shift = $this->shift($id);
        $this->assertStringStartsWith('2026-01-15 09:00', (string) $shift->started_at);
        $this->assertStringStartsWith('2026-01-15 10:00', (string) $shift->ended_at);
        $this->assertSame(1, (int) $shift->is_manual);
    }

    public function test_backfill_repairs_shift_across_a_dst_change(): void
    {
        Setting::set('display_timezone', 'Europe/Berlin');
        // Nacht der Umstellung 2026-03-29: Beginn +1 h, Ende +2 h.
        $id = $this->seedShift('2026-03-29 01:30:00', '2026-03-29 04:30:00', [['2026-03-29 00:30:00', '2026-03-29 02:30:00', true]]);

        $this->migration()->up();

        $this->assertStringStartsWith('2026-03-29 00:30', (string) $this->shift($id)->started_at);
        $this->assertSame(1, (int) $this->shift($id)->is_manual);
    }

    public function test_backfill_leaves_real_shift_alone(): void
    {
        Setting::set('display_timezone', 'Europe/Berlin');
        $two = $this->seedShift('2026-01-15 09:00:00', '2026-01-15 10:00:00', [
            ['2026-01-15 09:00:00', '2026-01-15 10:00:00', true],
            ['2026-01-15 09:00:00', '2026-01-15 10:00:00', true],
        ]);
        $otherDuration = $this->seedShift('2026-01-15 08:00:00', '2026-01-15 12:00:00', [['2026-01-15 09:00:00', '2026-01-15 10:00:00', true]]);
        $wrongOffset = $this->seedShift('2026-01-15 11:00:00', '2026-01-15 12:00:00', [['2026-01-15 09:00:00', '2026-01-15 10:00:00', true]]);
        $automatic = $this->seedShift('2026-01-15 09:00:00', '2026-01-15 10:00:00', [['2026-01-15 09:00:00', '2026-01-15 10:00:00', false]]);

        $this->migration()->up();

        foreach ([$two, $otherDuration, $wrongOffset, $automatic] as $id) {
            $this->assertSame(0, (int) $this->shift($id)->is_manual);
        }
        $this->assertStringStartsWith('2026-01-15 11:00', (string) $this->shift($wrongOffset)->started_at);
        $this->assertStringStartsWith('2026-01-15 08:00', (string) $this->shift($otherDuration)->started_at);
    }

    public function test_backfill_runs_twice_without_change(): void
    {
        Setting::set('display_timezone', 'Europe/Berlin');
        $id = $this->seedShift('2026-01-15 10:00:00', '2026-01-15 11:00:00', [['2026-01-15 09:00:00', '2026-01-15 10:00:00', true]]);

        $this->migration()->up();
        $after = (array) $this->shift($id);
        $this->migration()->up();

        $this->assertEquals($after, (array) $this->shift($id));
    }
}
