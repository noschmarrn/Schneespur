<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\LoginRequest;
use App\Services\SchneespurUpdater;
use App\Support\PendingSchemaUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Schlanke Seite ohne App-Layout und ohne Settings: sie muß auch gegen das
 * alte Schema funktionieren. Bewußt kein UserLoggedIn-Event (Listener
 * könnten in neue Spalten schreiben).
 */
class SchemaUpdateController extends Controller
{
    public function show(Request $request, PendingSchemaUpdate $pending)
    {
        if (! $pending->needsUpdate()) {
            return redirect()->route('dashboard');
        }

        return view('schema-update', ['isAdmin' => (bool) $request->user()?->isAdmin()]);
    }

    public function login(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        if (! Auth::user()->isAdmin()) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('schema-update.show')->withErrors(['email' => __('update.schema_not_admin')]);
        }

        $request->session()->regenerate();

        return redirect()->route('schema-update.show');
    }

    public function run(Request $request, SchneespurUpdater $updater, PendingSchemaUpdate $pending): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        try {
            $version = $updater->completeManualUpdate();
        } catch (\Throwable $e) {
            return redirect()->route('schema-update.show')
                ->with('error', __('update.schema_failed', ['error' => $e->getMessage()]));
        }

        $pending->markChecked();

        return redirect()->route('admin.dashboard')->with('success', __('update.schema_done', ['version' => $version]));
    }
}
