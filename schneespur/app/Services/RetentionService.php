<?php

namespace App\Services;

use App\Models\GpsPoint;
use App\Models\Job;
use App\Models\MonthlyStatistic;
use App\Models\Setting;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\WorkShift;
use App\Services\Storage\StorageBackendRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RetentionService
{
    /** Schichten, die der letzte purge()-Lauf geloescht hat (purge() selbst liefert die Einsatzzahl). */
    public int $lastShiftsDeleted = 0;

    public function __construct(
        private readonly JobAuditService $auditService,
        private readonly StorageBackendRegistry $storageRegistry,
    ) {}

    public function getExpiredJobs(int $limit = 50): Collection
    {
        $retentionYears = (int) Setting::get('retention_years', 3);

        return Job::whereNotNull('ended_at')
            ->where('ended_at', '<', now()->subYears($retentionYears))
            ->orderBy('ended_at', 'asc')
            ->limit($limit)
            ->get();
    }

    public function getRetentionStats(): ?object
    {
        $retentionYears = (int) Setting::get('retention_years', 3);

        $jobs = Job::whereNotNull('ended_at')
            ->where('ended_at', '<', now()->subYears($retentionYears));
        $shifts = $this->expiredShifts();

        $count = $jobs->count();
        $shiftCount = $shifts->count();

        if ($count === 0 && $shiftCount === 0) {
            return null;
        }

        $oldestDate = collect([$jobs->min('ended_at'), $shifts->min('ended_at')])->filter()->min();

        return (object) [
            'count' => $count,
            'shiftCount' => $shiftCount,
            'oldestDate' => $oldestDate,
        ];
    }

    public function aggregateForMonth(int $year, int $month, Collection $jobs): void
    {
        $counts = $jobs
            ->groupBy(fn (Job $job) => $job->type?->value)
            ->reject(fn ($group, $key) => $key === null || $key === '')
            ->map(fn ($group) => $group->count())
            ->toArray();

        $totalGpsPoints = $jobs->sum(fn (Job $job) => $job->gpsPoints()->count());
        $totalPhotos = $jobs->sum(fn (Job $job) => $job->jobPhotos()->count());

        $totalDurationMinutes = $jobs->sum(function (Job $job) {
            if (! $job->started_at || ! $job->ended_at) {
                return 0;
            }

            return $job->started_at->diffInMinutes($job->ended_at);
        });

        $uniqueCustomers = $jobs->pluck('customer_id')->filter()->unique()->count();
        $uniqueDrivers = $jobs->pluck('user_id')->filter()->unique()->count();
        $manualCount = $jobs->where('is_manual', true)->count();

        $temperatures = $jobs->flatMap(
            fn (Job $job) => $job->weatherSnapshots->pluck('temperature')
        )->filter(fn ($t) => $t !== null);

        $avgTemperature = $temperatures->isNotEmpty()
            ? round($temperatures->avg(), 2)
            : null;

        $existing = MonthlyStatistic::where('year', $year)->where('month', $month)->first();

        if ($existing) {
            $mergedCounts = $existing->counts ?? [];
            foreach ($counts as $type => $n) {
                $mergedCounts[$type] = ($mergedCounts[$type] ?? 0) + $n;
            }

            $existing->update([
                'total_jobs' => $existing->total_jobs + $jobs->count(),
                'counts' => $mergedCounts,
                'manual_count' => $existing->manual_count + $manualCount,
                'total_gps_points' => $existing->total_gps_points + $totalGpsPoints,
                'total_photos' => $existing->total_photos + $totalPhotos,
                'total_duration_minutes' => $existing->total_duration_minutes + $totalDurationMinutes,
                'avg_temperature' => $avgTemperature !== null
                    ? ($existing->avg_temperature !== null
                        ? round(($existing->avg_temperature + $avgTemperature) / 2, 2)
                        : $avgTemperature)
                    : $existing->avg_temperature,
                'unique_customers' => $existing->unique_customers + $uniqueCustomers,
                'unique_drivers' => $existing->unique_drivers + $uniqueDrivers,
            ]);
        } else {
            MonthlyStatistic::create([
                'year' => $year,
                'month' => $month,
                'total_jobs' => $jobs->count(),
                'counts' => $counts,
                'manual_count' => $manualCount,
                'total_gps_points' => $totalGpsPoints,
                'total_photos' => $totalPhotos,
                'total_duration_minutes' => $totalDurationMinutes,
                'avg_temperature' => $avgTemperature,
                'unique_customers' => $uniqueCustomers,
                'unique_drivers' => $uniqueDrivers,
            ]);
        }
    }

    public function deleteJob(Job $job): void
    {
        $photos = $job->jobPhotos()->get();

        $active = $this->storageRegistry->resolve();
        $local = $this->storageRegistry->resolve(StorageBackendRegistry::DEFAULT_BACKEND);

        foreach ($photos as $photo) {
            $paths = array_filter([
                $photo->file_path,
                $photo->thumbnail_path,
                $photo->annotated_path,
            ]);

            foreach ($paths as $path) {
                $active->delete($path);
                if ($active->slug() !== $local->slug()) {
                    $local->delete($path);
                }
            }
        }

        GpsPoint::where('job_id', $job->id)->delete();

        $this->auditService->logDeletion($job);

        $workShiftId = $job->work_shift_id;

        $job->delete();

        if ($workShiftId) {
            // Nur eine nachgetragene Schicht geht mit; eine echte ist der Arbeitszeitnachweis.
            $this->deleteShiftIfEmpty(WorkShift::where('is_manual', true), $workShiftId);
        }
    }

    public function purge(int $limit = 50): int
    {
        $deleted = $this->purgeJobs($this->getExpiredJobs($limit));

        // Nach den Einsaetzen, damit auch Schichten drankommen, die dieser Lauf geleert hat.
        $this->lastShiftsDeleted = $this->purgeShifts($limit);

        return $deleted;
    }

    /** Beendete Schichten ohne Einsatz, deren Ende die Aufbewahrungsfrist ueberschritten hat. */
    public function expiredShifts(): Builder
    {
        $retentionYears = (int) Setting::get('retention_years', 3);

        return WorkShift::whereNotNull('ended_at')
            ->where('ended_at', '<', now()->subYears($retentionYears))
            ->whereDoesntHave('jobs');
    }

    public function purgeShifts(int $limit = 50): int
    {
        $deleted = 0;
        foreach ($this->expiredShifts()->orderBy('ended_at')->limit($limit)->get() as $shift) {
            try {
                if ($this->deleteShiftIfEmpty($this->expiredShifts(), $shift->id)) {
                    $deleted++;
                }
            } catch (\Throwable $e) {
                Log::error("Retention: Failed to delete work shift {$shift->id}", [
                    'work_shift_id' => $shift->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($deleted > 0) {
            Log::info("Retention: {$deleted} work shifts deleted");
        }

        return $deleted;
    }

    /** Sperrt die Schicht und prueft sie erneut; ein inzwischen angehaengter Einsatz wuerde sonst per Kaskade mitgeloescht. */
    private function deleteShiftIfEmpty(Builder $scope, int $id): bool
    {
        return DB::transaction(function () use ($scope, $id) {
            $shift = $scope->whereKey($id)->whereDoesntHave('jobs')->lockForUpdate()->first();

            if (! $shift) {
                return false;
            }

            // Pausen und Protokoll gehoeren zur Schicht; nicht auf Datenbank-Kaskaden verlassen.
            ShiftBreak::where('work_shift_id', $id)->delete();
            ShiftBreakChange::where('work_shift_id', $id)->delete();
            $shift->delete();

            return true;
        });
    }

    private function purgeJobs(Collection $jobs): int
    {
        if ($jobs->isEmpty()) {
            return 0;
        }

        $jobs->load(['jobPhotos', 'gpsPoints', 'weatherSnapshots']);

        // Grouped by calendar month. In UTC a job driven on New Year's Eve
        // after 18:00 local (Chicago) falls into the following year.
        $grouped = $jobs->groupBy(fn (Job $job) => $job->localEndedAt()->format('Y-m'));

        foreach ($grouped as $yearMonth => $monthJobs) {
            [$year, $month] = explode('-', $yearMonth);
            $this->aggregateForMonth((int) $year, (int) $month, $monthJobs);
        }

        $deleted = 0;

        foreach ($jobs as $job) {
            try {
                $this->deleteJob($job);
                $deleted++;
            } catch (\Throwable $e) {
                Log::error("Retention: Failed to delete job {$job->id}", [
                    'job_id' => $job->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $deleted;
    }
}
