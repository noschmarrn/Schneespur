<?php

namespace App\Services\Notification;

use App\Events\JobCompleted;
use App\Listeners\SendJobCompletedNotification;
use App\Models\Job;
use Illuminate\Support\Facades\Cache;

/**
 * Der korrigierte Nachweis nach einem erneuten Wetterabruf.
 *
 * Ein erzwungener Wetterabruf feuert bewußt kein JobCompleted (1.2.1 Phase 2):
 * sonst ginge bei jedem Klick eine Mail hinaus. Der Kunde behielt deshalb den
 * als falsch erkannten Nachweis. Diesen Weg geht der Admin jetzt ausdrücklich,
 * einmal je neuerem Wetterstand.
 *
 * Der Listener wird direkt aufgerufen, nicht das Event gefeuert: andere
 * Listener und Module sollen keinen zweiten „Einsatz abgeschlossen" sehen.
 */
final class CorrectedProofNotifier
{
    private const PROOF_TYPES = ['job_completed', 'job_completed_updated'];

    public function canResend(Job $job): bool
    {
        if ($job->ended_at === null || $job->customer === null) {
            return false;
        }

        // Dieselbe Bedingung wie im Listener: ist die Benachrichtigung
        // inzwischen aus, schickte er still nichts.
        if (! ($job->customerObject?->auto_notify_email || $job->customer->auto_notify_email)) {
            return false;
        }

        $lastMail = $job->notificationLogs()
            ->whereIn('type', self::PROOF_TYPES)
            ->where('status', 'sent')
            ->max('created_at');

        if ($lastMail === null) {
            return false;
        }

        $newerWeather = $job->weatherSnapshots()
            ->where('fetched_at', '>', $lastMail)
            ->exists();

        return $newerWeather && $this->recipients($job) !== [];
    }

    /**
     * @return string[]
     */
    public function recipients(Job $job): array
    {
        return $job->customer === null
            ? []
            : NotificationRecipients::forObject($job->customerObject, $job->customer);
    }

    /**
     * @throws \DomainException 'corrected_proof_not_needed' (kein neuerer Stand oder
     *                           ein Versand läuft gerade) bzw. 'corrected_proof_failed'
     *                           (Versand lief, aber an niemanden erfolgreich)
     */
    public function resend(Job $job): void
    {
        // Zwei Tabs, zwei Admins, ein Browser-Retry: zwischen Prüfung und
        // sent-Log liegen PDF und SMTP. Die Sperre hält den zweiten Versuch
        // draußen, bis der erste protokolliert ist.
        $lock = Cache::lock('corrected-proof:'.$job->id, 120);

        if (! $lock->get()) {
            throw new \DomainException('corrected_proof_not_needed');
        }

        try {
            if (! $this->canResend($job)) {
                throw new \DomainException('corrected_proof_not_needed');
            }

            $lastSentId = $job->notificationLogs()->max('id') ?? 0;

            app(SendJobCompletedNotification::class)->handle(new JobCompleted($job, true, true));

            // Der Listener und die Kanäle fangen Fehler selbst ab und
            // protokollieren nur — ob wirklich etwas hinausging, steht allein
            // im Protokoll.
            $delivered = $job->notificationLogs()
                ->where('id', '>', $lastSentId)
                ->where('type', 'job_completed_updated')
                ->where('status', 'sent')
                ->exists();

            if (! $delivered) {
                throw new \DomainException('corrected_proof_failed');
            }
        } finally {
            $lock->release();
        }
    }
}
