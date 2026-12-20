<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Markiert die Schichten von Nachtrags-Einsätzen (work_shifts.is_manual) und
 * holt die Schichten zurück, die 2026_09_02_120000 liegen ließ: dort wurde nur
 * der Einsatz auf Ortszeit korrigiert, seine Schicht blieb verschoben.
 *
 * Streng vorsichtig: angefaßt wird nur eine noch unmarkierte Schicht mit genau
 * einem Einsatz, der manuell ist, und deren Zeiten entweder gleich sind oder
 * beide genau um den damaligen Versatz abweichen. Alles andere bleibt. Der
 * Versatz wird je Zeitpunkt bestimmt, er kann an einer Zeitumstellung zwischen
 * Beginn und Ende wechseln. Ein zweiter Lauf findet nur noch markierte Schichten.
 */
return new class extends Migration
{
    // Zonenquelle wie in 2026_09_02_120000_shift_manual_jobs_to_local_time.
    private function zone(): DateTimeZone
    {
        $stored = null;

        try {
            $stored = DB::table('settings')->where('key', 'display_timezone')->value('value');
        } catch (\Throwable) {
            // Keine settings-Tabelle: Env-Wert.
        }

        foreach ([$stored, env('APP_DISPLAY_TIMEZONE')] as $candidate) {
            if (is_string($candidate) && $candidate !== ''
                && in_array($candidate, DateTimeZone::listIdentifiers(), true)) {
                return new DateTimeZone($candidate);
            }
        }

        return new DateTimeZone('Europe/Berlin');
    }

    /** Die Ortszeit des UTC-Werts als UTC gelesen: so lag die Schicht damals. */
    private function displaced(string $utcValue, DateTimeZone $zone, DateTimeZone $utc): string
    {
        return (new DateTimeImmutable($utcValue, $utc))->setTimezone($zone)->format('Y-m-d H:i:s');
    }

    private function norm(?string $value): ?string
    {
        return $value === null ? null : (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    public function up(): void
    {
        if (! Schema::hasColumn('work_shifts', 'is_manual')) {
            return;
        }

        $zone = $this->zone();
        $utc = new DateTimeZone('UTC');

        DB::table('work_shifts')
            ->where('is_manual', false)
            ->orderBy('id')
            ->chunkById(200, function ($shifts) use ($zone, $utc) {
                foreach ($shifts as $shift) {
                    if (empty($shift->started_at) || empty($shift->ended_at)) {
                        continue;
                    }

                    $jobs = DB::table('service_jobs')->where('work_shift_id', $shift->id)->limit(2)->get();
                    if ($jobs->count() !== 1 || ! $jobs[0]->is_manual
                        || empty($jobs[0]->started_at) || empty($jobs[0]->ended_at)) {
                        continue;
                    }

                    $job = $jobs[0];
                    $start = $this->norm($shift->started_at);
                    $end = $this->norm($shift->ended_at);
                    $jobStart = $this->norm($job->started_at);
                    $jobEnd = $this->norm($job->ended_at);

                    $equal = $start === $jobStart && $end === $jobEnd;
                    $isDisplaced = $start === $this->displaced($jobStart, $zone, $utc)
                        && $end === $this->displaced($jobEnd, $zone, $utc);

                    if ($equal || $isDisplaced) {
                        DB::table('work_shifts')->where('id', $shift->id)->update([
                            'started_at' => $jobStart,
                            'ended_at' => $jobEnd,
                            'is_manual' => true,
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Nur Schema wird zurückgenommen; verschobene Schichten bleiben korrigiert.
    }
};
