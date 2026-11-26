<?php

namespace App\Services\Notification;

use App\Events\JobCompleted;
use App\Listeners\SendJobCompletedNotification;
use App\Models\Job;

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

    public function resend(Job $job): void
    {
        if (! $this->canResend($job)) {
            throw new \DomainException('corrected_proof_not_needed');
        }

        app(SendJobCompletedNotification::class)->handle(new JobCompleted($job, true, true));
    }
}
