<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Services\ShiftExportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DriverShiftExportController extends Controller
{
    public function __invoke(Request $request, ShiftExportService $export): Response|RedirectResponse
    {
        $format = $request->query('format');
        abort_unless(in_array($format, ['pdf', 'csv'], true), 404);

        // Immer der angemeldete Fahrer, nie eine ID aus der Anfrage.
        $driver = $request->user();
        [$from, $to] = DriverProfileController::period($request);

        if ($format === 'pdf' && $export->tooLargeForPdf($driver, $from, $to)) {
            // Leer statt weggelassen: ohne Angabe zeigte die Seite die laufende Woche.
            return redirect()->route('driver.me', ['from' => $from ?? '', 'to' => $to ?? ''])
                ->with('error', __('export.shift_pdf_too_large', ['max' => ShiftExportService::PDF_MAX_SHIFTS]));
        }

        return $export->download($format, [$driver->id], $driver, $from, $to);
    }
}
