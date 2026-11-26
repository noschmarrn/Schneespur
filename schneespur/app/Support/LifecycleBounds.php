<?php

namespace App\Support;

use App\Models\User;
use App\Models\WorkShift;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Untergrenzen für offline erfaßte Zeitpunkte (siehe ClientMoment): Eine
 * Aktion liegt nie vor dem, was ihr in der Kette Schicht → Einsatz → Ende
 * vorausgeht. Sonst überlappten bei nachgehender Geräteuhr Einsätze oder
 * Schichten — und Stundenabrechnung und Fahrerbericht stimmten nicht mehr.
 */
final class LifecycleBounds
{
    /** Einsatzbeginn: Schichtbeginn, aber nicht vor dem Ende des vorigen Einsatzes. */
    public static function jobStart(?WorkShift $shift): ?CarbonInterface
    {
        return $shift === null ? null : self::laterOf($shift->started_at, $shift->jobs()->max('ended_at'));
    }

    /** Schichtende: Schichtbeginn, aber nicht vor dem letzten Einsatzende. */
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
