<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Http\Requests\ShiftBreakPeriodRequest;
use App\Models\ShiftBreak;
use App\Models\WorkShift;
use App\Services\ShiftBreakEditor;
use App\Support\WorkTime;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\View\View;

/** Eigene Schichten. Fremdes ist 404, auch für einen Admin, der selbst fährt. */
class DriverShiftHistoryController extends Controller implements HasMiddleware
{
    /** Als Middleware, damit 404 vor der Prüfung der Eingaben kommt. */
    public static function middleware(): array
    {
        return [function (Request $request, Closure $next) {
            $shift = $request->route('workShift');
            $break = $request->route('break');
            abort_unless($shift->user_id === $request->user()->id, 404);
            abort_if($break && $break->work_shift_id !== $shift->id, 404);

            return $next($request);
        }];
    }

    public function show(WorkShift $workShift): View
    {
        return view('driver.me.shift', [
            'row' => $row = WorkTime::forShift($workShift),
            'shift' => $row->shift,
            'jobs' => $workShift->jobs()->with(['customer', 'customerObject.customer'])->orderBy('started_at')->get(),
        ]);
    }

    public function storeBreak(ShiftBreakPeriodRequest $request, WorkShift $workShift, ShiftBreakEditor $editor): RedirectResponse
    {
        $request->apply($workShift, fn ($start, $end) => $editor->add($workShift, $request->user(), $start, $end));

        return redirect()->route('driver.me.shift', $workShift)->with('success', __('me.break_added'));
    }

    public function extendBreak(ShiftBreakPeriodRequest $request, WorkShift $workShift, ShiftBreak $break, ShiftBreakEditor $editor): RedirectResponse
    {
        $request->apply($workShift, fn ($start, $end) => $editor->extend($break, $request->user(), $start, $end), $break);

        return redirect()->route('driver.me.shift', $workShift)->with('success', __('me.break_extended'));
    }
}
