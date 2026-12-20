<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Job;
use App\Services\SeasonService;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PortalDashboardController extends Controller
{
    public function __invoke(SeasonService $seasonService): View
    {
        $customer = auth('customer')->user();
        $season = $seasonService->currentOrLastSeason();

        $totalJobs = Job::where('customer_id', $customer->id)
            ->whereNotNull('ended_at')
            ->where('started_at', '>=', \App\Support\LocalDay::startUtc($season->start))->where('started_at', '<', \App\Support\LocalDay::endExclusiveUtc($season->end))
            ->count();

        $isSqlite = DB::getDriverName() === 'sqlite';
        $durationExpr = $isSqlite
            ? "ROUND(SUM((JULIANDAY(COALESCE(ended_at, started_at)) - JULIANDAY(started_at)) * 86400))"
            : "SUM(TIMESTAMPDIFF(SECOND, started_at, COALESCE(ended_at, started_at)))";

        $totalSeconds = (int) Job::selectRaw("{$durationExpr} as total_seconds")
            ->where('customer_id', $customer->id)
            ->whereNotNull('ended_at')
            ->where('started_at', '>=', \App\Support\LocalDay::startUtc($season->start))->where('started_at', '<', \App\Support\LocalDay::endExclusiveUtc($season->end))
            ->value('total_seconds');

        $totalHours = format_duration($totalSeconds);

        $lastJob = Job::where('customer_id', $customer->id)
            ->whereNotNull('ended_at')
            ->latest('started_at')
            ->first();

        $objects = $customer->objects()
            ->withMax(['serviceJobs as last_job_at' => fn ($q) => $q->whereNotNull('ended_at')], 'started_at')
            ->orderBy('name')
            ->get();

        return view('portal.home', compact('season', 'totalJobs', 'totalHours', 'lastJob', 'objects'));
    }
}
