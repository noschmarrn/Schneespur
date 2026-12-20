<?php

namespace App\Http\Controllers\Driver;

use App\Exceptions\JobLifecycleException;
use App\Http\Controllers\Controller;
use App\Services\JobLifecycleService;
use App\Support\ClientMoment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DriverBreakController extends Controller
{
    use RejectsQueuedActions;

    public function start(Request $request): Response
    {
        $validated = $request->validate(['client_occurred_at' => ['nullable', 'integer']]);

        try {
            // Roher Zeitpunkt: der Dienst sucht damit Schicht und vorhandene Pause.
            app(JobLifecycleService::class)->startBreak($request->user(), ClientMoment::raw($validated['client_occurred_at'] ?? null));
        } catch (JobLifecycleException $e) {
            return $this->rejected($request, $e);
        }

        return redirect()->back()->with('success', __('workshift.break_started'));
    }

    public function end(Request $request): RedirectResponse
    {
        $validated = $request->validate(['client_occurred_at' => ['nullable', 'integer']]);

        app(JobLifecycleService::class)->endBreak($request->user(), ClientMoment::raw($validated['client_occurred_at'] ?? null));

        return redirect()->back()->with('success', __('workshift.break_ended'));
    }
}
