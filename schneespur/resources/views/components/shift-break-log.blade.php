@props(['shift', 'changes' => null])
{{-- Protokoll nachträglicher Pausenänderungen, gleich für Fahrer und Admin. Farben erbt es von der Seite. --}}
@php
    $range = fn ($start, $end) => $start && $end ? format_time_range($start, $end) : ($start ? format_datetime($start) : '');
@endphp
@forelse (($changes ?? $shift->breakChanges)->loadMissing('user') as $change)
    @if ($loop->first)<ul {{ $attributes->merge(['class' => 'space-y-2 text-sm']) }}>@endif
        <li><span class="opacity-75">{{ format_datetime($change->created_at) }} –</span> {{ __('workshift.log_'.$change->action, [
            'name' => $change->user?->displayName() ?? __('workshift.log_deleted_user'),
            'old' => $range($change->old_started_at, $change->old_ended_at),
            'new' => $range($change->new_started_at, $change->new_ended_at),
        ]) }}</li>
    @if ($loop->last)</ul>@endif
@empty
    <p {{ $attributes->merge(['class' => 'text-sm opacity-75']) }}>{{ __('workshift.log_empty') }}</p>
@endforelse
