{{-- $shift, $row aus WorkTime --}}
<div class="mt-6 bg-white shadow-sm rounded-lg overflow-hidden">
    <div class="px-6 py-4 border-b border-gray-200">
        <h3 class="text-base font-semibold text-gray-900">{{ __('me.breaks') }}</h3>
    </div>
    <ul class="divide-y divide-gray-200 px-6">
        @forelse ($shift->breaks as $break)
            @php
                $period = $break->ended_at ? format_time_range($break->started_at, $break->ended_at) : format_time($break->started_at).'– '.__($row->running ? 'me.running' : 'me.no_end');
                $mine = (string) old('form') === (string) $break->id;
                $fields = $break->ended_at ? [
                    'started_at' => ['start', __('me.break_start')],
                    'ended_at' => ['end', __('me.break_end')],
                ] : [];
                $value = fn (string $field) => $mine && is_string(old($field)) ? old($field) : \App\Http\Requests\ShiftBreakPeriodRequest::inputValue($break->$field);
            @endphp
            <li class="py-3 text-sm text-gray-900">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span class="tabular-nums">{{ $period }}</span>
                    @if ($row->isPaidBreak($break))
                        <span class="inline-flex items-center rounded-full bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700 ring-1 ring-inset ring-green-600/20">{{ __('me.break_paid') }}</span>
                    @endif
                    @if (! $row->running && Gate::allows('workshifts.edit'))
                        <button type="button" x-data x-on:click="$dispatch('open-modal', 'delete-break-{{ $break->id }}')" class="ml-auto py-2 text-red-600 hover:text-red-900">{{ __('workshift.break_delete') }}</button>
                        <x-confirm-dialog :name="'delete-break-'.$break->id" :title="__('workshift.break_delete_title')" :message="__('workshift.break_delete_body', ['period' => $period])">
                            <x-slot name="action">
                                <form method="POST" action="{{ route('admin.workshifts.breaks.destroy', [$shift, $break]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <x-danger-button>{{ __('workshift.break_delete') }}</x-danger-button>
                                </form>
                            </x-slot>
                        </x-confirm-dialog>
                    @endif
                </div>
                @if ($fields && ! $row->running && Gate::allows('workshifts.edit'))
                    <details {{ $mine ? 'open' : '' }}>
                        <summary class="cursor-pointer py-2 text-indigo-600 hover:text-indigo-900">{{ __('workshift.break_shorten') }}</summary>
                        <form method="POST" action="{{ route('admin.workshifts.breaks.shorten', [$shift, $break]) }}" class="max-w-xl space-y-3 pb-2"
                              x-data="{ start: @js($value('started_at')), end: @js($value('ended_at')), stored: @js([$break->started_at->toIso8601ZuluString(), $break->ended_at->toIso8601ZuluString()]) }">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="form" value="{{ $break->id }}">
                            <p class="text-gray-600">{{ __('workshift.break_shorten_hint') }}</p>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                @foreach ($fields as $field => [$model, $label])
                                    <div>
                                        <label for="{{ $field }}_{{ $break->id }}" class="block font-medium text-gray-700">{{ $label }}</label>
                                        <input id="{{ $field }}_{{ $break->id }}" name="{{ $field }}" type="datetime-local" required value="{{ $value($field) }}" x-model="{{ $model }}"
                                               class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                                        @if ($mine)
                                            <x-input-error :messages="$errors->get($field)" class="mt-2" />
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                            <p class="text-gray-600" aria-live="polite">{{ __('me.preview') }}:
                                <strong class="text-gray-900" x-text="window.schneespurBreakPreview(start, end, stored) || '–'">–</strong></p>
                            <x-primary-button>{{ __('workshift.break_shorten_save') }}</x-primary-button>
                        </form>
                    </details>
                @endif
            </li>
        @empty
            <li class="py-4 text-sm text-gray-500">{{ __('me.no_breaks') }}</li>
        @endforelse
    </ul>
    @if ($row->running && Gate::allows('workshifts.edit'))
        <p class="px-6 pb-4 text-sm text-gray-500">{{ __('workshift.breaks_running_note') }}</p>
    @endif
    <div class="border-t border-gray-200 px-6 py-4">
        <h4 class="text-sm font-medium text-gray-900">{{ __('workshift.log_heading') }}</h4>
        <x-shift-break-log :shift="$shift" class="mt-2 text-gray-700" />
    </div>
</div>
