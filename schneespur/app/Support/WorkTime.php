<?php

namespace App\Support;

use App\Models\WorkShift;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Die eine Stelle, die Arbeitszeit rechnet: Vereinigung der Schichtzeiten eines
 * Fahrers minus Vereinigung seiner Pausen, aufgeteilt auf die Schichten. Jede
 * Minute gehört genau einer Schicht, deshalb ergibt die Summe der Zeilen immer
 * die Gesamtzeit. Gerechnet wird mit Unix-Sekunden, Intervalle sind halboffen.
 */
final class WorkTime
{
    /**
     * Schichten mit Beginn in [from, to), nach Beginn.
     *
     * @return list<ShiftWorkTime>
     */
    public static function forDriver(int $userId, ?CarbonInterface $fromUtc, ?CarbonInterface $toUtc): array
    {
        return array_values(array_filter(
            self::rows($userId, $fromUtc, $toUtc),
            fn (ShiftWorkTime $row) => ($fromUtc === null || $row->shift->started_at->gte($fromUtc))
                && ($toUtc === null || $row->shift->started_at->lt($toUtc)),
        ));
    }

    public static function forShift(WorkShift $shift): ShiftWorkTime
    {
        return self::rows($shift->user_id, $shift->started_at, $shift->started_at)[$shift->id];
    }

    /**
     * @param  array<ShiftWorkTime>  $rows
     * @return array{shifts:int, shift_seconds:int, break_seconds:int, deducted_seconds:int, work_seconds:int}
     */
    public static function totals(array $rows): array
    {
        return [
            'shifts' => count(array_filter($rows, fn (ShiftWorkTime $row) => ! $row->running && ! $row->contained)),
            'shift_seconds' => array_sum(array_column($rows, 'shiftSeconds')),
            'break_seconds' => array_sum(array_column($rows, 'breakSeconds')),
            'deducted_seconds' => array_sum(array_column($rows, 'deductedSeconds')),
            'work_seconds' => array_sum(array_column($rows, 'workSeconds')),
        ];
    }

    /** @return array<int, ShiftWorkTime> */
    private static function rows(int $userId, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        // Einmal festhalten: sonst wüchse der Zeitraum bei laufender Schicht endlos mit der Uhr.
        $now = now();

        return self::calculate(self::connectedShifts($userId, $from, $to, $now), $now);
    }

    /**
     * Alle Schichten, die den Zeitraum berühren, samt allen, die wiederum diese
     * berühren: sonst hinge das Ergebnis einer Zeile vom gefragten Zeitraum ab.
     *
     * @return Collection<int, WorkShift>
     */
    private static function connectedShifts(int $userId, ?CarbonInterface $from, ?CarbonInterface $to, CarbonInterface $now): Collection
    {
        do {
            $shifts = WorkShift::where('user_id', $userId)
                ->when($to, fn ($q) => $q->where('started_at', '<=', $to))
                ->when($from, fn ($q) => $q->where(fn ($q) => $q
                    ->whereNull('ended_at')
                    ->orWhere('ended_at', '>=', $from)
                    ->orWhere('started_at', '>=', $from)))
                ->orderBy('started_at')->orderBy('id')
                ->get();

            $grown = false;
            foreach ($shifts as $shift) {
                $end = $shift->ended_at ?? $now;
                if ($from && $shift->started_at->lt($from)) {
                    [$from, $grown] = [$shift->started_at, true];
                }
                if ($to && $end->gt($to)) {
                    [$to, $grown] = [$end, true];
                }
            }
        } while ($grown);

        return $shifts->load('breaks');
    }

    /**
     * @param  Collection<int, WorkShift>  $shifts  nach Beginn
     * @return array<int, ShiftWorkTime> je Schicht-ID, Reihenfolge wie übergeben
     */
    private static function calculate(Collection $shifts, CarbonInterface $now): array
    {
        $blocks = self::breakBlocks($shifts, $now);
        $paidBreakIds = [];
        foreach ($blocks as $block) {
            if (! $block['deducted']) {
                $paidBreakIds += $block['ids'];
            }
        }

        // Echte Schichten zuerst, Nachträge bekommen nur, was übrig bleibt.
        // Innerhalb beider Gruppen steigt der Beginn, darum genügt dort das bisher späteste Ende.
        $rows = [];
        $realShares = [];
        $coveredUntil = [false => PHP_INT_MIN, true => PHP_INT_MIN];
        foreach ($shifts->sortBy('is_manual') as $shift) {
            $share = [];
            if ($shift->ended_at !== null) {
                $end = $shift->ended_at->getTimestamp();
                $start = max($shift->started_at->getTimestamp(), $coveredUntil[$shift->is_manual]);
                $coveredUntil[$shift->is_manual] = max($end, $coveredUntil[$shift->is_manual]);
                $share = self::without($start, $end, $shift->is_manual ? $realShares : []);
                if (! $shift->is_manual) {
                    array_push($realShares, ...$share);
                }
            }

            $shiftSeconds = 0;
            $breakSeconds = 0;
            $deductedSeconds = 0;
            foreach ($share as ['start' => $start, 'end' => $end]) {
                $shiftSeconds += $end - $start;
                foreach (self::overlapping($blocks, $start, $end) as $block) {
                    $overlap = min($end, $block['end']) - max($start, $block['start']);
                    $breakSeconds += $overlap;
                    $deductedSeconds += $block['deducted'] ? $overlap : 0;
                }
            }

            $running = $shift->ended_at === null;
            $rows[$shift->id] = new ShiftWorkTime(
                shift: $shift,
                shiftSeconds: $shiftSeconds,
                breakSeconds: $breakSeconds,
                deductedSeconds: $deductedSeconds,
                workSeconds: $shiftSeconds - $deductedSeconds,
                contained: ! $running && $shift->is_manual && $shiftSeconds === 0,
                running: $running,
                paidBreakIds: $paidBreakIds,
            );
        }

        return array_replace(array_flip($shifts->modelKeys()), $rows);
    }

    /**
     * Pausen aller Schichten, überlappende und direkt anschließende zu einer
     * zusammengefaßt. Es gilt die kleinste Grenze der beteiligten Schichten:
     * so kann eine zusätzliche Pause die Arbeitszeit nie erhöhen.
     *
     * @param  Collection<int, WorkShift>  $shifts
     * @return list<array{start:int, end:int, limit:int, ids:array<int, true>, deducted:bool}>
     */
    private static function breakBlocks(Collection $shifts, CarbonInterface $now): array
    {
        $breaks = [];
        foreach ($shifts as $shift) {
            $shiftStart = $shift->started_at->getTimestamp();
            $shiftEnd = ($shift->ended_at ?? $now)->getTimestamp();
            foreach ($shift->breaks as $break) {
                // Eine offene Pause reicht bis jetzt bzw. Schichtende; außerhalb der eigenen Schicht zählt nichts.
                $start = max($break->started_at->getTimestamp(), $shiftStart);
                $breakEnd = $break->ended_at?->getTimestamp();
                $end = min($breakEnd ?? $shiftEnd, $shiftEnd);
                if ($end > $start) {
                    // Offene Pausen gelten nie als bezahlt, ihre Dauer steht noch nicht fest.
                    $limit = $breakEnd === null ? -1 : $shift->paid_break_max_minutes * 60;
                    $breaks[] = ['start' => $start, 'end' => $end, 'limit' => $limit, 'ids' => [$break->id => true]];
                }
            }
        }
        usort($breaks, fn ($a, $b) => $a['start'] <=> $b['start']);

        $blocks = [];
        foreach ($breaks as $break) {
            $last = array_key_last($blocks);
            if ($last !== null && $break['start'] <= $blocks[$last]['end']) {
                $blocks[$last]['end'] = max($blocks[$last]['end'], $break['end']);
                $blocks[$last]['limit'] = min($blocks[$last]['limit'], $break['limit']);
                $blocks[$last]['ids'] += $break['ids'];
            } else {
                $blocks[] = $break;
            }
        }

        return array_map(fn ($block) => $block + ['deducted' => $block['limit'] < $block['end'] - $block['start']], $blocks);
    }

    /**
     * @param  list<array{start:int, end:int}>  $taken  sortiert, überschneidungsfrei
     * @return list<array{start:int, end:int}> was von [$start, $end) übrig bleibt
     */
    private static function without(int $start, int $end, array $taken): array
    {
        $parts = [];
        foreach (self::overlapping($taken, $start, $end) as $cut) {
            if ($cut['start'] > $start) {
                $parts[] = ['start' => $start, 'end' => $cut['start']];
            }
            $start = $cut['end'];
        }
        if ($end > $start) {
            $parts[] = ['start' => $start, 'end' => $end];
        }

        return $parts;
    }

    /**
     * Binäre Suche statt Durchlauf: bei Jahren an Schichten wüchse die Rechenzeit sonst quadratisch.
     *
     * @template T of array{start:int, end:int}
     *
     * @param  list<T>  $intervals  sortiert, überschneidungsfrei
     * @return list<T> die Intervalle, die [$start, $end) schneiden
     */
    private static function overlapping(array $intervals, int $start, int $end): array
    {
        $low = 0;
        $high = count($intervals);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($intervals[$middle]['end'] <= $start) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        $found = [];
        for ($i = $low; isset($intervals[$i]) && $intervals[$i]['start'] < $end; $i++) {
            $found[] = $intervals[$i];
        }

        return $found;
    }
}
