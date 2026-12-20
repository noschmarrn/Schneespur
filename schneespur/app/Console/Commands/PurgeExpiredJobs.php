<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\RetentionService;
use Illuminate\Console\Command;

class PurgeExpiredJobs extends Command
{
    protected $signature = 'jobs:retention-delete
        {--dry-run : Show what would be deleted without deleting}
        {--limit=50 : Maximum jobs to delete per run}';

    protected $description = 'Delete expired jobs after the configured retention period, preserving monthly aggregates.';

    public function handle(RetentionService $retentionService): int
    {
        $isDryRun = $this->option('dry-run');
        $limit = (int) $this->option('limit');

        if (! $isDryRun && ! Setting::get('retention_auto_delete', false)) {
            $this->info('Auto-Löschung ist deaktiviert.');

            return 0;
        }

        $jobs = $retentionService->getExpiredJobs($limit);

        $shifts = $retentionService->expiredShifts()->orderBy('ended_at')->limit($limit)->get();

        if ($jobs->isEmpty() && $shifts->isEmpty()) {
            $this->info('Keine abgelaufenen Einsätze oder Schichten.');

            return 0;
        }

        if ($isDryRun) {
            $this->info("Folgende Einsätze würden gelöscht ({$jobs->count()}):");
            $this->table(
                ['ID', 'Kunde', 'Beendet am'],
                $jobs->map(fn ($job) => [
                    $job->id,
                    $job->customer?->name ?? '–',
                    format_datetime($job->ended_at),
                ]),
            );
            $this->info("Schichten ohne Einsatz, die mit gelöscht würden: {$shifts->count()}");

            return 0;
        }

        $deleted = $retentionService->purge($limit);
        $shiftsDeleted = $retentionService->lastShiftsDeleted;

        $this->info("{$deleted} Einsätze gelöscht und in Monatsstatistik aggregiert, {$shiftsDeleted} Schichten ohne Einsatz gelöscht.");

        if ($deleted < $jobs->count()) {
            $failed = $jobs->count() - $deleted;
            $this->warn("{$failed} Einsätze konnten nicht gelöscht werden. Siehe Laravel-Log.");
        }

        return 0;
    }
}
