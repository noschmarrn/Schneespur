<?php

namespace App\Support;

use App\Models\Job;
use App\Models\ShiftBreak;
use App\Models\User;
use App\Models\WorkShift;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Untergrenzen für offline erfaßte Zeitpunkte (siehe ClientMoment): Eine
 * Aktion liegt nie vor dem, was ihr in der Kette Schicht → Einsatz → Ende
 * vorausgeht. Sonst überlappten bei nachgehender Geräteuhr Einsätze oder
 * Schichten — und Stundenabrechnung und Fahrerbericht stimmten nicht mehr.
 */
final class LifecycleBounds
{
    /**
     * Einsatzbeginn: Schichtbeginn, aber nicht vor dem Ende des vorigen
     * Einsatzes oder der letzten Pause. Eine offene Pause zählt mit ihrem
     * Beginn: sie endet mit dieser Aktion und darf nicht vor sich selbst enden.
     */
    public static function jobStart(?WorkShift $shift): ?CarbonInterface
    {
        if ($shift === null) {
            return null;
        }

        return self::laterOf(
            self::laterOf($shift->started_at, $shift->jobs()->max('ended_at')),
            $shift->breaks()->reorder()->max(DB::raw('coalesce(ended_at, started_at)')),
        );
    }

    /**
     * Pausenbeginn: Schichtbeginn; liegt der Zeitpunkt in einem beendeten
     * Einsatz des Fahrers, dessen Ende. Frühere Einsatz- und Pausenenden
     * begrenzen von selbst nicht, spätere dürfen es nicht: sonst rutschte eine
     * nachgesendete Pause hinter Einsätze, die erst nach ihr kamen.
     */
    public static function breakStart(WorkShift $shift, CarbonInterface $moment): CarbonInterface
    {
        $start = self::laterOf($shift->started_at, $moment);

        // Alle Einsätze des Fahrers: Nachträge hängen an einer eigenen Schicht.
        while ($end = Job::where('user_id', $shift->user_id)
            ->where('started_at', '<', $start)
            ->where('ended_at', '>', $start)
            ->max('ended_at')) {
            $start = Carbon::parse($end);
        }

        return $shift->ended_at !== null && $start->greaterThan($shift->ended_at) ? $shift->ended_at : $start;
    }

    /**
     * Pausenende: grobe Grenze für ClientMoment, damit auch ein altes Ende
     * seinen Zeitpunkt behält. Welche Pause gemeint ist, klärt der Dienst.
     */
    public static function breakEnd(User $driver): ?CarbonInterface
    {
        $first = ShiftBreak::whereRelation('workShift', 'user_id', $driver->id)->min('started_at');

        return $first === null ? null : Carbon::parse($first);
    }

    /** Schichtende: wie der Einsatzbeginn. */
    public static function shiftEnd(?WorkShift $shift): ?CarbonInterface
    {
        return self::jobStart($shift);
    }

    /** Schichtbeginn: nicht vor dem Ende der vorigen Schicht des Fahrers. */
    public static function shiftStart(User $driver): ?CarbonInterface
    {
        $lastEnd = WorkShift::where('user_id', $driver->id)->max('ended_at');

        return $lastEnd === null ? null : Carbon::parse($lastEnd);
    }

    private static function laterOf(CarbonInterface $base, mixed $other): CarbonInterface
    {
        if ($other === null) {
            return $base;
        }

        $other = Carbon::parse($other);

        return $other->greaterThan($base) ? $other : $base;
    }
}
