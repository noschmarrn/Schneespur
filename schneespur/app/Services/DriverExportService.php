<?php

namespace App\Services;

use App\Models\GpsPoint;
use App\Models\JobPhoto;
use App\Models\PendingGpsPoint;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\User;
use App\Services\Storage\StorageBackendRegistry;
use App\Support\CsvCell;
use Closure;
use RuntimeException;
use Throwable;
use ZipArchive;

/** Zeiten stehen in allen Dateien als ISO 8601 in UTC, offene Enden bleiben leer. */
class DriverExportService
{
    /** @var list<string> */
    private array $tempFiles = [];

    public function __construct(
        private readonly StorageBackendRegistry $storage,
        private readonly PendingGpsPoints $pendingGps,
    ) {}

    public function exportSingle(User $driver): string
    {
        return $this->build(function (ZipArchive $zip) use ($driver) {
            $this->addDriverFiles($zip, $driver, '');
            $this->addPhotos($zip, $driver);
        });
    }

    public function exportAll(): string
    {
        return $this->build(function (ZipArchive $zip) {
            foreach (User::drivers()->orderBy('name')->get() as $driver) {
                $this->addDriverFiles($zip, $driver, "fahrer-{$driver->id}/");
            }

            // Mit den Fotos aller Fahrer liefe der Export auf einfachem Webhosting ins Zeitlimit.
            $zip->addFromString('HINWEIS.txt', __('driver.export_note_no_photos')."\n");
        });
    }

    /** @param Closure(ZipArchive): void $fill */
    private function build(Closure $fill): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP zip extension is required for data export');
        }

        // Beim Zeit- oder Speicherlimit läuft kein finally, personenbezogene Daten dürfen trotzdem nicht liegen bleiben.
        register_shutdown_function($this->deleteTempFiles(...));

        try {
            $path = $this->tempFile();

            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create ZIP archive');
            }

            try {
                $fill($zip);
            } catch (Throwable $e) {
                // Ein offenes Archiv schriebe sich beim Freigeben selbst, also nach dem Aufräumen.
                $zip->unchangeAll();
                $zip->close();
                throw $e;
            }

            // Erst hier liest ZipArchive die Temp-Dateien.
            if (! $zip->close()) {
                throw new RuntimeException('Could not write ZIP archive');
            }

            $this->tempFiles = array_diff($this->tempFiles, [$path]);

            return $path;
        } finally {
            $this->deleteTempFiles();
        }
    }

    private function addDriverFiles(ZipArchive $zip, User $driver, string $prefix): void
    {
        $zip->addFromString($prefix.'profile.json', json_encode([
            'id' => $driver->id,
            'name' => $driver->name,
            'email' => $driver->email,
            'phone' => $driver->phone,
            'notes' => $driver->notes,
            'created_at' => $driver->created_at?->toIso8601String(),
            'dsgvo_informed_at' => $driver->dsgvo_informed_at?->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $this->addCsv($zip, $prefix.'dsgvo_confirmations.csv',
            ['confirmed_at', 'template_version', 'signed_by', 'ip_address', 'user_agent'],
            $driver->dsgvoConfirmations()->orderBy('confirmed_at')->get(),
            fn ($confirmation) => [
                $confirmation->confirmed_at?->toIso8601String(),
                $confirmation->template_version,
                $confirmation->signed_by,
                $confirmation->ip_address,
                $confirmation->user_agent,
            ]);

        // Interne Notizen gehören dem Betrieb und stehen bewußt nicht im Export.
        $this->addCsv($zip, $prefix.'jobs.csv', ['id', 'start', 'end', 'customer', 'notes'],
            $driver->serviceJobs()->with('customer')->lazyById(),
            fn ($job) => [
                $job->id,
                $job->started_at->toIso8601String(),
                $job->ended_at?->toIso8601String(),
                $job->customer?->name,
                $job->notes,
            ]);

        $this->addCsv($zip, $prefix.'workshifts.csv', ['id', 'start', 'end', 'driver'],
            $driver->workShifts()->lazyById(),
            fn ($shift) => [
                $shift->id,
                $shift->started_at->toIso8601String(),
                $shift->ended_at?->toIso8601String(),
                $driver->displayName(),
            ]);

        $this->addCsv($zip, $prefix.'locations.csv', ['id', 'lat', 'lon', 'timestamp'],
            $this->gpsPoints($driver),
            fn ($point) => [
                $point->id,
                sprintf('%.7F', $point->lat),
                sprintf('%.7F', $point->lon),
                gmdate('c', $point->timestamp),
            ]);

        // Verspätete Standorte ohne bekannten Einsatz, siehe PendingGpsPoints.
        $this->pendingGps->purge();
        $this->addCsv($zip, $prefix.'pending_locations.csv', ['lat', 'lon', 'timestamp'],
            PendingGpsPoint::where('user_id', $driver->id)->orderBy('timestamp')->toBase()->get(['lat', 'lon', 'timestamp']),
            fn ($point) => [
                sprintf('%.7F', $point->lat),
                sprintf('%.7F', $point->lon),
                gmdate('c', $point->timestamp),
            ]);

        $this->addCsv($zip, $prefix.'breaks.csv', ['id', 'workshift_id', 'start', 'end'],
            ShiftBreak::whereIn('work_shift_id', $driver->workShifts()->select('id'))->lazyById(),
            fn ($break) => [
                $break->id,
                $break->work_shift_id,
                $break->started_at->toIso8601String(),
                $break->ended_at?->toIso8601String(),
            ]);

        $this->addCsv($zip, $prefix.'break_changes.csv',
            ['id', 'workshift_id', 'changed_at', 'changed_by', 'action', 'old_start', 'old_end', 'new_start', 'new_end'],
            ShiftBreakChange::whereIn('work_shift_id', $driver->workShifts()->select('id'))->with('user')->lazyById(),
            fn ($change) => [
                $change->id,
                $change->work_shift_id,
                $change->created_at?->toIso8601String(),
                $change->user?->displayName() ?? __('workshift.log_deleted_user'),
                $change->action,
                $change->old_started_at?->toIso8601String(),
                $change->old_ended_at?->toIso8601String(),
                $change->new_started_at?->toIso8601String(),
                $change->new_ended_at?->toIso8601String(),
            ]);
    }

    /** Je Einsatz abgefragt, damit MySQL jeden Block über den Index auf job_id liest. */
    private function gpsPoints(User $driver): iterable
    {
        foreach ($driver->serviceJobs()->orderBy('id')->pluck('id') as $jobId) {
            yield from GpsPoint::where('job_id', $jobId)->select(['id', 'lat', 'lon', 'timestamp'])->toBase()->lazyById(1000);
        }
    }

    private function addPhotos(ZipArchive $zip, User $driver): void
    {
        $zip->addEmptyDir('photos');
        $missing = [];

        foreach (JobPhoto::whereIn('job_id', $driver->serviceJobs()->select('id'))->lazyById() as $photo) {
            // Name nur aus IDs, vom gespeicherten Pfad bleibt allein die Endung.
            $extension = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($photo->file_path, PATHINFO_EXTENSION))) ?: 'jpg';
            $name = "{$photo->job_id}-{$photo->id}.{$extension}";

            try {
                $contents = $this->storage->retrieveWithFallback($photo->file_path);
            } catch (Throwable $e) {
                report($e);
                $contents = null;
            }

            if ($contents === null) {
                $missing[] = $name;

                continue;
            }

            $file = $this->tempFile();
            if (file_put_contents($file, $contents) !== strlen($contents)) {
                throw new RuntimeException('Could not write temporary export file');
            }
            $this->addFile($zip, $file, 'photos/'.$name);
            // Bilder sind schon komprimiert, erneutes Packen kostet nur Laufzeit.
            $zip->setCompressionName('photos/'.$name, ZipArchive::CM_STORE);
        }

        if ($missing !== []) {
            $zip->addFromString('HINWEIS.txt', __('driver.export_note_missing_photos')."\n\n".implode("\n", $missing)."\n");
        }
    }

    /**
     * @param  list<string>  $header
     * @param  Closure(mixed): list<mixed>  $toRow
     */
    private function addCsv(ZipArchive $zip, string $name, array $header, iterable $records, Closure $toRow): void
    {
        $file = $this->tempFile();
        $stream = fopen($file, 'w');
        fputcsv($stream, $header, escape: '');

        foreach ($records as $record) {
            if (fputcsv($stream, CsvCell::escapeRow($toRow($record)), escape: '') === false) {
                throw new RuntimeException('Could not write temporary export file');
            }
        }

        if (! fclose($stream)) {
            throw new RuntimeException('Could not write temporary export file');
        }

        $this->addFile($zip, $file, $name);
    }

    private function addFile(ZipArchive $zip, string $file, string $name): void
    {
        if (! $zip->addFile($file, $name)) {
            throw new RuntimeException('Could not add file to ZIP archive');
        }
    }

    private function tempFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'schneespur-export-');
        if ($file === false) {
            throw new RuntimeException('Could not create temporary export file');
        }

        return $this->tempFiles[] = $file;
    }

    private function deleteTempFiles(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        $this->tempFiles = [];
    }
}
