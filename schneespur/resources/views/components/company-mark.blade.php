{{-- Logo oder Name des Betriebs auf dunklem Grund (Seitenleiste); ohne Firmendaten der Softwarename. --}}
@php
    $name = \App\Models\Setting::get('company_name');
    $logo = \App\Models\Setting::get('company_logo_path');
@endphp
@if ($logo)
    <img src="{{ Storage::disk('public')->url($logo) }}" alt="{{ $name ?: brand() }}" class="max-h-11 w-auto max-w-full rounded bg-white object-contain p-1">
@else
    <span class="text-lg font-bold leading-tight text-white break-words line-clamp-2">{{ $name ?: brand() }}</span>
@endif
