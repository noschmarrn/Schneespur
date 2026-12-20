<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\ShiftExportService;
use App\Support\LocalDay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/** Export der Schichtliste mit deren Filter. */
class ShiftExportController extends Controller
{
    public function __invoke(Request $request, ShiftExportService $export): Response|RedirectResponse
    {
        Gate::authorize('workshifts.view');

        $format = $request->query('format');
        abort_unless(in_array($format, ['pdf', 'csv'], true), 404);

        $filter = array_filter($request->only(['user_id', 'started_after', 'started_before']), is_string(...));
        $from = $filter['started_after'] ?? null;
        $to = $filter['started_before'] ?? null;
        $driver = User::withAnonymized()->find($filter['user_id'] ?? null);

        if ($format === 'pdf' && ! $driver) {
            return redirect()->route('admin.workshifts.index', $filter)->with('error', __('export.shift_pdf_needs_driver'));
        }
        if ($format === 'pdf' && $export->tooLargeForPdf($driver, $from, $to)) {
            return redirect()->route('admin.workshifts.index', $filter)
                ->with('error', __('export.shift_pdf_too_large', ['max' => ShiftExportService::PDF_MAX_SHIFTS]));
        }

        [$fromUtc, $toUtc] = LocalDay::range($from, $to);
        $driverIds = User::withAnonymized()
            ->when($filter['user_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->whereIn('id', WorkShift::select('user_id')
                ->when($fromUtc, fn ($q) => $q->where('started_at', '>=', $fromUtc))
                ->when($toUtc, fn ($q) => $q->where('started_at', '<', $toUtc)))
            ->orderBy('name')->orderBy('id')
            ->pluck('id')->all();

        return $export->download($format, $driverIds, $driver, $from, $to);
    }
}
