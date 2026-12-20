@php
    use App\Models\Setting;
    use App\Services\ShiftExportService;

    $companyName = Setting::get('company_name', config('app.name'));
    $logoPath = Setting::get('company_logo_path');
    $logoAbsPath = $logoPath ? storage_path('app/public/' . $logoPath) : null;
    $period = match (true) {
        $from && $to => format_date($from).' – '.format_date($to),
        (bool) $from => __('export.shift_period_from', ['date' => format_date($from)]),
        (bool) $to => __('export.shift_period_to', ['date' => format_date($to)]),
        default => __('export.shift_period_all'),
    };
    $breakMinutes = fn (int $total, int $deducted) => __('export.shift_minutes', ['count' => ShiftExportService::minutes($total)])
        .($total === $deducted ? '' : ', '.__('me.breaks_deducted').' '.__('export.shift_minutes', ['count' => ShiftExportService::minutes($deducted)]));
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 15mm 15mm 18mm 15mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #1e293b; line-height: 1.4; }

        .header { border-bottom: 2px solid #4f46e5; padding-bottom: 10px; margin-bottom: 14px; }
        .header-table { width: 100%; table-layout: fixed; }
        .header-table td { vertical-align: middle; word-wrap: break-word; }
        .header-logo { max-height: 50px; max-width: 110px; }
        .header h1 { font-size: 16pt; color: #4f46e5; margin: 0 0 4px 0; }
        .header .subtitle { font-size: 9pt; color: #64748b; }
        .header .company { font-size: 9pt; color: #64748b; }

        .shifts { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .shifts th { background: #f1f5f9; text-align: left; padding: 5px 6px; font-weight: bold; color: #475569; border-bottom: 1px solid #e2e8f0; }
        .shifts td { padding: 5px 6px; vertical-align: top; border-bottom: 1px solid #e2e8f0; word-wrap: break-word; }
        .shifts .num { text-align: right; }
        .shifts .total td { font-weight: bold; border-top: 2px solid #475569; border-bottom: none; }
        .muted { color: #64748b; }
        .log { margin: 3px 0 0 0; padding: 0; list-style: none; font-size: 7pt; color: #64748b; }
        .rounding { font-size: 7pt; color: #64748b; margin-top: 8px; }
    </style>
</head>
<body>
    <div class="header">
        <table class="header-table">
            <tr>
                @if ($logoAbsPath && file_exists($logoAbsPath))
                    <td style="width: 120px;"><img src="{{ $logoAbsPath }}" class="header-logo" alt=""></td>
                @endif
                <td>
                    <h1>{{ __('export.shift_title') }}</h1>
                    <div class="subtitle">{{ $driver->displayName() }}</div>
                    <div class="subtitle">{{ $period }}</div>
                </td>
                @if ($companyName)
                    <td style="text-align: right;">
                        <div class="company" style="font-size: 10pt; font-weight: bold; color: #1e293b;">{{ $companyName }}</div>
                        @foreach (array_filter([
                            ...format_address_lines([
                                'street' => Setting::get('company_street', ''),
                                'zip' => Setting::get('company_zip', ''),
                                'city' => Setting::get('company_city', ''),
                                'state' => Setting::get('company_state', ''),
                            ]),
                            Setting::get('company_phone', ''),
                            Setting::get('company_email', ''),
                        ]) as $line)
                            <div class="company">{{ $line }}</div>
                        @endforeach
                    </td>
                @endif
            </tr>
        </table>
    </div>

    @if (! $rows)
        <p>{{ __('me.no_shifts') }}</p>
    @else
        {{-- dompdf braucht für eine einzige lange Tabelle quadratisch viel Zeit und Speicher. --}}
        @foreach (array_chunk($rows, 50) as $chunk)
        <table class="shifts">
            <thead>
                <tr>
                    <th style="width: 9%;">{{ __('export.csv_col_date') }}</th>
                    <th style="width: 15%;">{{ __('export.csv_col_driver') }}</th>
                    <th style="width: 8%;">{{ __('export.csv_col_start') }}</th>
                    <th style="width: 9%;">{{ __('export.csv_col_end') }}</th>
                    <th style="width: 34%;">{{ __('me.breaks') }}</th>
                    <th style="width: 10%;" class="num">{{ __('me.work_time') }} (h:mm)</th>
                    <th style="width: 15%;">{{ __('export.shift_col_note') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($chunk as $row)
                    {{-- dompdf teilt keine Zeile auf zwei Seiten auf: viele Vermerke laufen in Folgezeilen weiter. --}}
                    @php($log = $row->shift->breakChanges->chunk(5)->all())
                    <tr>
                        <td>{{ format_date($row->shift->started_at) }}</td>
                        <td>{{ $driver->displayName() }}</td>
                        <td>{{ format_time($row->shift->started_at) }}</td>
                        <td>{{ ShiftExportService::end($row) }}</td>
                        <td>
                            @if ($row->shift->breaks->isEmpty())
                                –
                            @else
                                {{ ShiftExportService::breaks($row, '–') }}
                                @unless ($row->running)
                                    <span class="muted">· {{ $breakMinutes($row->breakSeconds, $row->deductedSeconds) }}</span>
                                @endunless
                            @endif
                            @if ($log)
                                <x-shift-break-log :shift="$row->shift" :changes="$log[0]" class="log" />
                            @endif
                        </td>
                        <td class="num">{{ $row->running ? '–' : format_hours($row->workSeconds) }}</td>
                        <td>{{ ShiftExportService::note($row) }}</td>
                    </tr>
                    @foreach (array_slice($log, 1) as $changes)
                        <tr>
                            <td>{{ format_date($row->shift->started_at) }}</td>
                            <td colspan="3"></td>
                            <td><x-shift-break-log :shift="$row->shift" :changes="$changes" class="log" /></td>
                            <td colspan="2"></td>
                        </tr>
                    @endforeach
                @endforeach
                @if ($loop->last)
                <tr class="total">
                    <td colspan="4">{{ __('export.shift_total') }}</td>
                    <td>{{ $breakMinutes($totals['break_seconds'], $totals['deducted_seconds']) }}</td>
                    <td class="num">{{ format_hours($totals['work_seconds']) }}</td>
                    <td></td>
                </tr>
                @endif
            </tbody>
        </table>
        @endforeach
        <p class="rounding">{{ __('export.shift_rounding_note') }}</p>
    @endif
</body>
</html>
