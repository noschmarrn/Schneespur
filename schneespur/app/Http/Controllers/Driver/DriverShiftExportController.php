<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Services\ShiftExportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DriverShiftExportController extends Controller
{
    public function __invoke(Request $request, ShiftExportService $export): Response
    {
        $format = $request->query('format');
        abort_unless(in_array($format, ['pdf', 'csv'], true), 404);

        // Immer der angemeldete Fahrer, nie eine ID aus der Anfrage.
        $driver = $request->user();
        [$from, $to] = DriverProfileController::period($request);

        return $export->download($format, [$driver->id], $driver, $from, $to);
    }
}
