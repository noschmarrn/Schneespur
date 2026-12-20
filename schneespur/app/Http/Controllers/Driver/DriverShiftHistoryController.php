<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Http\Requests\ShiftBreakPeriodRequest;
use App\Models\ShiftBreak;
use App\Models\WorkShift;
use App\Services\ShiftBreakEditor;
use App\Support\WorkTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Eigene Schichten. Fremdes ist 404, auch für einen Admin, der selbst fährt. */
class DriverShiftHistoryController extends Controller
{
    public function show(Request $request, WorkShift $workShift): View
    {
        $this->assertOwn($request, $workShift);

        return view('driver.me.shift', [
            'row' => $row = WorkTime::forShift($workShift),
            'shift' => $row->shift,
            'jobs' => $workShift->jobs()->with(['customer', 'customerObject.customer'])->orderBy('started_at')->get(),
        ]);
    }

    public function storeBreak(ShiftBreakPeriodRequest $request, WorkShift $workShift, ShiftBreakEditor $editor): RedirectResponse
    {
        $this->assertOwn($request, $workShift);
        $request->apply(fn ($start, $end) => $editor->add($workShift, $request->user(), $start, $end));

        return redirect()->route('driver.me.shift', $workShift)->with('success', __('me.break_added'));
    }

    public function extendBreak(ShiftBreakPeriodRequest $request, WorkShift $workShift, ShiftBreak $break, ShiftBreakEditor $editor): RedirectResponse
    {
        $this->assertOwn($request, $workShift);
        abort_unless($break->work_shift_id === $workShift->id, 404);
        $request->apply(fn ($start, $end) => $editor->extend($break, $request->user(), $start, $end), $break);

        return redirect()->route('driver.me.shift', $workShift)->with('success', __('me.break_extended'));
    }

    private function assertOwn(Request $request, WorkShift $workShift): void
    {
        abort_unless($workShift->user_id === $request->user()->id, 404);
    }
}
