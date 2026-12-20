<?php

namespace App\Exceptions;

use App\Models\ShiftBreak;
use RuntimeException;

class JobLifecycleException extends RuntimeException
{
    /** Stabiler Code für Module (die Meldung ist übersetzt, nicht vergleichbar). */
    public const OBJECT_NOT_VISIBLE = 4031;

    public static function shiftAlreadyActive(): self
    {
        return new self('Eine Schicht ist bereits aktiv. Beende die aktuelle Schicht, bevor du eine neue startest.');
    }

    public static function noActiveShift(): self
    {
        return new self('Keine aktive Schicht vorhanden. Starte zuerst eine Schicht.');
    }

    public static function jobAlreadyActive(): self
    {
        return new self('Ein Einsatz ist bereits aktiv. Beende den aktuellen Einsatz, bevor du einen neuen startest.');
    }

    public static function noActiveJob(): self
    {
        return new self('Kein aktiver Einsatz vorhanden.');
    }

    public static function activeJobMustEndFirst(): self
    {
        return new self('Ein aktiver Einsatz muss zuerst beendet werden, bevor die Schicht beendet werden kann.');
    }

    /**
     * A lifecycle field handler marked `critical` failed. The original cause
     * is preserved as $previous — it is already logged (Log::warning plus
     * DiagnosticManager) inside LifecycleFieldRegistry::persist(), so this
     * message is deliberately generic: the driver reads it in a flash, and
     * the handler's raw exception message must not leak to the field.
     */
    public static function criticalFieldFailed(\Throwable $previous): self
    {
        return new self(__('driver.error_critical_field_failed'), 0, $previous);
    }

    /** Seit 1.3.0: das Objekt ist dem Fahrer nicht zugewiesen (ObjectVisibility). */
    public static function objectNotVisible(): self
    {
        return new self(__('job.object_not_visible'), self::OBJECT_NOT_VISIBLE);
    }

    /** Seit 1.4.0: ein altes Schichtende aus der Warteschlange beendet nicht die heutige Schicht. */
    public static function shiftEndBeforeStart(): self
    {
        return new self(__('workshift.error_end_before_start'));
    }

    /** Seit 1.4.0: Pause und Einsatz schließen sich aus. */
    public static function breakDuringJob(): self
    {
        return new self(__('workshift.break_error_job_running'));
    }

    /** Seit 1.4.0: der nachgetragene Einsatz liegt in einer Pause des Fahrers. */
    public static function manualJobDuringBreak(ShiftBreak $break): self
    {
        return new self(__('workshift.break_error_manual_job', [
            'from' => format_datetime($break->started_at),
            'to' => $break->ended_at ? format_datetime($break->ended_at) : __('workshift.break_still_running'),
        ]));
    }

    /** Seit 1.4.0: das Einsatzende nennt einen Einsatz, den es für diesen Fahrer nicht gibt. */
    public static function jobNotFound(): self
    {
        return new self(__('driver.error_job_not_found'));
    }
}
