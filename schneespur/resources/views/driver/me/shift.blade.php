<x-driver-layout>
    <div class="space-y-4">
        <a href="{{ route('driver.me') }}" class="inline-flex min-h-[44px] items-center text-sm text-blue-400 hover:text-blue-300">&larr; {{ __('me.back') }}</a>
        <section class="rounded-xl bg-gray-800 p-4 space-y-3">
            <h1 class="text-xl font-bold text-gray-100">{{ __('me.shift_title') }} {{ format_date($shift->started_at) }}</h1>
            @if ($row->running)
                <p class="text-gray-300">{{ format_time($shift->started_at) }}– <span class="font-medium text-green-400">{{ __('me.running') }}</span></p>
            @else
                <p class="text-gray-300">{{ format_time_range($shift->started_at, $shift->ended_at) }}</p>
                @if ($shift->is_manual)
                    <p class="text-sm text-gray-400">{{ __('me.manual') }}@if ($row->contained) · {{ __('me.contained') }}@endif</p>
                @endif
                <dl class="space-y-1">
                    <div class="flex justify-between text-gray-300"><dt>{{ __('me.shift_time') }}</dt><dd class="tabular-nums">{{ format_hours($row->shiftSeconds) }}</dd></div>
                    <div class="flex justify-between text-gray-300"><dt>{{ __('me.breaks_total') }}</dt><dd class="tabular-nums">{{ format_hours($row->breakSeconds) }}</dd></div>
                    @if ($row->deductedSeconds !== $row->breakSeconds)
                        <div class="flex justify-between text-sm text-gray-400"><dt>{{ __('me.breaks_deducted') }}</dt><dd class="tabular-nums">{{ format_hours($row->deductedSeconds) }}</dd></div>
                    @endif
                    <div class="flex justify-between text-lg font-semibold text-gray-100"><dt>{{ __('me.work_time') }}</dt><dd class="tabular-nums">{{ format_hours($row->workSeconds) }}</dd></div>
                </dl>
            @endif
        </section>

        <section class="rounded-xl bg-gray-800 p-4">
            <h2 class="text-lg font-semibold text-gray-100">{{ __('me.breaks') }}</h2>
            <ul class="divide-y divide-gray-700">
                @forelse ($shift->breaks as $break)
                    @php($label = $break->ended_at ? format_time_range($break->started_at, $break->ended_at) : format_time($break->started_at).'– '.__('me.running'))
                    <li class="py-2">
                        @if ($row->running || ! $break->ended_at)
                            <p class="flex min-h-[44px] items-center gap-2 text-gray-100">{{ $label }}</p>
                        @else
                            <details @if ((string) old('form') === (string) $break->id) open @endif>
                                <summary class="flex min-h-[48px] cursor-pointer items-center justify-between gap-3 text-gray-100">
                                    <span>{{ $label }}
                                        @if ($row->isPaidBreak($break))
                                            <span class="ml-1 rounded-full bg-green-900 px-2 py-0.5 text-xs font-medium text-green-300">{{ __('me.break_paid') }}</span>
                                        @endif
                                    </span>
                                    <span class="shrink-0 text-sm font-medium text-blue-400">{{ __('me.extend') }}</span>
                                </summary>
                                @include('driver.me.break-form', [
                                    'start' => \App\Http\Requests\ShiftBreakPeriodRequest::inputValue($break->started_at),
                                    'end' => \App\Http\Requests\ShiftBreakPeriodRequest::inputValue($break->ended_at),
                                ])
                            </details>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-sm text-gray-400">{{ __('me.no_breaks') }}</li>
                @endforelse
            </ul>
            @if ($row->running)
                <p class="mt-2 text-sm text-gray-400">{{ __('me.running_note') }}</p>
            @else
                {{-- Vorbelegt mit dem Schichtbeginn, aufgerundet: 06:00:30 läge als 06:00 vor der Schicht. --}}
                @php($begin = \App\Http\Requests\ShiftBreakPeriodRequest::inputValue($shift->started_at->copy()->ceilMinute()))
                <details class="border-t border-gray-600" @if (old('form') === 'add') open @endif>
                    <summary class="flex min-h-[48px] cursor-pointer items-center font-medium text-blue-400">+ {{ __('me.add') }}</summary>
                    @include('driver.me.break-form', ['break' => null, 'start' => $begin, 'end' => $begin])
                </details>
            @endif
        </section>

        <section class="rounded-xl bg-gray-800 p-4 space-y-3">
            <h2 class="text-lg font-semibold text-gray-100">{{ __('me.jobs') }}</h2>
            @forelse ($jobs as $job)
                <a href="{{ route('driver.jobs.show', $job) }}" class="block min-h-[48px] text-gray-100">
                    <span class="block font-medium">{{ $job->customerObject?->customer?->name ?? $job->customer?->name ?? '–' }}@if ($job->customerObject) <span class="font-normal text-gray-400">/ {{ $job->customerObject->name }}</span>@endif</span>
                    <span class="block text-sm text-gray-400">{{ $job->type->label() }} · {{ $job->ended_at ? format_time_range($job->started_at, $job->ended_at) : format_time($job->started_at).'–' }}</span>
                </a>
            @empty
                <p class="text-sm text-gray-400">{{ __('me.no_jobs') }}</p>
            @endforelse
        </section>

        <section class="rounded-xl bg-gray-800 p-4 space-y-3 text-gray-300">
            <h2 class="text-lg font-semibold text-gray-100">{{ __('workshift.log_heading') }}</h2>
            <x-shift-break-log :shift="$shift" />
        </section>
    </div>
</x-driver-layout>
