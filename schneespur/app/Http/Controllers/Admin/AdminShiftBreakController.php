<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ShiftBreakException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ShiftBreakPeriodRequest;
use App\Models\ShiftBreak;
use App\Models\WorkShift;
use App\Services\ShiftBreakEditor;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Gate;

/** Der Betrieb kürzt und löscht nur: Pausenzeit hinzufügen kann allein der Fahrer. */
class AdminShiftBreakController extends Controller implements HasMiddleware
{
    /** Als Middleware, damit 403 und 404 vor der Prüfung der Eingaben kommen. */
    public static function middleware(): array
    {
        return [function (Request $request, Closure $next) {
            Gate::authorize('workshifts.edit');
            abort_unless($request->route('break')->work_shift_id === $request->route('workShift')->id, 404);

            return $next($request);
        }];
    }

    public function shorten(ShiftBreakPeriodRequest $request, WorkShift $workShift, ShiftBreak $break, ShiftBreakEditor $editor): RedirectResponse
    {
        $request->apply($workShift, fn ($start, $end) => $editor->shorten($break, $request->user(), $start, $end), $break);

        return redirect()->route('admin.workshifts.show', $workShift)->with('success', __('workshift.break_shortened'));
    }

    public function destroy(Request $request, WorkShift $workShift, ShiftBreak $break, ShiftBreakEditor $editor): RedirectResponse
    {
        $response = redirect()->route('admin.workshifts.show', $workShift);

        try {
            $editor->delete($break, $request->user());
        } catch (ShiftBreakException $e) {
            return $response->with('error', $e->getMessage());
        }

        return $response->with('success', __('workshift.break_deleted'));
    }
}
