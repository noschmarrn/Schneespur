<?php

namespace App\Http\Controllers\Api;

use App\Events\GpsPointReceived;
use App\Http\Controllers\Controller;
use App\Models\GpsPoint;
use App\Services\JobLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class OwnTracksController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        if ($request->input('_type') !== 'location') {
            return response()->json([], 200);
        }

        $validated = $request->validate([
            'lat' => 'required|numeric',
            'lon' => 'required|numeric',
            'tst' => 'required|integer',
            'alt' => 'nullable|numeric',
            'batt' => 'nullable|integer',
            'vel' => 'nullable|integer',
            'acc' => 'nullable|integer',
        ]);

        // Akkustand für die Fahreransicht merken, auch ohne aktiven Einsatz. Ohne `batt` bleibt der alte Wert;
        // iOS sendet -1 für „unbekannt“, daher nur 0–100 (bewußt kein Validator, der würde den ganzen Ping ablehnen).
        $batt = $validated['batt'] ?? null;
        if ($batt !== null && $batt >= 0 && $batt <= 100) {
            $key = 'driver_battery:'.$request->user()->id;
            $at = min((int) $validated['tst'], time());
            // Nachgelieferte, ältere Pings dürfen einen neueren Wert nicht überschreiben.
            if ($at >= (Cache::get($key)['at'] ?? 0)) {
                Cache::put($key, ['level' => (int) $batt, 'at' => $at], now()->addHour());
            }
        }

        $lifecycle = app(JobLifecycleService::class);
        $activeJob = $lifecycle->findActiveJob($request->user());

        // Notify modules (e.g. geofencing) of every ping, including idle ones
        // where no job is active yet — this is the only point at which a module
        // can observe driver position before a job exists.
        GpsPointReceived::dispatch(
            $request->user(),
            (float) $validated['lat'],
            (float) $validated['lon'],
            (int) $validated['tst'],
            isset($validated['acc']) ? (int) $validated['acc'] : null,
            $activeJob,
        );

        $job = $lifecycle->findJobAt($request->user(), (int) $validated['tst'], $activeJob);

        if ($job === null) {
            return response()->json([], 200);
        }

        // OwnTracks sendet ohne Bestätigung erneut: derselbe Punkt bleibt eine Zeile.
        GpsPoint::firstOrCreate(['job_id' => $job->id, 'timestamp' => (int) $validated['tst']], [
            'user_id' => $request->user()->id,
            'lat' => $validated['lat'],
            'lon' => $validated['lon'],
            'altitude' => $validated['alt'] ?? null,
            'battery' => $validated['batt'] ?? null,
            'velocity' => $validated['vel'] ?? null,
            'accuracy' => $validated['acc'] ?? null,
        ]);

        return response()->json([], 200);
    }
}
