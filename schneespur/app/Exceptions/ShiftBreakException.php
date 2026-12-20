<?php

namespace App\Exceptions;

use Carbon\CarbonInterface;
use RuntimeException;

/** Seit 1.4.0: eine nachträgliche Pausenänderung ist nicht erlaubt; die Meldung ist übersetzt und für den Fahrer gedacht. */
class ShiftBreakException extends RuntimeException
{
    public static function shiftRunning(): self
    {
        return new self(__('workshift.break_edit_shift_running'));
    }

    public static function endNotAfterStart(): self
    {
        return new self(__('workshift.break_edit_end_not_after_start'));
    }

    public static function outsideShift(): self
    {
        return new self(__('workshift.break_edit_outside_shift'));
    }

    public static function overlapsJob(CarbonInterface $from, ?CarbonInterface $to): self
    {
        return new self(__('workshift.break_edit_overlaps_job', self::period($from, $to)));
    }

    public static function overlapsBreak(CarbonInterface $from, ?CarbonInterface $to): self
    {
        return new self(__('workshift.break_edit_overlaps_break', self::period($from, $to)));
    }

    public static function breakOpen(): self
    {
        return new self(__('workshift.break_edit_open'));
    }

    public static function notExtending(): self
    {
        return new self(__('workshift.break_edit_not_extending'));
    }

    public static function notShortening(): self
    {
        return new self(__('workshift.break_edit_not_shortening'));
    }

    private static function period(CarbonInterface $from, ?CarbonInterface $to): array
    {
        return [
            'from' => format_datetime($from),
            'to' => $to ? format_datetime($to) : __('workshift.break_still_running'),
        ];
    }
}
