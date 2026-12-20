{{-- $shift, $break (null = nachtragen), $start, $end als datetime-local-Werte --}}
@php
    $form = $break?->id ?? 'add';
    $mine = (string) old('form') === (string) $form;
    $value = fn (string $field, string $default) => $mine && is_string(old($field)) ? old($field) : $default;
    $stored = $break ? [$break->started_at->toIso8601ZuluString(), $break->ended_at->toIso8601ZuluString()] : [];
@endphp
<form method="POST"
      action="{{ $break ? route('driver.me.breaks.extend', [$shift, $break]) : route('driver.me.breaks.store', $shift) }}"
      x-data="{ start: @js($value('started_at', $start)), end: @js($value('ended_at', $end)), stored: @js($stored) }"
      class="space-y-3 pt-2">
    @csrf
    @if ($break) @method('PATCH') @endif
    <input type="hidden" name="form" value="{{ $form }}">
    <p class="text-sm text-gray-400">{{ $break ? __('me.extend_hint') : __('me.add_hint') }}</p>
    @foreach (['started_at' => ['start', $start, __('me.break_start')], 'ended_at' => ['end', $end, __('me.break_end')]] as $field => [$model, $default, $label])
        <div>
            <label for="{{ $field }}_{{ $form }}" class="block text-sm font-medium text-gray-300">{{ $label }}</label>
            <input id="{{ $field }}_{{ $form }}" name="{{ $field }}" type="datetime-local" required
                   value="{{ $value($field, $default) }}" x-model="{{ $model }}" class="mt-1 block w-full min-h-[44px] rounded-lg bg-gray-900 border-gray-600 text-gray-100 [color-scheme:dark] focus:border-indigo-500 focus:ring-indigo-500">
            @if ($mine)
                <x-input-error :messages="$errors->get($field)" class="mt-2 !text-red-400" />
            @endif
        </div>
    @endforeach
    <p class="text-sm text-gray-300" aria-live="polite">{{ __('me.preview') }}:
        <strong class="text-gray-100" x-text="window.schneespurBreakPreview(start, end, stored, true) || '–'">–</strong></p>
    <button type="submit" class="w-full min-h-[48px] rounded-lg bg-blue-600 px-4 text-base font-semibold text-white hover:bg-blue-500 transition">{{ $break ? __('me.extend_save') : __('me.add_save') }}</button>
</form>
