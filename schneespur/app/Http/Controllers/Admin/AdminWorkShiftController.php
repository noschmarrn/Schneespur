<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\WorkTime;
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
            ->with(['user' => fn ($q) => $q->withAnonymized()])
            ->withCount('jobs')
            ->when($request->user_id, fn ($q, $id) => $q->where('user_id', $id))
            // Lokale Tage, der Bis-Tag eingeschlossen (vorher: `<= Y-m-d` = dessen Mitternacht).
            ->when($from, fn ($q) => $q->where('started_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('started_at', '<', $to))
            ->orderByDesc('started_at')
            ->paginate(25)
            ->withQueryString();

        $drivers = User::drivers()->orderBy('name')->get();

        // Einmal je Fahrer über die Zeitspanne seiner Zeilen statt einmal je Zeile.
        $rows = [];
        foreach ($shifts->groupBy('user_id') as $userId => $own) {
            foreach (WorkTime::forDriver($userId, $own->min('started_at'), $own->max('started_at')->copy()->addSecond()) as $row) {
                $rows[$row->shift->id] = $row;
            }
        }

        return view('admin.workshifts.index', compact('shifts', 'drivers', 'rows'));
    }

    public function show(WorkShift $workShift): View
    {
        Gate::authorize('workshifts.view');

        $workShift->load(['user' => fn ($q) => $q->withAnonymized(), 'jobs.customer']);

        return view('admin.workshifts.show', [
            'workShift' => $workShift,
            'row' => WorkTime::forShift($workShift),
        ]);
    }
}
