<?php

namespace App\Services;

use App\Models\GpsPoint;
use App\Models\Job;
use App\Models\PendingGpsPoint;
use App\Models\User;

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

    /** Legt Punkte von nach dem Einsatzende zurück: sie können zum nächsten, noch nicht übertragenen Einsatz gehören. */
    public function takeBackAfterEnd(Job $job): void
    {
        $late = $job->gpsPoints()->where('timestamp', '>', $job->ended_at->getTimestamp());

        (clone $late)->where('timestamp', '>=', $this->oldest())->toBase()->get(self::COLUMNS)
            ->map(fn ($point) => (array) $point)
            ->chunk(500)
            ->each(fn ($chunk) => PendingGpsPoint::insertOrIgnore($chunk->values()->all()));

        $late->delete();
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
