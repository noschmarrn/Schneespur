<?php

namespace App\Http\Controllers\Driver;

use App\Enums\LifecyclePoint;
use App\Support\ClientMoment;
use App\Support\LifecycleBounds;
use App\Exceptions\JobLifecycleException;
use App\Http\Controllers\Controller;
use App\Services\Extension\LifecycleFieldRegistry;
use App\Services\JobLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

class DriverShiftController extends Controller
{
    use RejectsQueuedActions;

    public function start(Request $request): Response
    {
        $registry = app(LifecycleFieldRegistry::class);
        $validated = $request->validate(array_merge(
            $registry->rules(LifecyclePoint::ShiftStart, $request->user()),
            ['client_occurred_at' => ['nullable', 'integer']],
        ));
        $extra = Arr::only($validated, $registry->fieldKeys(LifecyclePoint::ShiftStart));
        $at = isset($validated['client_occurred_at'])
            ? ClientMoment::resolve($validated['client_occurred_at'], LifecycleBounds::shiftStart($request->user()))
            : null;

        try {
            app(JobLifecycleService::class)->startShift($request->user(), $extra, $at, ClientMoment::raw($validated['client_occurred_at'] ?? null));
        } catch (JobLifecycleException $e) {
            return $this->rejected($request, $e);
        }

        return redirect()->back()->with('success', __('workshift.started'));
    }

    public function end(Request $request): Response
    {
        $registry = app(LifecycleFieldRegistry::class);
        $validated = $request->validate(array_merge(
            $registry->rules(LifecyclePoint::ShiftEnd, $request->user()),
            ['client_occurred_at' => ['nullable', 'integer']],
        ));
        $extra = Arr::only($validated, $registry->fieldKeys(LifecyclePoint::ShiftEnd));
        $service = app(JobLifecycleService::class);
        $at = isset($validated['client_occurred_at'])
            ? ClientMoment::resolve($validated['client_occurred_at'], LifecycleBounds::shiftEnd($service->findActiveShift($request->user())))
            : null;

        try {
            $service->endShift($request->user(), $extra, $at, ClientMoment::raw($validated['client_occurred_at'] ?? null));
        } catch (JobLifecycleException $e) {
            return $this->rejected($request, $e);
        }

        return redirect()->back()->with('success', __('workshift.ended'));
    }

}
