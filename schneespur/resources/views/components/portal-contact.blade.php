{{-- Kontakt des Betriebs aus Einstellungen → Betrieb & Standort, nie die Adresse eines Admins. --}}
@php
    $name = \App\Models\Setting::get('company_name');
    $phone = \App\Models\Setting::get('company_phone');
    $email = \App\Models\Setting::get('company_email');
@endphp
@if ($name || $phone || $email)
    <address {{ $attributes->class('flex flex-wrap justify-center gap-x-4 gap-y-1 text-sm not-italic text-gray-600') }}>
        @if ($name)<span class="font-medium">{{ $name }}</span>@endif
        {{-- „(0)“ in +49 (0) 89 wird nicht mitgewählt --}}
        @if ($phone)<a href="tel:{{ preg_replace('/(?!^\+)\D/', '', str_replace('(0)', '', trim($phone))) }}" class="underline hover:text-gray-900">{{ $phone }}</a>@endif
        @if ($email)<a href="mailto:{{ $email }}" class="break-all underline hover:text-gray-900">{{ $email }}</a>@endif
    </address>
@endif
