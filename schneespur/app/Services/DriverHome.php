<?php

namespace App\Services;

use App\Models\Job;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\LocalDay;
use App\Support\WorkTime;
use Illuminate\Support\Collection;

/** Was die Fahreransicht persönlich macht: zuletzt angefahrene Kunden, Tagesabschluss, Wetter. */
class DriverHome
{
    public const RECENT_CUSTOMERS = 3;

    private const RECENT_DAYS = 14;

    public function __construct(private readonly ForecastService $forecast) {}

    /** @return Collection<int, int> Kunden der letzten Einsätze, der jüngste zuerst */
    public function recentCustomerIds(User $driver): Collection
    {
        return Job::where('user_id', $driver->id)
            ->where('started_at', '>=', now()->subDays(self::RECENT_DAYS))
            ->groupBy('customer_id')
            ->orderByRaw('MAX(started_at) DESC')
            ->limit(self::RECENT_CUSTOMERS)
            ->pluck('customer_id');
    }

    /** @return array{ended_at: string, text: string}|null nur, wenn heute eine Schicht zu Ende ging */
    public function dayClosing(User $driver): ?array
    {
        $today = LocalDay::startUtc(LocalDay::today());
        $last = WorkShift::where('user_id', $driver->id)->where('ended_at', '>=', $today)->latest('ended_at')->first();

        if ($last === null) {
            return null;
        }

        // Wer über Mitternacht fährt, bekommt die ganze Schicht, nicht nur den Teil nach 0 Uhr.
        $from = $last->started_at->lt($today) ? $last->started_at : $today;
        $jobs = Job::where('user_id', $driver->id)->where('started_at', '>=', $from)->count();

        return [
            'ended_at' => $last->ended_at->toIso8601String(),
            'text' => trans_choice('driver.day_closing', $jobs, [
                'time' => format_duration(WorkTime::totals(WorkTime::forDriver($driver->id, $from, null))['work_seconds']),
            ]),
        ];
    }

    public function weather(): ?string
    {
        $weather = $this->forecast->cached();

        return $weather === null ? null : format_temperature($weather['temperature']).', '.$weather['label'];
    }
}
