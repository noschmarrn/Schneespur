<?php

namespace App\Http\Middleware;

use App\Support\PendingSchemaUpdate;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nach einem manuellen Datei-Upload (FTP) können Migrationen offen sein.
 * Solange das so ist, läuft die App nicht gegen das alte Schema, sondern
 * leitet auf /schema-update um (API: 503).
 */
class RedirectToSchemaUpdate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! file_exists(storage_path('app/installed.lock')) || $request->is('schema-update', 'schema-update/*')) {
            return $next($request);
        }

        // Knopf-Update läuft: Stufe 2 (finalize) migriert selbst, der Wartungsmodus schützt alle anderen.
        // Fallback-Pfad nötig, weil dieser Request noch mit der alten gecachten Config läuft (StaleCompiledCache greift erst danach).
        if (file_exists(config('schneespur_update.pending_path') ?: storage_path('app/schneespur_update_pending.json'))) {
            return $next($request);
        }

        try {
            $pending = app(PendingSchemaUpdate::class)->needsUpdate();
        } catch (\Throwable $e) {
            // DB nicht erreichbar o. ä.: nicht unser Problem, Request unverändert durchlassen.
            Log::warning('Schema-Prüfung fehlgeschlagen: '.$e->getMessage());

            return $next($request);
        }

        if (! $pending) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => __('update.schema_pending')], 503);
        }

        return redirect()->route('schema-update.show');
    }
}
