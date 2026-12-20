<x-driver-layout>
    <div
        {{-- No x-init="init()" here: Alpine calls the x-data object's own init()
             automatically, so writing it out runs it twice. See DriverDashboardViewTest. --}}
        x-data="driverDashboard()"
        @submit="handleFormSubmit($event)"
        @input="markDirty($event)"
        @change="markDirty($event)"
        @click="markDirty($event)"
        class="space-y-4"
    >
        {{-- Offline queue flash message (client-side) --}}
        <div x-show="offlineFlash"
             x-transition:enter="transition ease-out duration-300"
             x-transition:enter-start="opacity-0 -translate-y-2"
             x-transition:enter-end="opacity-100 translate-y-0"
             x-transition:leave="transition ease-in duration-200"
             x-transition:leave-start="opacity-100 translate-y-0"
             x-transition:leave-end="opacity-0 -translate-y-2"
             class="mb-4 rounded-lg p-4 bg-amber-900/50 border border-amber-700"
             role="status">
            <div class="flex items-center">
                <div class="shrink-0">
                    <svg class="h-5 w-5 text-amber-400" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a.75.75 0 000 1.5h.253a.25.25 0 01.244.304l-.459 2.066A1.75 1.75 0 0010.747 15H11a.75.75 0 000-1.5h-.253a.25.25 0 01-.244-.304l.459-2.066A1.75 1.75 0 009.253 9H9z" clip-rule="evenodd" />
                    </svg>
                </div>
                <p class="ml-3 flex-1 text-sm font-medium text-amber-300" x-text="offlineFlash"></p>
                <button type="button" x-show="flashSticky" @click="closeFlash()" aria-label="{{ __('ui.button_close') }}"
                        class="-my-2 -mr-2 ml-2 shrink-0 inline-flex min-h-[44px] min-w-[44px] items-center justify-center rounded-md text-amber-300 hover:bg-amber-900 focus:outline-none focus:ring-2 focus:ring-amber-400">
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z" />
                    </svg>
                </button>
            </div>
        </div>

        {{-- Handy-Akku (OwnTracks): gelb unter 40 %, rot unter 20 %, in allen Zuständen sichtbar --}}
        <div x-show="phoneBattery && phoneBattery.level < 40" x-cloak
             class="rounded-lg p-4 border"
             :class="phoneBattery && phoneBattery.level < 20 ? 'bg-red-900/50 border-red-700' : 'bg-amber-900/50 border-amber-700'"
             role="status">
            <p class="text-sm font-medium"
               :class="phoneBattery && phoneBattery.level < 20 ? 'text-red-300' : 'text-amber-300'"
               x-text="phoneBattery ? batteryTemplate.replace(':level', phoneBattery.level) : ''"></p>
        </div>

        {{-- Fotos, die der Server nicht angenommen hat: in jedem Zustand sichtbar, bis der Fahrer entscheidet. --}}
        <section x-show="failedPhotos.length > 0" x-cloak data-failed-photos
                 class="rounded-lg p-4 bg-red-900/50 border border-red-700 space-y-3" role="status">
            <p class="text-sm font-semibold text-red-200">{{ __('driver.photo_failed_title') }}</p>
            <template x-for="photo in failedPhotos" :key="photo.id">
                <div class="flex items-center gap-3">
                    <a :href="photo.thumbnail_url" target="_blank" class="block h-16 w-16 shrink-0 overflow-hidden rounded-lg bg-gray-700">
                        <img :src="photo.thumbnail_url" alt="{{ __('driver.dash_photo_alt') }}" class="h-full w-full object-cover">
                    </a>
                    <p class="flex-1 text-sm text-red-200" x-text="photo.reason"></p>
                    <button type="button" @click="discardPhoto(photo.id)"
                            class="min-h-[44px] shrink-0 rounded-lg border border-red-700 px-3 text-sm font-medium text-red-200 hover:bg-red-900 focus:outline-none focus:ring-2 focus:ring-red-400">
                        {{ __('driver.photo_discard') }}
                    </button>
                </div>
            </template>
        </section>

        {{-- Erinnerung an die Pause. Im Einsatz ohne Knopf: das Einsatzende hat eigene
             Felder und löst Nachweis und Kundenmail aus. --}}
        <div x-show="reminderVisible" x-cloak
             data-break-reminder
             class="rounded-lg p-4 bg-yellow-900/50 border border-yellow-700"
             role="status">
            <p class="text-base font-medium text-yellow-200" x-text="reminderText"></p>
            <form method="POST" action="{{ route('driver.break.start') }}" x-show="state === 'shift_active'" class="mt-3">
                @csrf
                <button
                    type="submit"
                    :disabled="submitting"
                    class="w-full min-h-[56px] px-6 py-3 bg-yellow-400 hover:bg-yellow-300 active:bg-yellow-500 disabled:opacity-60 text-gray-900 text-lg font-semibold rounded-xl transition focus:outline-none focus:ring-2 focus:ring-yellow-200 focus:ring-offset-2 focus:ring-offset-gray-900"
                >
                    {{ __('driver.break_start_now') }}
                </button>
            </form>
        </div>

        {{-- ========== IDLE STATE: No active shift ========== --}}
        <template x-if="state === 'idle'">
            <div class="flex flex-col items-center justify-center min-h-[60vh] px-4">
                <div class="text-center mb-8">
                    <div class="inline-flex items-center justify-center w-20 h-20 rounded-full bg-gray-800 mb-4">
                        <svg class="w-10 h-10 text-amber-300" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <circle cx="12" cy="12" r="4" stroke-width="2"/>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707"/>
                        </svg>
                    </div>
                    <h2 class="text-2xl font-semibold text-gray-100" x-text="greeting"></h2>
                    @if ($weather ?? null)
                        <p class="mt-1 text-base text-gray-300" x-show="pageIsFresh">{{ $weather }}</p>
                    @endif
                    <p class="mt-3 text-base text-green-300" x-show="dayClosing" x-text="dayClosing"></p>
                    <p class="mt-3 text-sm text-gray-400">{{ __('driver.dash_no_shift') }}. {{ __('driver.dash_no_shift_hint') }}</p>
                </div>

                <form method="POST" action="{{ route('driver.shift.start') }}">
                    @csrf
                    @lifecycleFields('shift.start')
                    <button
                        type="submit"
                        :disabled="submitting"
                        class="min-h-[56px] min-w-[220px] px-8 py-4 bg-green-600 hover:bg-green-500 active:bg-green-700 text-white text-lg font-semibold rounded-xl shadow-lg transition focus:outline-none focus:ring-2 focus:ring-green-400 focus:ring-offset-2 focus:ring-offset-gray-900"
                    >
                        {{ __('driver.dash_shift_start') }}
                    </button>
                </form>

                <a href="{{ route('driver.jobs.index') }}"
                   class="mt-4 inline-flex items-center gap-2 text-sm text-gray-400 hover:text-gray-200 transition">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                    </svg>
                    {{ __('driver.nav_history') }}
                </a>
            </div>
        </template>

        {{-- ========== SHIFT ACTIVE / ON BREAK: Shift running, no job ==========
             Ein Template für beide Zustände: „Pause“ und „Weiterarbeiten“ verwerfen
             so keine schon gewählten Einsatzdaten oder Modulfelder. --}}
        <template x-if="state === 'shift_active' || state === 'on_break'">
            <div class="space-y-6">
                {{-- Break info + resume --}}
                <div x-show="state === 'on_break'" class="space-y-4">
                    <div class="bg-gray-800 rounded-xl p-4 flex items-center justify-between border border-amber-700">
                        <div>
                            <p class="text-sm text-gray-400">{{ __('driver.break_since') }}</p>
                            <p class="text-lg font-semibold text-amber-300" x-text="breakStartedFormatted"></p>
                        </div>
                        <div class="text-right">
                            <p class="text-sm text-gray-400">{{ __('driver.dash_shift_duration') }}</p>
                            <p class="text-2xl font-mono font-bold text-white" x-text="breakDuration"></p>
                        </div>
                    </div>
                    <form method="POST" action="{{ route('driver.break.end') }}">
                        @csrf
                        <button
                            type="submit"
                            :disabled="submitting"
                            class="w-full min-h-[56px] px-6 py-4 bg-green-600 hover:bg-green-500 active:bg-green-700 disabled:opacity-60 text-white text-lg font-semibold rounded-xl shadow-lg transition focus:outline-none focus:ring-2 focus:ring-green-400 focus:ring-offset-2 focus:ring-offset-gray-900"
                        >
                            {{ __('driver.break_resume') }}
                        </button>
                    </form>
                </div>

                {{-- Shift info bar --}}
                <div x-show="state === 'shift_active'" class="bg-gray-800 rounded-xl p-4 flex items-center justify-between">
                    <div>
                        <p class="text-sm text-gray-400">{{ __('driver.dash_shift_since') }}</p>
                        <p class="text-lg font-semibold text-green-400" x-text="shiftStartedFormatted"></p>
                    </div>
                    <div class="text-right">
                        <p class="text-sm text-gray-400">{{ __('driver.dash_shift_duration') }}</p>
                        <p class="text-lg font-mono font-semibold text-gray-200" x-text="shiftDuration"></p>
                    </div>
                </div>

                @include('driver.partials.job-start')

                <div class="space-y-6 lg:grid lg:grid-cols-2 lg:gap-6 lg:space-y-0">
                {{-- Start break --}}
                <form method="POST" action="{{ route('driver.break.start') }}" x-show="state === 'shift_active'">
                    @csrf
                    <button
                        type="submit"
                        :disabled="submitting"
                        class="w-full min-h-[56px] px-6 py-4 bg-amber-700 hover:bg-amber-600 active:bg-amber-800 disabled:opacity-60 text-white text-lg font-semibold rounded-xl shadow-lg transition focus:outline-none focus:ring-2 focus:ring-amber-400 focus:ring-offset-2 focus:ring-offset-gray-900"
                    >
                        {{ __('driver.break_start') }}
                    </button>
                </form>

                {{-- End shift (secondary) --}}
                <form method="POST" action="{{ route('driver.shift.end') }}">
                    @csrf
                    @lifecycleFields('shift.end')
                    <button
                        type="submit"
                        :disabled="submitting"
                        class="w-full min-h-[56px] px-6 py-3 bg-gray-800 hover:bg-gray-700 active:bg-gray-600 text-gray-300 text-base font-medium rounded-xl border border-gray-600 transition focus:outline-none focus:ring-2 focus:ring-gray-400 focus:ring-offset-2 focus:ring-offset-gray-900"
                    >
                        {{ __('driver.dash_shift_end') }}
                    </button>
                </form>
                </div>
            </div>
        </template>

        {{-- ========== JOB ACTIVE STATE: Job in progress ========== --}}
        <template x-if="state === 'job_active'">
            <div class="space-y-6 lg:grid lg:grid-cols-2 lg:items-start lg:gap-6 lg:space-y-0">
                {{-- Active job info --}}
                <div class="bg-gray-800 rounded-xl p-5 space-y-4">
                    <div class="flex items-center gap-3">
                        <span class="inline-flex h-3 w-3 rounded-full bg-green-400 animate-pulse"></span>
                        <span class="text-sm font-medium text-green-400">{{ __('driver.dash_job_active') }}</span>
                    </div>

                    <div class="space-y-3">
                        <div>
                            <p class="text-sm text-gray-400">{{ __('driver.dash_customer') }}</p>
                            <p class="text-lg font-semibold text-gray-100" x-text="activeJob.customer_name"></p>
                        </div>
                        <div x-show="activeJob.object_name">
                            <p class="text-sm text-gray-400">{{ __('driver.dash_object') }}</p>
                            <p class="text-base font-medium text-gray-200" x-text="activeJob.object_name"></p>
                        </div>
                        <div class="flex gap-6">
                            <div>
                                <p class="text-sm text-gray-400">{{ __('driver.dash_job_type') }}</p>
                                <p class="text-base font-medium text-gray-200" x-text="activeJob.type_label"></p>
                            </div>
                            <div>
                                <p class="text-sm text-gray-400">{{ __('driver.dash_job_since') }}</p>
                                <p class="text-base font-mono font-medium text-gray-200" x-text="jobStartedFormatted"></p>
                            </div>
                        </div>
                        <div x-show="activeJob.vehicle_label">
                            <p class="text-sm text-gray-400">{{ __('job.field_vehicle') }}</p>
                            <p class="text-base font-medium text-gray-200" x-text="activeJob.vehicle_label"></p>
                        </div>
                        <div class="flex gap-6">
                            <div>
                                <p class="text-sm text-gray-400">{{ __('driver.dash_job_duration') }}</p>
                                <p class="text-2xl font-mono font-bold text-white" x-text="jobDuration"></p>
                            </div>
                            <div>
                                <p class="text-sm text-gray-400">{{ __('driver.dash_gps_points') }}</p>
                                <p class="text-2xl font-mono font-bold text-blue-400" x-text="activeJob.gps_points_count ?? 0"></p>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Photo capture + gallery --}}
                <div class="bg-gray-800 rounded-xl p-5 space-y-4">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-medium text-gray-300">{{ __('driver.dash_photos') }}</h3>
                        <span class="text-xs text-gray-500" x-text="photos.length + '/' + maxPhotos"></span>
                    </div>

                    {{-- Camera button --}}
                    <div>
                        <p x-show="(!photosPossible || !isOnline) && photosRemaining > 0"
                           class="mb-2 text-sm text-amber-400"
                           x-text="photosPossible ? @js(__('driver.dash_photo_offline_hint')) : @js(__('driver.dash_photo_pending_hint'))"></p>

                        <label
                            class="flex items-center justify-center gap-2 w-full min-h-[56px] px-6 py-4 text-white text-lg font-semibold rounded-xl shadow-lg transition cursor-pointer"
                            :class="photoUploading || photosRemaining <= 0 || !photosPossible
                                ? 'bg-gray-700 text-gray-500 cursor-not-allowed pointer-events-none'
                                : 'bg-blue-600 hover:bg-blue-500 active:bg-blue-700'"
                        >
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 13a3 3 0 11-6 0 3 3 0 016 0z"/>
                            </svg>
                            <span x-text="photoButtonLabel"></span>
                            <input
                                type="file"
                                accept="image/*"
                                capture="environment"
                                class="hidden"
                                @change="uploadPhoto($event)"
                                :disabled="photoUploading || photosRemaining <= 0 || !photosPossible"
                            >
                        </label>
                    </div>

                    {{-- Photo gallery --}}
                    <div class="grid grid-cols-3 gap-2" x-show="photos.length > 0">
                        <template x-for="photo in photos" :key="photo.id">
                            <a :href="photo.full_url" target="_blank" class="relative block aspect-square rounded-lg overflow-hidden bg-gray-700">
                                <img x-show="photo.thumbnail_url" :src="photo.thumbnail_url" :alt="photo.caption || '{{ __('driver.dash_photo_alt') }}'" class="w-full h-full object-cover">
                                <span x-show="photo.status" x-text="photo.status" class="absolute inset-x-0 bottom-0 bg-amber-950/90 px-1 py-0.5 text-center text-xs font-medium text-amber-100"></span>
                            </a>
                        </template>
                    </div>
                    <p x-show="photos.length === 0" class="text-sm text-gray-500">{{ __('driver.dash_photos_empty') }}</p>
                </div>

                @include('driver.partials.object-hints', ['source' => 'activeHints', 'open' => true])

                {{-- End job form --}}
                <form id="job-end-form" method="POST" action="{{ route('driver.job.end') }}" class="space-y-4">
                    @csrf
                    {{-- Die ID, sobald der Server den Einsatz kennt, sonst die Kennung aus dem Start. --}}
                    <input type="hidden" name="job_id" :value="activeJob.id ?? ''">
                    <input type="hidden" name="client_ref" :value="activeJob.id ? '' : (activeJob.client_ref ?? '')">
                    <div>
                        <label for="job-notes" class="block text-sm font-medium text-gray-300 mb-2">{{ __('driver.dash_notes_label') }}</label>
                        <textarea
                            id="job-notes"
                            name="notes"
                            rows="3"
                            maxlength="1000"
                            placeholder="{{ __('driver.dash_notes_placeholder') }}"
                            class="w-full min-h-[56px] rounded-xl bg-gray-800 border border-gray-600 text-gray-100 placeholder-gray-500 px-4 py-3 text-base focus:ring-2 focus:ring-red-400 focus:border-transparent transition resize-none"
                        ></textarea>
                        <p class="mt-1 text-xs text-amber-300">{{ __('driver.dash_notes_customer_hint') }}</p>
                    </div>
                    <div>
                        <label for="job-internal-notes" class="block text-sm font-medium text-gray-300 mb-2">{{ __('driver.dash_internal_notes_label') }}</label>
                        <textarea
                            id="job-internal-notes"
                            name="internal_notes"
                            rows="2"
                            maxlength="1000"
                            placeholder="{{ __('driver.dash_internal_notes_placeholder') }}"
                            class="w-full min-h-[56px] rounded-xl bg-gray-800 border border-gray-600 text-gray-100 placeholder-gray-500 px-4 py-3 text-base focus:ring-2 focus:ring-red-400 focus:border-transparent transition resize-none"
                        ></textarea>
                    </div>

                    {{-- Anfahrt/Abfahrt (1.3.0): nur bei Objekten mit „Anfahrt erfassen", eingeklappt. --}}
                    <div x-show="activeHints?.track_travel" x-data="{ travelOpen: false }" class="space-y-3">
                        <button type="button" x-on:click="travelOpen = ! travelOpen" x-show="! travelOpen"
                                class="w-full min-h-[48px] rounded-xl border border-gray-600 bg-gray-800 px-4 py-3 text-left text-base text-gray-200">
                            {{ __('driver.travel_toggle') }}
                        </button>
                        <div x-show="travelOpen" x-cloak class="grid grid-cols-2 gap-3">
                            <div>
                                <label for="travel_to_minutes" class="block text-sm font-medium text-gray-300 mb-1">{{ __('job.field_travel_to_minutes') }}</label>
                                <input id="travel_to_minutes" name="travel_to_minutes" type="number" inputmode="numeric" min="0" max="600"
                                       placeholder="{{ __('driver.travel_minutes_placeholder') }}"
                                       class="w-full min-h-[48px] rounded-xl bg-gray-800 border border-gray-600 text-gray-100 px-4 py-3 text-base">
                            </div>
                            <div>
                                <label for="travel_from_minutes" class="block text-sm font-medium text-gray-300 mb-1">{{ __('job.field_travel_from_minutes') }}</label>
                                <input id="travel_from_minutes" name="travel_from_minutes" type="number" inputmode="numeric" min="0" max="600"
                                       placeholder="{{ __('driver.travel_minutes_placeholder') }}"
                                       class="w-full min-h-[48px] rounded-xl bg-gray-800 border border-gray-600 text-gray-100 px-4 py-3 text-base">
                            </div>
                        </div>
                    </div>

                    @lifecycleFields('job.end')
                </form>

                <div class="sticky bottom-[var(--driver-bottom,0px)] z-20 -mx-4 bg-gray-900/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] lg:col-span-2">
                    <button
                        type="submit"
                        form="job-end-form"
                        :disabled="submitting"
                        class="w-full min-h-[56px] px-6 py-4 bg-red-600 hover:bg-red-500 active:bg-red-700 text-white text-lg font-semibold rounded-xl shadow-lg transition focus:outline-none focus:ring-2 focus:ring-red-400 focus:ring-offset-2 focus:ring-offset-gray-900"
                    >
                        {{ __('driver.dash_job_end') }}
                    </button>
                </div>
            </div>
        </template>

        {{-- Loading state --}}
        <template x-if="state === 'loading'">
            <div class="flex items-center justify-center min-h-[60vh]">
                <div class="animate-spin rounded-full h-10 w-10 border-b-2 border-green-400"></div>
            </div>
        </template>
    </div>

    @php
        $allCustomerObjects = $customers->flatMap(fn ($c) => $c->objects->map(function ($o) use ($c) {
            $thresholdMm = $o->plowThresholdMm();

            return [
                'id' => $o->id, 'customer_id' => $c->id, 'customer_name' => $c->name, 'name' => $o->name, 'street' => $o->street, 'city' => $o->city,
                'access_notes' => $o->access_notes,
                'site_notes' => $o->site_notes,
                // NULL = nicht angegeben → keine Salz-Zeile beim Fahrer.
                'salt_policy' => $o->salt_policy?->value,
                'track_travel' => (bool) $o->track_travel,
                'plow_threshold' => $thresholdMm === null ? null : format_snow_depth($thresholdMm / 10),
            ];
        }));
        // Namen für einen offline gestarteten Einsatz, den noch keine Serverantwort beschreibt.
        $jobTypeLabels = collect(app(\App\Services\Extension\JobTypeRegistry::class)->selectableTypes())
            ->mapWithKeys(fn ($type) => [$type->value => $type->label()]);
        $vehicleLabels = collect($vehicles ?? [])->mapWithKeys(fn ($v) => [$v->id => $v->displayLabel()]);
    @endphp
    <script>
        function driverDashboard() {
            return {
                state: 'loading',
                // Letzte Serverantwort und ihre Serverzeit (ms); angezeigt wird `view`,
                // also die Antwort plus die Einträge der Warteschlange (driver-state.js).
                server: null,
                answeredAt: 0,
                // Dieselbe Antwort nach der Uhr der Anwendung, wie renderedAt; der
                // Date-Header des Webservers kann davon abweichen.
                serverTime: 0,
                view: { state: 'idle', shift: null, break: null, job: null },
                pendingCount: 0,
                // Das CSRF-Token der Seite kann veraltet sein (aus dem Speicher, war
                // offline): vor dem Absenden ein frisches holen, sonst neu laden.
                stale: !navigator.onLine,
                renderedAt: {{ now()->getTimestampMs() }},
                loadedAt: Date.now(),
                sessionMs: {{ (int) config('session.lifetime') * 60000 }},
                clock: { answeredAt: 0, offset: 0 },
                submitting: false,
                // Von dieser Seite ging schon ein Formular hinaus: Neuladen bräche es ab.
                submitted: false,
                checkingServer: false,
                dirty: false,
                clientRef: '',
                activeJob: {},
                jobTypeLabels: @json((object) $jobTypeLabels->all()),
                vehicleLabels: @json((object) $vehicleLabels->all()),
                selectedCustomerId: null,
                selectedCustomerName: '',
                selectedObjectId: null,
                customerObjects: [],
                allCustomerObjects: @json($allCustomerObjects),
                closing: @js($dayClosing ?? null),
                minute: Math.floor(Date.now() / 60000), // läuft in updateTimers() mit, damit eine offene Seite nicht altert
                greetings: @js(collect(['morning', 'day', 'evening'])->mapWithKeys(fn ($t) => [$t => __('driver.greeting_'.$t, ['name' => str(Auth::user()->name)->before(' ')])])),
                selectedJobType: null,
                selectedVehicleId: {{ $defaultVehicleId ?? 'null' }},
                defaultVehicleId: {{ $defaultVehicleId ?? 'null' }},
                photos: [],
                failedPhotos: [],
                // Bild-Adressen der Fotos, die noch auf dem Gerät liegen (Eintrags-ID → blob:).
                photoUrls: {},
                photoUploading: false,
                maxPhotos: {{ \App\Services\PhotoService::MAX_PHOTOS_PER_JOB }},
                photosRemaining: {{ \App\Services\PhotoService::MAX_PHOTOS_PER_JOB }},
                isOnline: navigator.onLine,
                pollInterval: null,
                timerInterval: null,
                shiftDuration: '00:00:00',
                jobDuration: '00:00:00',
                breakDuration: '00:00:00',
                breakStartedFormatted: '',
                reminderVisible: false,
                reminderText: '',
                reminderTemplate: @js(__('driver.break_reminder')),
                shiftStartedFormatted: '',
                jobStartedFormatted: '',
                offlineFlash: '',
                flashSticky: false,
                offlineFlashTimer: null,
                phoneBattery: null,
                batteryInterval: null,
                batteryTemplate: @js(__('driver.phone_battery_low')),
                offlineQueueLabel: @json(__('driver.offline_queued')),
                queueSendingLabel: @js(__('driver.queue_sending')),
                notSavedLabel: @js(__('driver.offline_not_saved')),
                breakEndedLabel: @js(__('driver.break_ended_by_job')),

                photoLabels: @js([
                    'waiting' => __('driver.photo_waiting'),
                    'sent' => __('driver.photo_sent'),
                    'queued' => __('driver.photo_queued'),
                    'not_saved' => __('driver.photo_not_saved'),
                    'unreadable' => __('driver.photo_unreadable'),
                    'too_large' => __('driver.photo_too_large'),
                    'failed' => __('driver.photo_failed_retry'),
                    'discard_confirm' => __('driver.photo_discard_confirm'),
                ]),

                // Ohne ID und Kennung (Start über ein Modul) hinge ein Foto womöglich am falschen Einsatz.
                get photosPossible() { return !!(this.activeJob.id || this.activeJob.client_ref); },

                get photoButtonLabel() {
                    if (this.photoUploading) return @json(__('driver.dash_photo_uploading'));
                    if (this.photosRemaining <= 0) return @json(__('driver.dash_photo_limit_reached'));
                    return @json(__('driver.dash_photo_capture'));
                },

                hintsFor(id) {
                    return this.allCustomerObjects.find(o => o.id === id) || null;
                },
                hasHints(h) {
                    return !!h && !!(h.access_notes || h.site_notes || h.plow_threshold || h.salt_policy !== null);
                },
                get selectedHints() { return this.hintsFor(this.selectedObjectId); },
                get activeHints() { return this.hintsFor(this.activeJob?.object_id); },

                selectCustomer(id, name) {
                    this.selectedCustomerId = id;
                    this.selectedCustomerName = name;
                    this.customerObjects = this.allCustomerObjects.filter(o => o.customer_id === id);
                    if (this.customerObjects.length === 1) {
                        this.selectedObjectId = this.customerObjects[0].id;
                    } else {
                        this.selectedObjectId = null;
                    }
                },

                // Gibt es nur einen Kunden, muß niemand ihn antippen.
                get onlyCustomer() {
                    const [first, ...rest] = this.allCustomerObjects;
                    return first && rest.every(o => o.customer_id === first.customer_id) ? first : null;
                },

                resetSelection() {
                    this.selectCustomer(this.onlyCustomer?.customer_id ?? null, this.onlyCustomer?.customer_name ?? '');
                },

                // Geht die Seite aus dem Speicher auf, sind Wetter und Tagesabschluss womöglich von gestern.
                get pageIsFresh() { return this.minute * 60000 - this.renderedAt < 60 * 60 * 1000; },

                get greeting() {
                    const hour = new Date(this.minute * 60000).getHours();
                    return hour >= 4 && hour < 11 ? this.greetings.morning : hour >= 11 && hour < 18 ? this.greetings.day : this.greetings.evening;
                },

                get dayClosing() {
                    const day = this.closing;
                    return day && !this.pendingCount && new Date(day.ended_at).toDateString() === new Date(this.minute * 60000).toDateString() ? day.text : '';
                },

                async init() {
                    this.resetSelection();
                    this.clientRef = window.schneespurDriverState.newClientRef();
                    try {
                        this.clock = JSON.parse(localStorage.getItem('schneespur-clock')) ?? this.clock;
                        // Hinweis, der beim automatischen Neuladen noch offen stand.
                        const note = JSON.parse(sessionStorage.getItem('schneespur-note'));
                        sessionStorage.removeItem('schneespur-note');
                        if (note && note.driver === this.driverId()) this.showFlash(note.text, true);
                    } catch (e) {
                        // Speicher gesperrt: dann gilt die Geräteuhr.
                    }
                    // Nach dem Aufwecken gleich nachsehen, nicht erst bei der nächsten Abfrage.
                    document.addEventListener('visibilitychange', () => {
                        if (document.visibilityState === 'visible') this.refreshBattery();
                    });
                    window.addEventListener('online', () => { this.isOnline = true; this.refresh(); });
                    window.addEventListener('offline', () => { this.isOnline = false; this.stale = true; });
                    window.addEventListener('sync:complete', () => this.refresh());
                    // „Zurück“ holt die eingefrorene Seite hervor: Knöpfe gesperrt, Kennung verbraucht.
                    window.addEventListener('pageshow', (event) => {
                        if (!event.persisted) return;
                        this.submitting = false;
                        this.submitted = false;
                        this.stale = true;
                        this.clientRef = window.schneespurDriverState.newClientRef();
                        this.refresh();
                    });

                    // Ohne die Warteschlange zeigte die Seite kurz einen falschen Zustand.
                    // Öffnet sie sich nicht, geht es nach drei Sekunden ohne sie weiter.
                    await Promise.race([
                        window.foregroundSync?.ready?.catch(() => {}),
                        new Promise((resolve) => setTimeout(resolve, 3000)),
                    ]);
                    await this.fetchState();
                    this.startTimer();
                    this.batteryInterval = setInterval(() => this.refreshBattery(), 60000);
                },

                // Akkustand und Alter der Seite, nie `state`: so stört die Abfrage keine offenen Formulare.
                async refreshBattery() {
                    try {
                        this.applyBattery(await this.loadActive());
                        this.reloadIfStale();
                    } catch (e) {
                        this.phoneBattery = null;
                    }
                },

                async loadActive() {
                    const resp = await fetch('{{ route("driver.job.active") }}', {
                        headers: { 'Accept': 'application/json' }
                    });
                    if (!resp.ok) throw new Error('http ' + resp.status);
                    const data = await resp.json();
                    const answeredAt = Date.parse(resp.headers.get('date'));
                    // Ohne Netz kommt die gespeicherte Antwort; sie verdrängt keine neuere.
                    if (!(answeredAt < this.answeredAt)) {
                        const { pageIsStale, learnClock } = window.schneespurDriverState;
                        const now = Date.now();
                        const { renderedAt, loadedAt, sessionMs } = this;
                        // Auch eine gespeicherte Antwort zählt: sie verrät eine gespeicherte Seite,
                        // und deren Aktionen sollen im Funkloch in die Warteschlange. Neu geladen
                        // wird erst, wenn der Server wirklich antwortet.
                        if (pageIsStale({ answeredAt: data.server_time, previousAt: this.serverTime, renderedAt, loadedAt, now, sessionMs })) {
                            this.stale = true;
                        }
                        this.clock = learnClock(this.clock, data.server_time, now, navigator.onLine);
                        this.serverTime = data.server_time ?? this.serverTime;
                        try {
                            localStorage.setItem('schneespur-clock', JSON.stringify(this.clock));
                        } catch (e) {
                            // Speicher gesperrt: beim nächsten Aufruf neu lernen.
                        }
                        this.server = data;
                        this.answeredAt = answeredAt;
                    }
                    return data;
                },

                // Offline liefert der Service Worker bis zu 24 h alte Antworten —
                // die 30-Minuten-Grenze des Servers gilt deshalb auch hier.
                applyBattery(data) {
                    const b = data.phone_battery ?? null;
                    this.phoneBattery = b && this.serverNow() - Date.parse(b.at) <= 30 * 60 * 1000 ? b : null;
                },

                // Ein bleibender Hinweis hat einen Schließen-Knopf und übersteht das Neuladen.
                showFlash(text, sticky = false) {
                    this.offlineFlash = text;
                    this.flashSticky = sticky;
                    if (this.offlineFlashTimer) clearTimeout(this.offlineFlashTimer);
                    if (!sticky) this.offlineFlashTimer = setTimeout(() => this.closeFlash(), 5000);
                },

                closeFlash() {
                    this.offlineFlash = '';
                    this.flashSticky = false;
                    this.reloadIfStale();
                },

                // Auch Klicks: Modulfelder fügen Zeilen per Knopf hinzu, und hinter dem
                // Foto-Label öffnet sich die Kamera.
                markDirty(event) {
                    if (event.target.closest('form, label') && !event.target.closest('[type=submit]')) this.dirty = true;
                },

                async handleFormSubmit(event) {
                    const form = event.target;
                    if (event.defaultPrevented || form.tagName !== 'FORM' || form.method.toUpperCase() !== 'POST') return;

                    if (this.submitting) {
                        event.preventDefault();
                        return;
                    }
                    // Der Knopf liegt immer am Daumen: kurz nach dem Beginn war es eher ein Versehen.
                    if (form.id === 'job-end-form' && this.serverNow() - new Date(this.view.job?.started_at).getTime() < 60000
                        && !window.confirm(@js(__('driver.job_end_early_confirm')))) {
                        event.preventDefault();
                        return;
                    }
                    this.submitting = true;
                    // Erst die Warteschlange fragen, dann absenden; das geht nur nacheinander.
                    event.preventDefault();
                    event.stopPropagation();

                    let sent = false;
                    try {
                        sent = await this.sendOrQueue(form);
                    } catch (e) {
                        this.showFlash(this.notSavedLabel, true);
                    } finally {
                        // Was auch schiefgeht, die Knöpfe bleiben nicht gesperrt.
                        if (!sent) this.submitting = false;
                    }
                    if (!sent) window.foregroundSync?.flush();
                },

                /** @returns {Promise<boolean>} true = der Browser schickt das Formular ab */
                async sendOrQueue(form) {
                    const { formFields, isRepeat, submitRoute } = window.schneespurDriverState;
                    const data = formFields(new FormData(form));
                    const queue = window.foregroundSync?.queue;
                    const pending = await this.withTimeout(queue?.getCount(), 3000).catch(() => undefined) ?? this.pendingCount;

                    // Ein Seitenwechsel bräche einen laufenden Foto-Upload ab.
                    const route = submitRoute({ online: navigator.onLine, stale: this.stale, pending: pending + (this.photoUploading ? 1 : 0) });
                    if (route !== 'queue' && await this.submitNatively(form, route === 'refresh')) return true;

                    if (isRepeat(this.view, form.action)) return false;

                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || data._token || '';

                    await queue.addRequest({
                        url: form.action,
                        method: 'POST',
                        data: data,
                        headers: { 'X-CSRF-TOKEN': csrfToken },
                    });

                    const wasOnBreak = this.state === 'on_break';
                    await this.applyState();
                    window.dispatchEvent(new CustomEvent('sync:start', { detail: { count: this.pendingCount } }));

                    if (wasOnBreak && this.state === 'job_active') {
                        this.showFlash(this.breakEndedLabel, true);
                    } else {
                        this.showFlash(navigator.onLine ? this.queueSendingLabel : this.offlineQueueLabel);
                    }
                    return false;
                },

                withTimeout(promise, ms) {
                    return Promise.race([promise, new Promise((_, reject) => setTimeout(() => reject(new Error('timeout')), ms))]);
                },

                /** @returns {Promise<boolean>} false = nicht abgeschickt, die Aktion gehört in die Warteschlange */
                async submitNatively(form, refreshToken) {
                    if (refreshToken) {
                        try {
                            const token = await this.withTimeout(window.foregroundSync._refreshCsrfToken(), 8000);
                            form.querySelector('input[name=_token]').value = token;
                        } catch (e) {
                            return false;
                        }
                    }
                    // Eine Abfrage kann die Ansicht inzwischen gewechselt haben; ein
                    // entferntes Formular schickt der Browser stillschweigend nicht ab.
                    if (!form.isConnected) return false;
                    // Bleibt die Seite doch offen, sind die Knöpfe wieder frei.
                    setTimeout(() => { this.submitting = false; }, 15000);
                    // Natives submit() löst kein neues submit-Ereignis aus. Über den
                    // Prototyp, weil ein Feld namens „submit“ die Methode verdeckt.
                    HTMLFormElement.prototype.submit.call(form);
                    this.submitted = true;
                    return true;
                },

                async fetchState() {
                    try {
                        this.applyBattery(await this.loadActive());
                    } catch (e) {
                        this.phoneBattery = null;
                    }
                    await this.applyState();
                },

                async applyState() {
                    let entries = [];
                    let failed = [];
                    try {
                        entries = await window.foregroundSync.queue.getUnanswered(this.answeredAt);
                        failed = (await window.foregroundSync.queue.getFailed()).filter(entry => entry.data?.photo_ref);
                    } catch (e) {
                        // Keine Warteschlange (z. B. privates Fenster): nur der Serverzustand.
                    }
                    this.pendingCount = entries.filter(entry => entry.synced === 0).length;

                    const view = window.schneespurDriverState.deriveState(this.server, entries, this.clock.offset);
                    // Nur dieser Wechsel verwirft ein Formular; Schicht und Pause teilen sich eines.
                    const withoutJob = state => state === 'shift_active' || state === 'on_break';
                    if (view.state !== this.state && !(withoutJob(view.state) && withoutJob(this.state))) {
                        this.dirty = false;
                    }

                    this.activeJob = view.job ? this.describeJob(view.job) : {};
                    this.jobStartedFormatted = view.job ? this.formatTime(view.job.started_at) : '';
                    this.shiftStartedFormatted = view.shift ? this.formatTime(view.shift.started_at) : '';
                    this.breakStartedFormatted = view.break ? this.formatTime(view.break.started_at) : '';
                    this.view = view;
                    this.showPhotos(entries, failed);
                    this.state = view.state;
                    // Der Tagesabschluss vom Laden der Seite kennt die jetzt laufende Schicht nicht.
                    if (view.state !== 'idle') this.closing = null;

                    if (view.state === 'job_active') {
                        // Auswahl und Kennung sind verbraucht, der nächste Einsatz beginnt leer.
                        this.resetSelection();
                        this.selectedJobType = null;
                        this.selectedVehicleId = this.defaultVehicleId;
                        this.clientRef = window.schneespurDriverState.newClientRef();
                        this.startPolling();
                    } else {
                        this.stopPolling();
                    }
                    this.updateTimers();
                    this.updateHeaderBadge(view.state);
                },

                showPhotos(entries, failed) {
                    const { queuedPhotos } = window.schneespurDriverState;
                    const job = this.view.job;
                    const waiting = queuedPhotos(entries, job);
                    // Vorübergehend Gescheitertes geht noch hinaus und belegt seinen Platz.
                    const stuck = queuedPhotos(failed, job).filter(entry => entry.failedReason === 'max_retries');

                    const urls = {};
                    for (const { id, photo } of [...waiting, ...failed]) {
                        if (photo) urls[id] = this.photoUrls[id] ?? URL.createObjectURL(new Blob([photo.bytes], { type: photo.type }));
                    }
                    for (const [id, url] of Object.entries(this.photoUrls)) {
                        if (!urls[id]) URL.revokeObjectURL(url);
                    }
                    this.photoUrls = urls;

                    this.photos = [...(this.activeJob.photos ?? []), ...waiting.map(entry => ({
                        id: 'local-' + entry.id,
                        thumbnail_url: urls[entry.id] ?? null,
                        full_url: urls[entry.id] ?? null,
                        caption: null,
                        status: entry.photo ? this.photoLabels.waiting : this.photoLabels.sent,
                    }))];
                    this.photosRemaining = (this.activeJob.photos_remaining ?? this.maxPhotos) - waiting.length - stuck.length;
                    this.failedPhotos = failed.map(entry => ({
                        id: entry.id,
                        thumbnail_url: urls[entry.id],
                        reason: entry.failedMessage || this.photoLabels[entry.failedReason] || this.photoLabels.failed,
                    }));
                },

                async discardPhoto(id) {
                    if (!window.confirm(this.photoLabels.discard_confirm)) return;
                    await window.foregroundSync.queue.discardFailed(id);
                    window.dispatchEvent(new CustomEvent('queue:changed'));
                    await this.applyState();
                },

                describeJob(job) {
                    if (job.id) return job;
                    const object = this.hintsFor(job.object_id);
                    return {
                        ...job,
                        customer_name: object?.customer_name ?? '–',
                        object_name: object?.name ?? null,
                        type_label: this.jobTypeLabels[job.type] ?? job.type,
                        vehicle_label: this.vehicleLabels[job.vehicle_id] ?? null,
                    };
                },

                async refresh() {
                    await this.fetchState();
                    this.reloadIfStale();
                },

                driverId() {
                    return document.querySelector('meta[name="driver-id"]')?.content ?? null;
                },

                mayReloadNow() {
                    let lastReloadAt = null;
                    try {
                        lastReloadAt = Number(sessionStorage.getItem('schneespur-reloaded-at'));
                    } catch (e) {
                        // Speicher gesperrt: bleibt null.
                    }
                    return window.schneespurDriverState.mayReload({
                        online: navigator.onLine,
                        stale: this.stale,
                        pending: this.pendingCount,
                        busy: this.submitting || this.submitted || this.photoUploading || (!!this.offlineFlash && !this.flashSticky),
                        touched: this.dirty || this.selectedCustomerId !== (this.onlyCustomer?.customer_id ?? null)
                            || (this.customerObjects.length > 1 && !!this.selectedObjectId) || !!this.selectedJobType
                            || this.selectedVehicleId !== this.defaultVehicleId,
                        lastReloadAt,
                        now: Date.now(),
                    });
                },

                // `navigator.onLine` heißt nur „WLAN verbunden“. Dieser Abruf geht am Service
                // Worker vorbei. Auch eine Umleitung zählt: Sitzung weg, also zur Anmeldung.
                async serverAnswers() {
                    try {
                        const response = await this.withTimeout(fetch('/driver', {
                            headers: { Accept: 'text/html' },
                            credentials: 'same-origin',
                            redirect: 'manual',
                        }), 8000);
                        return response.ok || response.type === 'opaqueredirect';
                    } catch (e) {
                        return false;
                    }
                },

                // Holt Token, Objektliste und Hinweise frisch, aber nie unter den Fingern weg.
                async reloadIfStale() {
                    if (this.checkingServer || !this.mayReloadNow()) return;
                    this.checkingServer = true;
                    const live = await this.serverAnswers();
                    this.checkingServer = false;
                    // Inzwischen kann der Fahrer etwas angefangen haben.
                    if (!live || !this.mayReloadNow()) return;
                    try {
                        sessionStorage.setItem('schneespur-reloaded-at', Date.now());
                        if (this.offlineFlash) {
                            sessionStorage.setItem('schneespur-note', JSON.stringify({ driver: this.driverId(), text: this.offlineFlash }));
                        }
                    } catch (e) {
                        return;
                    }
                    window.location.reload();
                },

                startPolling() {
                    this.stopPolling();
                    this.pollInterval = setInterval(() => this.refresh(), 30000);
                },

                stopPolling() {
                    if (this.pollInterval) {
                        clearInterval(this.pollInterval);
                        this.pollInterval = null;
                    }
                },

                startTimer() {
                    this.updateTimers();
                    this.timerInterval = setInterval(() => this.updateTimers(), 1000);
                },

                updateTimers() {
                    this.minute = Math.floor(Date.now() / 60000);
                    const { shift, job } = this.view;
                    if (shift) this.shiftDuration = this.elapsed(shift.started_at);
                    if (job) this.jobDuration = this.elapsed(job.started_at);
                    if (this.view.break) this.breakDuration = this.elapsed(this.view.break.started_at);

                    const { reminderDue, workingSince } = window.schneespurDriverState;
                    this.reminderVisible = reminderDue(this.view, this.server?.break_reminder_minutes, this.serverNow());
                    if (this.reminderVisible) {
                        this.reminderText = this.reminderTemplate.replace(':time', this.formatTime(workingSince(this.view)));
                    }
                },

                // Beginn-Zeiten kommen vom Server; eine falsch gehende Geräteuhr verschöbe alle Dauern.
                serverNow() {
                    return Date.now() + this.clock.offset;
                },

                elapsed(isoStr) {
                    const diff = Math.max(0, Math.floor((this.serverNow() - new Date(isoStr).getTime()) / 1000));
                    const h = Math.floor(diff / 3600);
                    const m = Math.floor((diff % 3600) / 60);
                    const s = diff % 60;
                    return String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
                },

                formatTime(isoStr) {
                    // Not `new Date(isoStr)` unguarded: new Date(null) is the
                    // 1st of January 1970, not an invalid date, so a job that
                    // came back from the offline queue without a started_at
                    // would print a plausible-looking wrong time.
                    return window.schneespurFormatTime(isoStr ? new Date(isoStr) : null);
                },

                updateHeaderBadge(state) {
                    const badge = document.querySelector('[data-shift-badge]');
                    if (!badge) return;
                    const looks = {
                        idle: ['bg-gray-700 text-gray-400', 'bg-gray-500', @json(__('driver.shift_inactive'))],
                        on_break: ['bg-amber-900 text-amber-300', 'bg-amber-400', @json(__('driver.break_active'))],
                        working: ['bg-green-900 text-green-300', 'bg-green-400', @json(__('driver.shift_active'))],
                    };
                    const [box, dot, text] = looks[state] ?? looks.working;
                    const dotEl = badge.querySelector('[data-shift-dot]');
                    for (const [boxClasses, dotClass] of Object.values(looks)) {
                        badge.classList.remove(...boxClasses.split(' '));
                        dotEl?.classList.remove(dotClass);
                    }
                    badge.classList.add(...box.split(' '));
                    dotEl?.classList.add(dot);
                    const textEl = badge.querySelector('[data-shift-text]');
                    if (textEl) textEl.textContent = text;
                },

                /** @returns {Promise<File>} höchstens 1920 px, wie der Server speichert; wirft, wenn der Browser das Bild nicht lesen kann (HEIC) */
                async resizeImage(file, maxPx = 1920) {
                    const url = URL.createObjectURL(file);
                    try {
                        const img = await new Promise((resolve, reject) => {
                            const img = new Image();
                            img.onload = () => resolve(img);
                            img.onerror = () => reject(new Error('unreadable image'));
                            img.src = url;
                        });
                        const ratio = Math.min(1, maxPx / img.width, maxPx / img.height);
                        if (ratio === 1 && ['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return file;

                        const canvas = document.createElement('canvas');
                        canvas.width = Math.round(img.width * ratio);
                        canvas.height = Math.round(img.height * ratio);
                        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.80));
                        if (!blob) throw new Error('canvas failed');
                        return new File([blob], file.name.replace(/\.[^.]*$/, '') + '.jpg', { type: 'image/jpeg' });
                    } finally {
                        URL.revokeObjectURL(url);
                    }
                },

                async uploadPhoto(event) {
                    const file = event.target.files[0];
                    if (!file) return;
                    if (this.photosRemaining <= 0 || !this.photosPossible || this.photoUploading) return;

                    this.photoUploading = true;
                    // Jetzt festhalten: der Einsatz kann enden, während das Foto noch unterwegs ist.
                    const { id: jobId, client_ref: clientRef } = this.activeJob;
                    const fields = {
                        ...(jobId ? { job_id: jobId } : { client_ref: clientRef }),
                        photo_ref: window.schneespurDriverState.newClientRef(),
                        client_occurred_at: Date.now(),
                    };

                    try {
                        let photo;
                        try {
                            photo = await this.resizeImage(file);
                        } catch (e) {
                            this.showFlash(this.photoLabels.unreadable, true);
                            return;
                        }
                        const result = navigator.onLine && jobId ? await this.sendPhoto(photo, fields) : {};
                        if (!result.sent) await this.queuePhoto(photo, fields, result.failed);
                    } finally {
                        this.photoUploading = false;
                        event.target.value = '';
                    }
                    window.foregroundSync?.flush();
                },

                /** @returns {Promise<{sent?: boolean, failed?: object}>} failed = vom Server abgelehnt; leer = nicht angekommen */
                async sendPhoto(photo, fields) {
                    try {
                        if (this.stale) await this.withTimeout(window.foregroundSync._refreshCsrfToken(), 8000);
                        const formData = new FormData();
                        formData.append('photo', photo);
                        for (const [name, value] of Object.entries(fields)) formData.append(name, value);

                        const resp = await this.withTimeout(fetch('{{ route("driver.job.photo.store") }}', {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                                'Accept': 'application/json',
                            },
                            body: formData,
                        }), 60000);

                        if (resp.status === 422 || resp.status === 413) {
                            const { message } = await resp.json().catch(() => ({}));
                            return { failed: { reason: resp.status === 413 ? 'too_large' : 'rejected', message } };
                        }
                        if (!resp.ok) return {};

                        const data = await resp.json();
                        if (!data.id) return {};
                        const job = this.server?.job;
                        if (job?.id === fields.job_id && !job.photos.some(p => p.id === data.id)) {
                            job.photos.push({
                                id: data.id,
                                thumbnail_url: data.thumbnail_url,
                                full_url: data.thumbnail_url.replace('/thumbs/', '/'),
                                caption: null,
                                client_ref: fields.photo_ref,
                            });
                            job.photos_remaining = data.photos_remaining;
                        }
                        await this.applyState();
                        return { sent: true };
                    } catch (e) {
                        // Netz weg, Sitzung weg, Umleitung. Kam das Foto doch an, erkennt der Server es an photo_ref.
                        return {};
                    }
                },

                /** Mit `failed` wartet das Foto nicht, sondern steht mit Grund unter „Nicht übertragene Fotos“. */
                async queuePhoto(photo, fields, failed) {
                    try {
                        await window.foregroundSync.queue.addRequest({
                            url: '{{ route("driver.job.photo.store") }}',
                            method: 'POST',
                            data: fields,
                            photo: { bytes: await photo.arrayBuffer(), type: photo.type, name: photo.name },
                            failed,
                        });
                    } catch (e) {
                        // Speicher voll oder gesperrt: das Foto ist weg, das muß der Fahrer sofort sehen.
                        this.showFlash([failed?.message, this.photoLabels.not_saved].filter(Boolean).join(' '), true);
                        return;
                    }
                    // Bitte an den Browser, Wartendes bei Platzmangel nicht wegzuräumen.
                    navigator.storage?.persist?.().catch(() => {});
                    window.dispatchEvent(new CustomEvent('queue:changed'));
                    await this.applyState();
                    if (!failed) this.showFlash(this.photoLabels.queued);
                },

                destroy() {
                    if (this.batteryInterval) clearInterval(this.batteryInterval);
                    this.stopPolling();
                    if (this.timerInterval) clearInterval(this.timerInterval);
                }
            };
        }
    </script>
</x-driver-layout>
