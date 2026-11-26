<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Job;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\Format\Formatter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class DriverReportController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('reports.view');

        $drivers = User::withAnonymized()->drivers()->orderBy('name')->get();

        $from = $this->parseDate($request->input('from'), \App\Support\LocalDay::today()->startOfMonth());
        $to = $this->parseDate($request->input('to'), \App\Support\LocalDay::today());

        $selectedDriver = null;
        $jobs = null;
        $totalJobs = 0;
        $totalMinutes = 0;
        $customerCount = 0;
        $jobTypeBreakdown = collect();
        $shiftCount = 0;
        $totalShiftMinutes = 0;
        $avgShiftMinutes = 0;

        $driverId = $request->input('driver');

        if ($driverId) {
            $selectedDriver = User::withAnonymized()->find($driverId);

            if ($selectedDriver) {
                $jobs = Job::with(['customer', 'customerObject.customer'])
                    ->where('user_id', $driverId)
                    ->where('started_at', '>=', \App\Support\LocalDay::startUtc($from))
                    ->where('started_at', '<', \App\Support\LocalDay::endExclusiveUtc($to))
                    ->orderBy('started_at')
                    ->get();

                $totalJobs = $jobs->count();
                $totalMinutes = $jobs->sum(fn ($job) => $job->started_at->diffInMinutes($job->ended_at ?? $job->started_at));
                $customerCount = $jobs->pluck('customer_id')->unique()->count();
                $jobTypeBreakdown = $jobs->groupBy(fn ($j) => $j->type->value)->map->count();

                $shifts = WorkShift::where('user_id', $driverId)
                    ->where('started_at', '>=', \App\Support\LocalDay::startUtc($from))
                    ->where('started_at', '<', \App\Support\LocalDay::endExclusiveUtc($to))
                    ->get();

                $shiftCount = $shifts->count();
                $totalShiftMinutes = $shifts->sum(fn ($s) => $s->started_at->diffInMinutes($s->ended_at ?? $s->started_at));
                $avgShiftMinutes = $shiftCount > 0 ? intdiv($totalShiftMinutes, $shiftCount) : 0;
            }
        }

        return view('admin.overview.driver-report', [
            'drivers' => $drivers,
            'selectedDriver' => $selectedDriver,
            'from' => $from,
            'to' => $to,
            'quickFilters' => $this->buildQuickFilters(),
            'jobs' => $jobs,
            'totalJobs' => $totalJobs,
            'totalMinutes' => $totalMinutes,
            'customerCount' => $customerCount,
            'jobTypeBreakdown' => $jobTypeBreakdown,
            'shiftCount' => $shiftCount,
            'totalShiftMinutes' => $totalShiftMinutes,
            'avgShiftMinutes' => $avgShiftMinutes,
        ]);
    }

    private function parseDate(?string $input, Carbon $default): Carbon
    {
        try {
            return $input ? Carbon::parse($input)->startOfDay() : $default;
        } catch (\Exception) {
            return $default;
        }
    }

    private function buildQuickFilters(): array
    {
        $now = \App\Support\LocalDay::today();
        // Die eingestellte Saison statt fest Nov–März (wie der Datums-Schnellfilter seit 1.3.0).
        $season = app(\App\Services\SeasonService::class)->currentOrLastSeason();
        $seasonFrom = $season->start;
        $seasonTo = $season->end;

        return [
            'week' => [
                // Carbons Zählung, nicht ISO: Carbon::SUNDAY ist 0. Der
                // Formatter rechnet das um — sonst zeigte ein US-Betrieb einen
                // sonntags beginnenden Kalender neben einem montags
                // beginnenden „This week"-Knopf.
                'from' => $now->copy()
                    ->startOfWeek(app(Formatter::class)->weekStartsOnCarbon())
                    ->format('Y-m-d'),
                'to' => $now->format('Y-m-d'),
            ],
            'month' => [
                'from' => $now->copy()->startOfMonth()->format('Y-m-d'),
                'to' => $now->format('Y-m-d'),
            ],
            '30days' => [
                'from' => $now->copy()->subDays(30)->format('Y-m-d'),
                'to' => $now->format('Y-m-d'),
            ],
            'season' => [
                'from' => $seasonFrom->format('Y-m-d'),
                'to' => $seasonTo->format('Y-m-d'),
            ],
        ];
    }
}
