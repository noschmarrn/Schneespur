<?php

namespace App\Http\Controllers\Driver;

use App\Exceptions\JobLifecycleException;
use App\Http\Controllers\Controller;
use App\Services\JobLifecycleService;
use App\Support\ClientMoment;
use App\Support\LifecycleBounds;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DriverBreakController extends Controller
{
    use RejectsQueuedActions;

    public function start(Request $request): Response
    {
        $validated = $request->validate(['client_occurred_at' => ['nullable', 'integer']]);

        // Ohne Untergrenze: der Dienst braucht den gemeldeten Zeitpunkt selbst,
        // um Schicht und schon vorhandene Pause zu finden.
        $at = isset($validated['client_occurred_at']) ? ClientMoment::resolve($validated['client_occurred_at']) : null;

        try {
            app(JobLifecycleService::class)->startBreak($request->user(), $at);
        } catch (JobLifecycleException $e) {
            return $this->rejected($request, $e);
        }

        return redirect()->back()->with('success', __('workshift.break_started'));
    }

    public function end(Request $request): RedirectResponse
    {
        $validated = $request->validate(['client_occurred_at' => ['nullable', 'integer']]);
        $at = isset($validated['client_occurred_at'])
            ? ClientMoment::resolve($validated['client_occurred_at'], LifecycleBounds::breakEnd($request->user()), null, true)
            : null;

        app(JobLifecycleService::class)->endBreak($request->user(), $at);

        return redirect()->back()->with('success', __('workshift.break_ended'));
    }
}
