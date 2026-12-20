<x-guest-layout>
    <x-slot name="title">{{ __('portal.title') }} &mdash; {{ \App\Models\Setting::get('company_name') ?: brand() }}</x-slot>
    <x-slot name="logo">
        <a href="{{ route('portal.login') }}" class="block max-w-md px-6 text-center">
            <x-portal-company class="mx-auto max-h-20"><x-application-logo /></x-portal-company>
        </a>
    </x-slot>

    {{ $slot }}

    <x-slot name="footer">
        <footer class="w-full px-6 py-6 sm:max-w-md"><x-portal-contact /></footer>
    </x-slot>
</x-guest-layout>
