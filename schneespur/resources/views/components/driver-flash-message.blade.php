@php
    // Drei Arten: success blendet sich nach 5 s aus, error und warning bleiben
    // stehen, bis der Fahrer sie wegklickt (eine verpaßte Warnung war die
    // Ursache von „Geocode scheitert lautlos", 1.2.1 Phase 0).
    // Validierungsfehler (z. B. Fahrzeugpflicht beim Start) erscheinen als bleibender Fehler-Kasten;
    // Seiten mit Feldfehlern zeigen sie zusätzlich dort, das ist gewollt.
    $flashType = session('success') ? 'success' : (session('error') || $errors->any() ? 'error' : (session('warning') ? 'warning' : null));
    $flashText = session('success') ?? session('error') ?? ($errors->any() ? $errors->first() : null) ?? session('warning');
    $flashStyle = [
        'success' => ['box' => 'bg-green-900/50 border border-green-700', 'icon' => 'text-green-400', 'text' => 'text-green-300', 'btn' => 'text-green-400 hover:bg-green-900 focus:ring-green-500'],
        'error' => ['box' => 'bg-red-900/50 border border-red-700', 'icon' => 'text-red-400', 'text' => 'text-red-300', 'btn' => 'text-red-400 hover:bg-red-900 focus:ring-red-500'],
        'warning' => ['box' => 'bg-yellow-900/50 border border-yellow-700', 'icon' => 'text-yellow-400', 'text' => 'text-yellow-200', 'btn' => 'text-yellow-400 hover:bg-yellow-900 focus:ring-yellow-500'],
    ][$flashType] ?? null;
@endphp
@if ($flashType)
    {{-- Ohne Netz stammt die Seite aus dem Speicher, die Meldung also von einer alten Aktion. --}}
    <div x-data="{ show: navigator.onLine }"
         x-show="show"
         @if ($flashType === 'success') x-init="setTimeout(() => show = false, 5000)" @endif
         x-transition:enter="transition ease-out duration-300"
         x-transition:enter-start="opacity-0 -translate-y-2"
         x-transition:enter-end="opacity-100 translate-y-0"
         x-transition:leave="transition ease-in duration-200"
         x-transition:leave-start="opacity-100 translate-y-0"
         x-transition:leave-end="opacity-0 -translate-y-2"
         class="mb-4 rounded-lg p-4 {{ $flashStyle['box'] }}"
         role="alert">
        <div class="flex items-center">
            <div class="shrink-0">
                @if ($flashType === 'success')
                    <svg class="h-5 w-5 {{ $flashStyle['icon'] }}" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.857-9.809a.75.75 0 00-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 10-1.06 1.061l2.5 2.5a.75.75 0 001.137-.089l4-5.5z" clip-rule="evenodd" />
                    </svg>
                @elseif ($flashType === 'warning')
                    <svg class="h-5 w-5 {{ $flashStyle['icon'] }}" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" />
                    </svg>
                @else
                    <svg class="h-5 w-5 {{ $flashStyle['icon'] }}" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.28 7.22a.75.75 0 00-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 101.06 1.06L10 11.06l1.72 1.72a.75.75 0 101.06-1.06L11.06 10l1.72-1.72a.75.75 0 00-1.06-1.06L10 8.94 8.28 7.22z" clip-rule="evenodd" />
                    </svg>
                @endif
            </div>
            <div class="ml-3 flex-1">
                <p class="text-sm font-medium {{ $flashStyle['text'] }}">
                    {{ $flashText }}
                </p>
            </div>
            <div class="ml-auto pl-3">
                <button @click="show = false" type="button"
                        class="-mx-1.5 -my-1.5 inline-flex rounded-md p-1.5 min-h-[44px] min-w-[44px] items-center justify-center focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-offset-gray-900 {{ $flashStyle['btn'] }}">
                    <span class="sr-only">{{ __('ui.button_close') }}</span>
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                        <path d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z" />
                    </svg>
                </button>
            </div>
        </div>
    </div>
@endif
