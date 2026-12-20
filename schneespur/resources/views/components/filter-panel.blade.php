@props(['names', 'columns'])

{{-- Filterfelder; am Handy eingeklappt, solange keiner der Filter gesetzt ist. --}}
<div x-data="{ open: @js(collect($names)->contains(fn ($name) => request()->filled($name))) }">
    <button type="button" x-on:click="open = ! open" :aria-expanded="open"
            class="flex min-h-11 w-full items-center justify-between rounded-md border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 shadow-sm md:hidden">
        {{ __('ui.filter_toggle') }}
        <svg class="h-5 w-5 text-gray-400 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" /></svg>
    </button>
    <div :class="{ hidden: ! open, grid: open }" class="mt-4 hidden grid-cols-1 gap-4 sm:grid-cols-2 md:mt-0 md:grid {{ $columns }}">
        {{ $slot }}
    </div>
</div>
