<?php

namespace App\Http\Controllers\Driver;

use App\Exceptions\JobLifecycleException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

trait RejectsQueuedActions
{
    /**
     * Ein aus der Offline-Warteschlange nachgesendeter Aufruf (client_occurred_at)
     * bekommt 422 statt Redirect: Axios folgte dem 302, der Eintrag galt als
     * synchronisiert, und ein abgelehnter Start verschwand ohne Spur. So bleibt
     * er als fehlgeschlagen stehen und der Fahrer sieht ihn.
     */
    private function rejected(Request $request, JobLifecycleException $e): Response
    {
        return $request->has('client_occurred_at')
            ? response($e->getMessage(), 422)
            : redirect()->back()->with('error', $e->getMessage());
    }
}
