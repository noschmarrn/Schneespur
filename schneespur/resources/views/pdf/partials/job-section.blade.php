{{-- Per-job section for PDF reports. Expects $job (with relations loaded) and $svgTrack. --}}

{{-- Customer Info --}}
@php
    $pdfCustomer = $job->customerObject?->customer ?? $job->customer;
    $pdfObject = $job->customerObject;
    $addrSource = $pdfObject ?? $pdfCustomer;
@endphp
<div class="section">
    <div class="section-title">{{ __('job.pdf_section_customer') }}</div>
    <table class="info-grid">
        <tr>
            <td class="label">{{ __('job.detail_customer') }}</td>
            <td class="value">{{ $pdfCustomer?->name ?? '–' }}</td>
        </tr>
        @if ($pdfObject)
            <tr>
                <td class="label">{{ __('job.detail_object') }}</td>
                <td class="value">{{ $pdfObject->name }}</td>
            </tr>
        @endif
        @if ($addrSource?->street || $addrSource?->zip || $addrSource?->city)
            <tr>
                <td class="label">{{ __('job.pdf_address') }}</td>
                <td class="value">
                    @foreach (format_address_lines($addrSource) as $line)
                        {{ $line }}@if(! $loop->last)<br>@endif
                    @endforeach
                </td>
            </tr>
        @endif
        @if ($addrSource?->contact_name)
            <tr>
                <td class="label">{{ __('job.pdf_contact') }}</td>
                <td class="value">{{ $addrSource->contact_name }}</td>
            </tr>
        @endif
    </table>
</div>

{{-- Job Details --}}
<div class="section">
    <div class="section-title">{{ __('job.pdf_section_job') }}</div>
    <table class="info-grid">
        <tr>
            <td class="label">{{ __('job.detail_type') }}</td>
            <td class="value">
                {{ $job->type->label() }}
                @if ($job->is_manual)
                    <span class="badge">{{ __('job.detail_manual_badge') }}</span>
                @endif
            </td>
        </tr>
        @if ($job->user)
        <tr>
            <td class="label">{{ __('job.detail_driver') }}</td>
            <td class="value">{{ $job->user->displayName() }}</td>
        </tr>
        @endif
        @if ($job->vehicle)
            <tr>
                <td class="label">{{ __('job.detail_vehicle') }}</td>
                <td class="value">{{ $job->vehicle->displayLabel() }}</td>
            </tr>
        @endif
        <tr>
            <td class="label">{{ __('job.detail_started_at') }}</td>
            <td class="value">{{ format_datetime($job->started_at) }}</td>
        </tr>
        <tr>
            <td class="label">{{ __('job.detail_ended_at') }}</td>
            <td class="value">
                @if ($job->ended_at)
                    {{ format_datetime($job->ended_at) }}
                    ({{ $job->durationFormatted() }})
                @else
                    {{ __('job.status_active') }}
                @endif
            </td>
        </tr>
        @if ($job->travelSummary())
            <tr>
                <td class="label">{{ __('job.detail_travel') }}</td>
                <td class="value">{{ $job->travelSummary() }}</td>
            </tr>
        @endif
    </table>
</div>

@pdfExtensionSlot('schneespur.pdf.job.after_details', [], $job)

{{-- Notes --}}
@if ($job->notes)
    <div class="section">
        <div class="section-title">{{ __('job.detail_notes') }}</div>
        <div class="notes-box">{!! nl2br(e($job->notes)) !!}</div>
    </div>
@endif

{{-- Weather --}}
@if ($job->weatherSnapshots->where('fetched_at', '!=', null)->isNotEmpty())
    <div class="section">
        <div class="section-title">{{ __('job.detail_weather') }}</div>
        <table class="weather-table">
            <thead>
                <tr>
                    <th>{{ __('weather.col_moment') }}</th>
                    <th>{{ __('weather.col_temperature') }}</th>
                    <th>{{ __('weather.col_precipitation') }}</th>
                    <th>{{ __('weather.col_snow_depth') }}</th>
                    <th>{{ __('weather.col_weather') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($job->weatherSnapshots->whereNotNull('fetched_at') as $snapshot)
                    <tr>
                        <td>{{ $snapshot->moment->label() }}</td>
                        <td>{{ format_temperature($snapshot->temperature) }}</td>
                        <td>{{ format_precipitation((float) $snapshot->precipitation) }}</td>
                        <td>{{ format_snow_depth($snapshot->snow_depth) }}</td>
                        <td>{{ $snapshot->weatherLabel() }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

@pdfExtensionSlot('schneespur.pdf.job.after_weather', [], $job)

{{-- GPS Track --}}
@if ($job->gpsPoints->isNotEmpty() && $svgTrack)
    <div class="section">
        <div class="section-title">{{ __('job.detail_gps_track') }} ({{ $job->gpsPoints->count() }} {{ __('job.pdf_points') }})</div>
        <div class="gps-track">{!! $svgTrack !!}</div>

        @if (isset($gpsTableData) && $gpsTableData['points']->isNotEmpty())
            @if ($gpsTableData['sampled'])
                <p style="font-size: 8pt; color: #64748b; margin: 4px 0;">
                    {{ __('job.pdf_gps_sampled', ['shown' => $gpsTableData['points']->count(), 'total' => $gpsTableData['total']]) }}
                </p>
            @endif
            <table class="weather-table" style="margin-top: 4px;">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>{{ __('job.pdf_time') }}</th>
                        <th>{{ __('job.pdf_lat') }}</th>
                        <th>{{ __('job.pdf_lon') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($gpsTableData['points'] as $idx => $point)
                        <tr>
                            <td>{{ $idx + 1 }}</td>
                            <td>{{ format_time(\Carbon\Carbon::createFromTimestamp($point->timestamp), true) }}</td>
                            <td>{{ number_format($point->lat, 5) }}</td>
                            <td>{{ number_format($point->lon, 5) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
@endif

{{-- Photos --}}
@if ($job->jobPhotos->isNotEmpty())
    <div class="section">
        <div class="section-title">{{ __('job.detail_photos') }} ({{ $job->jobPhotos->count() }})</div>
        <table class="photo-grid">
            @foreach ($job->jobPhotos->chunk(2) as $row)
                <tr>
                    @foreach ($row as $photo)
                        <td>
                            @php
                                $photoPath = $photo->annotated_path ?? $photo->file_path;
                                $photoContents = app(\App\Services\Storage\StorageBackendRegistry::class)->retrieveWithFallback($photoPath);
                            @endphp
                            @if ($photoContents)
                                @php
                                    $finfo = new \finfo(FILEINFO_MIME_TYPE);
                                    $photoMime = $finfo->buffer($photoContents) ?: 'image/jpeg';
                                @endphp
                                <img src="data:{{ $photoMime }};base64,{{ base64_encode($photoContents) }}" alt="{{ $photo->caption ?? '' }}">
                            @endif
                            @if ($photo->caption)
                                <div class="photo-caption">{{ $photo->caption }}</div>
                            @endif
                            @if ($photo->taken_at)
                                <div class="photo-caption">{{ format_time($photo->taken_at) }}</div>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    </div>
@endif

@pdfExtensionSlot('schneespur.pdf.job.end', [], $job)
