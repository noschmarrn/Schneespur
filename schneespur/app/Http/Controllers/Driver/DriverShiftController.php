<?php

namespace App\Http\Controllers\Driver;

use App\Enums\LifecyclePoint;
use Carbon\CarbonInterface;
use App\Models\WorkShift;
use App\Support\ClientMoment;
use App\Exceptions\JobLifecycleException;
use App\Http\Controllers\Controller;
use App\Services\Extension\LifecycleFieldRegistry;
use App\Services\JobLifecycleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class DriverShiftController extends Controller
{
    public function start(Request $request): RedirectResponse
    {
        $registry = app(LifecycleFieldRegistry::class);
        $validated = $request->validate(array_merge(
            ['client_occurred_at' => ['nullable', 'integer']],
            $registry->rules(LifecyclePoint::ShiftStart, $request->user()),
        ));
        $extra = Arr::only($validated, $registry->fieldKeys(LifecyclePoint::ShiftStart));
        $at = isset($validated['client_occurred_at']) ? ClientMoment::resolve($validated['client_occurred_at']) : null;

        try {
            app(JobLifecycleService::class)->startShift($request->user(), $extra, $at);
        } catch (JobLifecycleException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', __('workshift.started'));
    }

    public function end(Request $request): RedirectResponse
    {
        $registry = app(LifecycleFieldRegistry::class);
        $validated = $request->validate(array_merge(
            ['client_occurred_at' => ['nullable', 'integer']],
            $registry->rules(LifecyclePoint::ShiftEnd, $request->user()),
        ));
        $extra = Arr::only($validated, $registry->fieldKeys(LifecyclePoint::ShiftEnd));
        $service = app(JobLifecycleService::class);
        $at = isset($validated['client_occurred_at'])
            ? ClientMoment::resolve($validated['client_occurred_at'], $this->shiftEndLowerBound($service->findActiveShift($request->user())))
            : null;

        try {
            $service->endShift($request->user(), $extra, $at);
        } catch (JobLifecycleException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', __('workshift.ended'));
    }

    /**
     * Eine offline beendete Schicht endet frühestens mit ihrem Beginn bzw.
     * dem letzten Einsatzende — sonst läge ein Einsatz außerhalb seiner Schicht.
     */
    private function shiftEndLowerBound(?WorkShift $shift): ?CarbonInterface
    {
        if ($shift === null) {
            return null;
        }

        $lastJobEnd = $shift->jobs()->whereNotNull('ended_at')->max('ended_at');

        return $lastJobEnd !== null && $shift->started_at->lessThan($lastJobEnd)
            ? \Illuminate\Support\Carbon::parse($lastJobEnd)
            : $shift->started_at;
    }
}
