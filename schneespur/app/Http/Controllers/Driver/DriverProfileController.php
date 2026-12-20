<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Services\Format\Formatter;
use App\Support\LocalDay;
use App\Support\WorkTime;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class DriverProfileController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();

        $from = $request->query('from');
        $to = $request->query('to');
        if (! $request->hasAny(['from', 'to'])) {
            $today = Carbon::now(LocalDay::zone());
            $from = $today->copy()->startOfWeek(app(Formatter::class)->weekStartsOnCarbon())->format('Y-m-d');
            $to = $today->format('Y-m-d');
        }
        [$fromUtc, $toUtc] = LocalDay::range(is_string($from) ? $from : null, is_string($to) ? $to : null);

        $rows = WorkTime::forDriver($user->id, $fromUtc, $toUtc);
        $confirmation = $user->latestDsgvoConfirmation();

        return view('driver.me.index', [
            'user' => $user,
            'from' => $fromUtc ? $from : '',
            'to' => $toUtc ? $to : '',
            'rows' => array_reverse($rows),
            'totals' => WorkTime::totals($rows),
            'confirmation' => $confirmation,
            // Wie im Onboarding: gespeichert ist der Text mit Platzhaltern für die Betriebsdaten.
            'privacyHtml' => $confirmation
                ? markdown_safe(dsgvo_apply_company_placeholders($confirmation->notice_text_snapshot))
                : null,
        ]);
    }
}
