<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class AdminWorkShiftController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('workshifts.view');

        [$from, $to] = \App\Support\LocalDay::range($request->started_after, $request->started_before);

        $shifts = WorkShift::query()
            ->with('user')
            ->withCount('jobs')
            ->when($request->user_id, fn ($q, $id) => $q->where('user_id', $id))
            // Lokale Tage, der Bis-Tag eingeschlossen (vorher: `<= Y-m-d` = dessen Mitternacht).
            ->when($from, fn ($q) => $q->where('started_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('started_at', '<', $to))
            ->orderByDesc('started_at')
            ->paginate(25)
            ->withQueryString();

        $drivers = User::drivers()->orderBy('name')->get();

        return view('admin.workshifts.index', compact('shifts', 'drivers'));
    }

    public function show(WorkShift $workShift): View
    {
        Gate::authorize('workshifts.view');

        $workShift->load(['user', 'jobs.customer']);

        $duration = null;
        if ($workShift->started_at && $workShift->ended_at) {
            $duration = $workShift->started_at->diffForHumans($workShift->ended_at, true);
        }

        return view('admin.workshifts.show', compact('workShift', 'duration'));
    }
}
