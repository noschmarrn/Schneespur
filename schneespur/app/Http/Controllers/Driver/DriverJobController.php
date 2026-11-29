<?php

namespace App\Http\Controllers\Driver;

use App\Enums\LifecyclePoint;
use App\Support\ClientMoment;
use App\Support\LifecycleBounds;
use App\Exceptions\JobLifecycleException;
use App\Http\Controllers\Controller;
use App\Models\CustomerObject;
use App\Models\Vehicle;
use App\Services\Extension\JobTypeRegistry;
use App\Services\Extension\LifecycleFieldRegistry;
use App\Services\JobLifecycleService;
use App\Services\PhotoService;
use App\Services\Storage\StorageBackendRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class DriverJobController extends Controller
{
    public function start(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $registry = app(LifecycleFieldRegistry::class);
        // Offline nachgereichte Starts (client_occurred_at) bleiben ohne Fahrzeug gültig,
        // sonst bliebe der Eintrag nach einem 422 für immer in der Warteschlange.
        $vehicleRule = app(JobLifecycleService::class)->vehicleRequired($request->user(), 'start') && ! $request->filled('client_occurred_at')
            ? ['required', 'exists:vehicles,id']
            : ['nullable', 'exists:vehicles,id'];
        $validated = $request->validate(array_merge($registry->rules(LifecyclePoint::JobStart, $request->user()), [
            'customer_object_id' => ['required', 'exists:customer_objects,id'],
            'type' => ['required', Rule::in(app(JobTypeRegistry::class)->values())],
            'vehicle_id' => $vehicleRule,
            'client_occurred_at' => ['nullable', 'integer'],
        ]));

        $customerObject = CustomerObject::findOrFail($validated['customer_object_id']);
        $vehicle = isset($validated['vehicle_id']) ? Vehicle::find($validated['vehicle_id']) : null;
        $extra = Arr::only($validated, $registry->fieldKeys(LifecyclePoint::JobStart));

        // Offline erfaßt: Gerätezeit, frühestens Schichtbeginn bzw. Ende des vorigen Einsatzes.
        $service = app(JobLifecycleService::class);
        $at = isset($validated['client_occurred_at'])
            ? ClientMoment::resolve($validated['client_occurred_at'], LifecycleBounds::jobStart($service->findActiveShift($request->user())))
            : null;

        try {
            $service->startJob(
                $request->user(),
                $customerObject,
                $validated['type'],
                $vehicle,
                $extra,
                $at,
            );
        } catch (JobLifecycleException $e) {
            return $this->rejected($request, $e);
        }

        return redirect()->back()->with('success', __('job.started'));
    }

    public function end(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $registry = app(LifecycleFieldRegistry::class);
        $validated = $request->validate(array_merge($registry->rules(LifecyclePoint::JobEnd, $request->user()), [
            'notes' => ['nullable', 'string', 'max:1000'],
            'internal_notes' => ['nullable', 'string', 'max:1000'],
            'client_occurred_at' => ['nullable', 'integer'],
        ]));

        $extra = Arr::only($validated, $registry->fieldKeys(LifecyclePoint::JobEnd));

        // Offline erfaßt: Gerätezeit, frühestens der Einsatzbeginn.
        $service = app(JobLifecycleService::class);
        $at = isset($validated['client_occurred_at'])
            ? ClientMoment::resolve($validated['client_occurred_at'], $service->findActiveJob($request->user())?->started_at, null, true)
            : null;

        try {
            $service->endJob(
                $request->user(),
                $validated['notes'] ?? null,
                $extra,
                $validated['internal_notes'] ?? null,
                $at,
                ...(\App\Models\CustomerObject::travelMinutesFor($service->findActiveJob($request->user())?->customerObject, $request->only(['travel_to_minutes', 'travel_from_minutes']))),
            );
        } catch (JobLifecycleException $e) {
            return $this->rejected($request, $e);
        }

        return redirect()->back()->with('success', __('job.ended'));
    }

    public function active(Request $request): JsonResponse
    {
        $service = app(JobLifecycleService::class);
        $user = $request->user();

        $shift = $service->findActiveShift($user);
        $job = $shift ? $service->findActiveJob($user) : null;

        if ($job) {
            $job->loadCount('gpsPoints')->load(['customerObject.customer', 'vehicle', 'jobPhotos']);
        }

        $battery = Cache::get('driver_battery:'.$user->id);
        $batteryFresh = is_array($battery) && $battery['at'] >= now()->subMinutes(30)->timestamp;

        return response()->json([
            'phone_battery' => $batteryFresh ? [
                'level' => $battery['level'],
                'at' => Carbon::createFromTimestamp($battery['at'])->toIso8601String(),
            ] : null,
            'shift' => $shift ? [
                'id' => $shift->id,
                'started_at' => $shift->started_at->toIso8601String(),
            ] : null,
            'job' => $job ? [
                'id' => $job->id,
                'object_id' => $job->customer_object_id,
                'customer_name' => $job->customerObject?->customer?->name ?? '–',
                'object_name' => $job->customerObject?->name,
                'type_label' => $job->type->label(),
                'vehicle_label' => $job->vehicle?->displayLabel(),
                'started_at' => $job->started_at->toIso8601String(),
                'gps_points_count' => $job->gps_points_count,
                'photos_remaining' => PhotoService::MAX_PHOTOS_PER_JOB - $job->jobPhotos->count(),
                'photos' => $job->jobPhotos->map(fn ($p) => [
                    'id' => $p->id,
                    'thumbnail_url' => app(StorageBackendRegistry::class)->urlWithFallback($p->thumbnail_path),
                    'full_url' => app(StorageBackendRegistry::class)->urlWithFallback($p->file_path),
                    'caption' => $p->caption,
                ]),
            ] : null,
        ]);
    }

    /**
     * Ein aus der Offline-Warteschlange nachgesendeter Aufruf (client_occurred_at)
     * bekommt 422 statt Redirect: Axios folgte dem 302, der Eintrag galt als
     * synchronisiert, und ein abgelehnter Start verschwand ohne Spur. So bleibt
     * er als fehlgeschlagen stehen und der Fahrer sieht ihn.
     */
    private function rejected(Request $request, JobLifecycleException $e): \Symfony\Component\HttpFoundation\Response
    {
        return $request->has('client_occurred_at')
            ? response($e->getMessage(), 422)
            : redirect()->back()->with('error', $e->getMessage());
    }

}
