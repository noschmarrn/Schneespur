<?php

namespace App\Http\Controllers\Api;

use App\Events\GpsPointReceived;
use App\Http\Controllers\Controller;
use App\Models\GpsPoint;
use App\Models\Job;
use App\Services\JobLifecycleService;
use App\Services\PendingGpsPoints;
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

        $point = [
            'timestamp' => (int) $validated['tst'],
            'lat' => $validated['lat'],
            'lon' => $validated['lon'],
            'altitude' => $validated['alt'] ?? null,
            // -1 heißt „unbekannt“ und paßt nicht in die Spalte; der Standort soll trotzdem ankommen.
            'battery' => $batt !== null && $batt >= 0 && $batt <= 100 ? $batt : null,
            'velocity' => $validated['vel'] ?? null,
            'accuracy' => $validated['acc'] ?? null,
        ];

        $pending = app(PendingGpsPoints::class);

        // Beginn oder Ende können in diesem Moment nachgereicht werden. Dann liegt der Punkt im Zwischenspeicher
        // und wird neu zugeordnet; hat ihn inzwischen ein Einsatz übernommen, gibt release() ihn nicht mehr her.
        $reassign = function () use ($lifecycle, $pending, $request, $point): ?Job {
            $job = $lifecycle->findJobAt($request->user(), $point['timestamp'], $lifecycle->findActiveJob($request->user()));

            return $job !== null && $pending->release($request->user(), $point['timestamp']) ? $job : null;
        };

        if ($job === null) {
            $sentAt = $request->input('created_at');
            $job = $pending->hold($request->user(), $point, is_numeric($sentAt) ? (int) $sentAt : null) ? $reassign() : null;
        }

        while ($job !== null) {
            // OwnTracks sendet ohne Bestätigung erneut: derselbe Punkt bleibt eine Zeile.
            GpsPoint::firstOrCreate(
                ['job_id' => $job->id, 'timestamp' => $point['timestamp']],
                ['user_id' => $request->user()->id] + $point,
            );

            $job = $job->ended_at === null && $pending->endedBefore($job, $point['timestamp']) ? $reassign() : null;
        }

        return response()->json([], 200);
    }
}
