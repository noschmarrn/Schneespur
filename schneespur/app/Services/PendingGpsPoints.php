<?php

namespace App\Services;

use App\Models\GpsPoint;
use App\Models\Job;
use App\Models\PendingGpsPoint;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Zwischenspeicher für Standorte, die verspätet ankommen und (noch) in keinen
 * bekannten Einsatz fallen: Fährt ein Fahrer komplett ohne Netz, schickt
 * OwnTracks die Punkte oft, bevor Beginn und Ende des Einsatzes übertragen sind.
 *
 * Die Datenschutz-Information (resources/views/dsgvo/default-template*) beschreibt
 * genau dieses Verhalten. Wer hier Zeiten oder Bedingungen ändert, ändert sie dort mit.
 */
class PendingGpsPoints
{
    private const LATE_SECONDS = 120;

    private const MAX_AGE_HOURS = 24;

    private const COLUMNS = ['user_id', 'lat', 'lon', 'timestamp', 'altitude', 'battery', 'velocity', 'accuracy'];

    /**
     * Pünktliche Standorte werden nie gespeichert (false).
     *
     * @param  array<string, mixed>  $point
     * @param  int|null  $sentAt  Wann das Handy die Meldung erstellt hat. Liegt es still, meldet es auch
     *                            pünktlich einen alten Standort; das ist keine Verspätung.
     */
    public function hold(User $user, array $point, ?int $sentAt): bool
    {
        $at = $point['timestamp'];

        if (max($at, $sentAt ?? 0) >= now()->getTimestamp() - self::LATE_SECONDS || $at < $this->oldest()) {
            return false;
        }

        $this->purge();

        // Erneut gesendet, und der Punkt gehört längst zu einem Einsatz.
        if (GpsPoint::where('timestamp', $at)->where('user_id', $user->id)->exists()) {
            return false;
        }

        PendingGpsPoint::insertOrIgnore(['user_id' => $user->id] + $point);

        return true;
    }

    /** Nimmt einen Punkt heraus. False: eine gleichzeitige Übernahme war schneller. */
    public function release(User $user, int $timestamp): bool
    {
        return PendingGpsPoint::where('user_id', $user->id)->where('timestamp', $timestamp)->delete() > 0;
    }

    /**
     * Übernimmt passende Punkte in einen laufenden oder beendeten Einsatz. Läuft in
     * dessen Transaktion und sperrt nur die gefundenen Zeilen, nie einen Bereich.
     */
    public function moveToJob(Job $job): void
    {
        $from = $job->started_at->getTimestamp() - JobLifecycleService::GPS_CLOCK_TOLERANCE_SECONDS;

        $ids = PendingGpsPoint::where('user_id', $job->user_id)
            ->where('timestamp', '>=', max($from, $this->oldest()))
            ->when($job->ended_at, fn ($q, $end) => $q->where('timestamp', '<=', $end->getTimestamp()))
            ->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        // Gesperrt gelesen: was ein gleichzeitiger Ping schon selbst zugeordnet hat, fehlt hier.
        $points = PendingGpsPoint::whereKey($ids)->orderBy('id')->lockForUpdate()->toBase()->get(['id', ...self::COLUMNS]);
        $known = $job->gpsPoints()->pluck('timestamp')->flip();
        $now = now();

        $points->reject(fn ($point) => $known->has($point->timestamp))
            ->map(fn ($point) => ['job_id' => $job->id, 'created_at' => $now, 'updated_at' => $now] + array_diff_key((array) $point, ['id' => 0]))
            ->chunk(500)
            ->each(fn ($chunk) => GpsPoint::insert($chunk->values()->all()));

        PendingGpsPoint::whereKey($points->pluck('id'))->delete();
    }

    /**
     * Ohne Netz beendet: Bis das Ende ankam, galt der Einsatz hier als laufend und bekam
     * Punkte von danach. Sie gehen zurück in den Zwischenspeicher, denn sie können zum
     * nächsten, noch nicht übertragenen Einsatz gehören. Nur bei nachgereichtem Ende,
     * sonst kostete eine vorgehende Handyuhr die letzten Punkte.
     */
    public function takeBackAfterEnd(Job $job): void
    {
        // Gemessen am Speichern des Endes, nicht an jetzt: der Ping prüft dasselbe etwas später.
        if ($job->ended_at->gte($job->updated_at->copy()->subMinute())) {
            return;
        }

        $late = $job->gpsPoints()->where('timestamp', '>', $job->ended_at->getTimestamp());

        // Gesperrt gelesen: löscht genau das, was es auch zurücklegt, selbst in einer äußeren Transaktion.
        (clone $late)->where('timestamp', '>=', $this->oldest())->lockForUpdate()->toBase()->get(self::COLUMNS)
            ->map(fn ($point) => (array) $point)
            ->chunk(500)
            ->each(fn ($chunk) => PendingGpsPoint::insertOrIgnore($chunk->values()->all()));

        $late->delete();
    }

    /**
     * Für den Ping, nachdem er einen Punkt in einen laufenden Einsatz geschrieben hat: kam währenddessen dessen
     * nachgereichtes Ende an, ist endJob mit dem Aufräumen schon fertig. True: der Punkt muß neu zugeordnet werden.
     * Die Lesesperre wartet auf ein laufendes endJob und liefert auch in einer Transaktion den neuesten Stand.
     */
    public function endedBefore(Job $job, int $timestamp): bool
    {
        $job = Job::whereKey($job->id)->sharedLock()->first();

        if ($job?->ended_at === null || $timestamp <= $job->ended_at->getTimestamp()) {
            return false;
        }

        // Die Zeilensperre muß vom Lesen bis zum Löschen halten: ein zweiter Ping schreibt womöglich gerade.
        DB::transaction(fn () => $this->takeBackAfterEnd($job));

        return true;
    }

    /** Erst lesen, dann nach Schlüssel löschen: meist ist nichts da, und es wird kein Bereich gesperrt. */
    public function purge(): void
    {
        $ids = PendingGpsPoint::where('timestamp', '<', $this->oldest())->pluck('id');

        if ($ids->isNotEmpty()) {
            PendingGpsPoint::whereKey($ids)->delete();
        }
    }

    private function oldest(): int
    {
        return now()->subHours(self::MAX_AGE_HOURS)->getTimestamp();
    }
}
