<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Models\Job;
use App\Models\JobPhoto;
use App\Services\JobLifecycleService;
use App\Services\PhotoService;
use App\Services\Storage\StorageBackendRegistry;
use App\Support\ClientMoment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DriverPhotoController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'photo' => ['required', 'image', 'mimes:jpeg,png,heic,webp', 'max:10240'],
            'caption' => ['nullable', 'string', 'max:255'],
            'job_id' => ['nullable', 'integer'],
            'client_ref' => ['nullable', 'string', 'max:64'],
            'photo_ref' => ['nullable', 'string', 'max:64'],
            'client_occurred_at' => ['nullable', 'integer'],
        ]);

        // Wie beim Einsatzende: ID vor Kennung. Ohne beides (Seite von vor dem Update) ist der laufende Einsatz gemeint.
        $named = isset($validated['job_id']) || isset($validated['client_ref']);
        $job = $named
            ? Job::where('user_id', $request->user()->id)
                ->where(isset($validated['job_id']) ? ['id' => $validated['job_id']] : ['client_ref' => $validated['client_ref']])
                ->first()
            : app(JobLifecycleService::class)->findActiveJob($request->user());

        if (! $job) {
            return response()->json(['message' => __($named ? 'driver.photo_job_not_found' : 'job.no_active_job')], 422);
        }

        // Vor der Suche nach der Kennung zählen: Kommt das Foto dazwischen an, entscheidet store() unter der Sperre.
        $hasRoom = PhotoService::canAddPhoto($job);
        $photoRef = $validated['photo_ref'] ?? null;
        // Schon angekommen, nur die Antwort ging verloren: vor allen Grenzen prüfen.
        if ($photoRef !== null && $known = $job->jobPhotos()->where('client_ref', $photoRef)->first()) {
            return $this->stored($known, $job, 200);
        }

        if ($job->isLocked()) {
            return response()->json(['message' => __('driver.photo_too_late')], 422);
        }

        if (! $hasRoom) {
            return $this->limitReached();
        }

        $takenAt = ClientMoment::resolve($validated['client_occurred_at'] ?? null, $job->started_at, acceptOlderThanMaxAge: true);
        $photo = app(PhotoService::class)->store(
            $validated['photo'],
            $job,
            $photoRef,
            $job->ended_at ? $takenAt->min($job->ended_at) : $takenAt,
        );

        if ($photo === null) {
            return $this->limitReached();
        }

        if (! empty($validated['caption'])) {
            $photo->update(['caption' => $validated['caption']]);
        }

        return $this->stored($photo, $job, 201);
    }

    private function limitReached(): JsonResponse
    {
        return response()->json([
            'message' => __('job.photo_limit_reached', ['max' => PhotoService::MAX_PHOTOS_PER_JOB]),
        ], 422);
    }

    private function stored(JobPhoto $photo, Job $job, int $status): JsonResponse
    {
        $registry = app(StorageBackendRegistry::class);

        return response()->json([
            'id' => $photo->id,
            'thumbnail_url' => $registry->resolve()->url($photo->thumbnail_path),
            'photos_remaining' => PhotoService::MAX_PHOTOS_PER_JOB - $job->jobPhotos()->count(),
        ], $status);
    }
}
