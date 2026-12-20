<?php

namespace Tests\Feature;

use App\Models\ShiftBreak;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\LocalDay;
use App\Support\ShiftWorkTime;
use App\Support\WorkTime;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WorkTimeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private int $driverId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-02-01 12:00:00');
        $this->driverId = $this->driver();
    }

    private function driver(): int
    {
        return User::create(['name' => 'Fahrer', 'email' => uniqid().'@test.local', 'password' => 'geheim-123'])->id;
    }

    /** @param list<array{0:string,1:?string}> $breaks */
    private function shift(string $start, ?string $end, array $breaks = [], bool $manual = false, int $paidMax = 0): WorkShift
    {
        $shift = WorkShift::create([
            'user_id' => $this->driverId, 'started_at' => $this->at($start), 'ended_at' => $end ? $this->at($end) : null,
            'is_manual' => $manual, 'paid_break_max_minutes' => $paidMax,
        ]);
        foreach ($breaks as [$from, $to]) {
            $this->addBreak($shift, $from, $to);
        }

        return $shift;
    }

    private function addBreak(WorkShift $shift, string $from, ?string $to): ShiftBreak
    {
        return $shift->breaks()->create(['started_at' => $this->at($from), 'ended_at' => $to ? $this->at($to) : null]);
    }

    /** „09:10" meint den 15.01.2026, sonst volles Datum; alles UTC. */
    private function at(string $time): string
    {
        return strlen($time) === 5 ? "2026-01-15 {$time}:00" : $time;
    }

    /** @return list<ShiftWorkTime> */
    private function rows(?string $from = null, ?string $to = null): array
    {
        return WorkTime::forDriver($this->driverId, $from ? Carbon::parse($from) : null, $to ? Carbon::parse($to) : null);
    }

    private function workTotal(): int
    {
        return WorkTime::totals($this->rows())['work_seconds'];
    }

    /** @return list<int|bool> */
    private function values(ShiftWorkTime $row): array
    {
        return [$row->shift->id, $row->shiftSeconds, $row->breakSeconds, $row->deductedSeconds, $row->workSeconds, $row->contained, $row->running];
    }

    public function test_breaks_are_deducted(): void
    {
        $this->shift('06:00', '15:00', [['09:10', '09:25'], ['12:00', '12:30']]);

        $this->assertSame(
            ['shifts' => 1, 'shift_seconds' => 32400, 'break_seconds' => 2700, 'deducted_seconds' => 2700, 'work_seconds' => 29700],
            WorkTime::totals($this->rows()),
        );
    }

    public function test_manual_shift_inside_a_real_one_counts_nothing(): void
    {
        $manual = $this->shift('10:00', '11:00', manual: true);
        $this->shift('06:00', '15:00');

        $rows = $this->rows();
        $this->assertSame([32400, 0], array_column($rows, 'workSeconds'));
        $this->assertSame([false, true], array_column($rows, 'contained'));
        $this->assertSame($manual->id, $rows[1]->shift->id);
        $this->assertSame(32400, WorkTime::totals($rows)['work_seconds']);
        $this->assertSame(1, WorkTime::totals($rows)['shifts']);
    }

    public function test_overlapping_manual_shift_counts_only_its_own_share(): void
    {
        $this->shift('06:00', '15:00');
        $this->shift('14:00', '16:00', manual: true);

        $rows = $this->rows();
        $this->assertSame([32400, 3600], array_column($rows, 'workSeconds'));
        $this->assertFalse($rows[1]->contained);
        $this->assertSame(36000, WorkTime::totals($rows)['work_seconds']);
        $this->assertSame(2, WorkTime::totals($rows)['shifts']);
    }

    public function test_real_shift_goes_first_even_when_the_manual_one_starts_earlier(): void
    {
        $this->shift('05:00', '16:00', manual: true);
        $this->shift('06:00', '15:00');

        $this->assertSame([7200, 32400], array_column($this->rows(), 'shiftSeconds'));
    }

    public function test_shift_reaching_into_the_period_is_considered_but_not_returned(): void
    {
        $this->shift('2026-01-14 22:00:00', '04:00');
        $manual = $this->shift('01:00', '02:00', manual: true);

        $rows = $this->rows('2026-01-15 00:00:00', '2026-01-16 00:00:00');
        $this->assertCount(1, $rows);
        $this->assertSame([$manual->id, 0, 0, 0, 0, true, false], $this->values($rows[0]));
    }

    public function test_period_is_half_open(): void
    {
        $this->shift('2026-01-15 00:00:00', '01:00');
        $this->shift('2026-01-16 00:00:00', '2026-01-16 01:00:00');

        $this->assertCount(1, $this->rows('2026-01-15 00:00:00', '2026-01-16 00:00:00'));
    }

    public function test_paid_break_limit(): void
    {
        $short = $this->shift('06:00', '07:00', [['06:10', '06:30']], paidMax: 20);
        $long = $this->shift('08:00', '09:00', [['08:10', '08:31']], paidMax: 20);
        $adjacent = $this->shift('10:00', '11:00', [['10:10', '10:25'], ['10:25', '10:40']], paidMax: 20);
        $none = $this->shift('12:00', '13:00', [['12:10', '12:11']]);

        $rows = $this->rows();
        $this->assertSame([0, 1260, 1800, 60], array_column($rows, 'deductedSeconds'));
        $this->assertSame([1200, 1260, 1800, 60], array_column($rows, 'breakSeconds'));
        $this->assertTrue($rows[0]->isPaidBreak($short->breaks->first()));
        $this->assertFalse($rows[1]->isPaidBreak($long->breaks->first()));
        $this->assertFalse($rows[2]->isPaidBreak($adjacent->breaks->first()));
        $this->assertFalse($rows[3]->isPaidBreak($none->breaks->first()));
    }

    public function test_breaks_at_the_seam_of_two_shifts_count_as_one(): void
    {
        $this->shift('06:00', '10:00', [['09:45', '10:00']], paidMax: 20);
        $this->shift('10:00', '14:00', [['10:00', '10:15']], paidMax: 20);

        $this->assertSame([900, 900], array_column($this->rows(), 'deductedSeconds'));
        // Auch wenn nur die zweite Schicht im Zeitraum liegt.
        $this->assertSame([900], array_column($this->rows('2026-01-15 10:00:00'), 'deductedSeconds'));
    }

    public function test_break_of_another_shift_reduces_the_share_once(): void
    {
        $this->shift('06:00', '15:00', [['12:00', '12:30']]);
        $this->shift('12:00', '16:00', [['12:15', '12:45'], ['14:45', '15:15']], manual: true);

        $rows = $this->rows();
        $this->assertSame([2700 + 900, 900], array_column($rows, 'deductedSeconds'));
        $this->assertSame([28800, 2700], array_column($rows, 'workSeconds'));
    }

    public function test_night_of_the_clock_change_has_nine_hours(): void
    {
        config(['app.display_timezone' => 'Europe/Berlin']);
        $utc = fn (string $local) => Carbon::parse($local, 'Europe/Berlin')->utc()->format('Y-m-d H:i:s');
        $this->shift($utc('2026-10-24 22:00'), $utc('2026-10-25 06:00'));

        $rows = WorkTime::forDriver($this->driverId, ...LocalDay::range('2026-10-24', '2026-10-24'));
        $this->assertSame([32400], array_column($rows, 'workSeconds'));
    }

    public function test_running_shift_counts_nothing(): void
    {
        $shift = $this->shift('2026-02-01 06:00:00', null, [['2026-02-01 09:00:00', '2026-02-01 09:15:00'], ['2026-02-01 11:50:00', null]], paidMax: 20);

        $rows = $this->rows();
        $this->assertSame([$shift->id, 0, 0, 0, 0, false, true], $this->values($rows[0]));
        $this->assertTrue($rows[0]->isPaidBreak($shift->breaks[0]));
        $this->assertFalse($rows[0]->isPaidBreak($shift->breaks[1]));
        $this->assertSame(
            ['shifts' => 0, 'shift_seconds' => 0, 'break_seconds' => 0, 'deducted_seconds' => 0, 'work_seconds' => 0],
            WorkTime::totals($rows),
        );
    }

    public function test_running_shift_loads_in_few_queries_while_the_clock_ticks(): void
    {
        Carbon::setTestNow();
        $shift = $this->shift(now()->subHours(3)->format('Y-m-d H:i:s'), null);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            // Abbruch statt Endlosschleife, falls das Ende mit der Uhr mitwandert.
            throw_if(++$queries > 10, new \RuntimeException('Zu viele Abfragen'));
        });

        $this->assertTrue(WorkTime::forShift($shift)->running);
    }

    public function test_breaks_of_a_running_shift_reduce_a_manual_shift_beside_it(): void
    {
        $this->shift('2026-02-01 06:00:00', null, [['2026-02-01 09:00:00', '2026-02-01 09:15:00'], ['2026-02-01 11:50:00', null]]);
        $this->shift('2026-02-01 08:00:00', '2026-02-01 12:00:00', manual: true);

        $this->assertSame([0, 14400 - 900 - 600], array_column($this->rows(), 'workSeconds'));
    }

    public function test_end_before_start_never_goes_negative(): void
    {
        // Fehlerhafte Altdaten: Ende eine Stunde vor Beginn.
        $shift = $this->shift('10:00', '09:00', [['09:15', '09:30']]);

        $this->assertSame([$shift->id, 0, 0, 0, 0, false, false], $this->values($this->rows('2026-01-15 09:30:00')[0]));
        $this->assertSame(0, WorkTime::forShift($shift)->workSeconds);

        // Und sie verfälscht keine andere Schicht.
        $this->shift('06:00', '15:00', manual: true);
        $this->assertSame(32400, $this->workTotal());
    }

    public function test_open_or_overlong_break_ends_with_its_finished_shift(): void
    {
        $this->shift('06:00', '10:00', [['09:00', null]]);
        $this->shift('12:00', '14:00', [['13:30', '15:00']]);
        $this->shift('14:00', '15:00');

        $this->assertSame([3600, 1800, 0], array_column($this->rows(), 'deductedSeconds'));
    }

    public function test_chain_of_overlaps_gives_the_same_row_for_every_period(): void
    {
        $this->shift('2026-01-14 20:00:00', '2026-01-14 23:00:00');
        $this->shift('2026-01-14 22:00:00', '02:00');
        $last = $this->shift('01:00', '05:00', [['01:30', '02:30']]);

        $all = $this->rows();
        $this->assertSame([10800, 10800, 10800], array_column($all, 'shiftSeconds'));
        $day = $this->rows('2026-01-15 00:00:00', '2026-01-16 00:00:00');
        $this->assertCount(1, $day);
        $this->assertSame($this->values($all[2]), $this->values($day[0]));
        $this->assertSame($this->values($all[2]), $this->values(WorkTime::forShift($last)));
    }

    public function test_other_drivers_do_not_matter(): void
    {
        $this->shift('06:00', '15:00', [['09:00', '10:00']]);
        $this->driverId = $this->driver();
        $this->shift('06:00', '15:00');

        $this->assertSame([32400], array_column($this->rows(), 'workSeconds'));
    }

    public function test_query_count_does_not_grow_with_the_list(): void
    {
        foreach (range(10, 20) as $day) {
            $this->shift("2026-01-{$day} 06:00:00", "2026-01-{$day} 15:00:00", [["2026-01-{$day} 09:00:00", "2026-01-{$day} 09:30:00"]]);
        }

        DB::enableQueryLog();
        $this->assertCount(11, $this->rows('2026-01-01 00:00:00', '2026-02-01 00:00:00'));
        $this->assertCount(2, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_random_shifts_keep_the_invariants(): void
    {
        mt_srand(140);
        $base = Carbon::parse('2026-01-10 00:00:00');
        $time = fn (int $quarter) => $base->copy()->addMinutes($quarter * 15)->format('Y-m-d H:i:s');

        foreach (range(1, 6) as $round) {
            $this->driverId = $this->driver();
            $shifts = [];
            $covered = [];
            foreach (range(1, 7) as $i) {
                $start = mt_rand(0, 290);
                $end = $start + mt_rand(1, 40);
                $shifts[] = [$this->shift($time($start), $time($end), manual: (bool) mt_rand(0, 1), paidMax: mt_rand(0, 2) * 20), $start, $end];
                $covered += array_fill_keys(range($start, $end - 1), true);
            }

            // Laufende Schicht quer darüber: verbindet alles, zählt selbst nichts, ihre Pausen schon.
            $running = $this->shift($time(mt_rand(0, 100)), null);

            $before = $this->workTotal();
            $this->assertSame(count($covered) * 900, $before);
            foreach (range(1, 8) as $i) {
                [$shift, $start, $end] = $shifts[array_rand($shifts)];
                $from = mt_rand($start, $end - 1);
                $break = $this->addBreak($shift, $time($from), $time(mt_rand($from + 1, $end)));
                $this->assertLessThanOrEqual($before, $added = $this->workTotal());
                $break->update(['ended_at' => $time($end)]);
                $this->assertLessThanOrEqual($added, $before = $this->workTotal());
            }

            $pauseAt = $running->started_at->copy()->addMinutes(mt_rand(0, 180) * 15);
            $this->addBreak($running, $pauseAt->format('Y-m-d H:i:s'), $pauseAt->addHours(2)->format('Y-m-d H:i:s'));
            $this->assertLessThanOrEqual($before, $this->workTotal());

            $all = $this->rows();
            $byDay = [];
            for ($day = $base->copy(); $day->lt('2026-01-15'); $day->addDay()) {
                array_push($byDay, ...WorkTime::forDriver($this->driverId, $day, $day->copy()->addDay()));
            }
            $values = array_map($this->values(...), $all);
            $this->assertSame($values, array_map($this->values(...), $byDay));
            $this->assertSame($values, array_map(fn ($row) => $this->values(WorkTime::forShift($row->shift)), $all));
            foreach ($all as $row) {
                $this->assertGreaterThanOrEqual(0, $row->workSeconds);
                $this->assertSame($row->shiftSeconds - $row->deductedSeconds, $row->workSeconds);
            }
        }
    }
}
