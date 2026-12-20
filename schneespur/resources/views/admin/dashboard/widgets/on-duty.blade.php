@push('head')
    <meta http-equiv="refresh" content="60">
@endpush

@php
    $shifts = $widget['data']['shifts'];
    // Das Datum steht nur dabei, wenn es nicht heute ist.
    $since = fn ($moment) => format_date($moment) === format_date(now()) ? format_time($moment) : format_datetime($moment);
@endphp
<div class="mb-8">
    <h3 class="text-lg font-semibold text-gray-900 mb-4">{{ __('dashboard.on_duty') }}</h3>

    <div class="bg-white overflow-hidden shadow-sm rounded-lg">
        @if ($shifts->isEmpty())
            <p class="p-4 text-sm text-gray-500">{{ __('dashboard.on_duty_none') }}</p>
        @else
            <ul class="divide-y divide-gray-200">
                @foreach ($shifts as $shift)
                    @php
                        $job = $shift->jobs->first();
                        $break = $shift->breaks->first();
                    @endphp
                    <li>
                        <a href="{{ route('admin.workshifts.show', $shift) }}" class="flex flex-col gap-1 px-4 py-3 text-sm hover:bg-gray-50 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
                            <span>
                                <span class="font-medium text-gray-900">{{ $shift->user?->displayName() ?? '—' }}</span>
                                <span class="text-gray-500">{{ __('dashboard.on_duty_since', ['time' => $since($shift->started_at)]) }}</span>
                                @if ($shift->started_at->lt(now()->subHours(16)))
                                    <span class="block font-medium text-yellow-700">{{ __('dashboard.on_duty_forgotten') }}</span>
                                @endif
                            </span>
                            <span class="text-gray-700 sm:text-right">
                                @if ($job)
                                    {{ __('dashboard.on_duty_job', ['place' => collect([$job->customer?->name, $job->customerObject?->name])->filter()->unique()->implode(', ') ?: '—', 'time' => $since($job->started_at)]) }}
                                @elseif ($break)
                                    {{ __('dashboard.on_duty_break', ['time' => $since($break->started_at)]) }}
                                @else
                                    {{ __('dashboard.on_duty_idle') }}
                                @endif
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>
