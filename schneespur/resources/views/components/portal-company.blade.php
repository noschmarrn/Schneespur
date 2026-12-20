{{-- Logo oder Name des Betriebs; ohne Firmendaten der Slot. --}}
@php
    $name = \App\Models\Setting::get('company_name');
    $logo = \App\Models\Setting::get('company_logo_path');
@endphp
@if ($logo)
    <img src="{{ Storage::disk('public')->url($logo) }}" alt="{{ $name ?: brand() }}" {{ $attributes->class('w-auto max-w-full object-contain') }}>
@elseif ($name)
    <span class="text-xl font-bold text-gray-800 break-words line-clamp-2">{{ $name }}</span>
@else
    {{ $slot }}
@endif
