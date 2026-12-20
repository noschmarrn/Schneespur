<x-admin-layout>
    <x-slot name="header">{{ __('settings.company_title') }} <x-help-icon topic="settings" /></x-slot>

    <div class="max-w-2xl">
        <form method="POST" action="{{ route('admin.settings.company.update') }}" class="space-y-6">
            @csrf

            {{-- Firmenstammdaten --}}
            <div class="bg-white shadow-sm rounded-lg p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">{{ __('settings.company_description') }}</h3>

                <div>
                    <label for="company_name" class="block text-sm font-medium text-gray-700">{{ __('settings.company_name') }}</label>
                    <input type="text" name="company_name" id="company_name"
                           value="{{ old('company_name', $company_name) }}"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                           maxlength="255" required>
                    @error('company_name')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="company_street" class="block text-sm font-medium text-gray-700">{{ __('settings.company_street') }}</label>
                    <input type="text" name="company_street" id="company_street"
                           value="{{ old('company_street', $company_street) }}"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                           maxlength="255">
                    @error('company_street')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Vier Spalten erst ab sm: auf 375px blieben PLZ und Bundesland
                     sonst rund 70px breit. --}}
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                    <div>
                        <label for="company_zip" class="block text-sm font-medium text-gray-700">{{ __('settings.company_zip') }}</label>
                        <input type="text" name="company_zip" id="company_zip"
                               value="{{ old('company_zip', $company_zip) }}"
                               class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                               maxlength="10">
                        @error('company_zip')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="col-span-2">
                        <label for="company_city" class="block text-sm font-medium text-gray-700">{{ __('settings.company_city') }}</label>
                        <input type="text" name="company_city" id="company_city"
                               value="{{ old('company_city', $company_city) }}"
                               class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                               maxlength="255">
                        @error('company_city')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label for="company_state" class="block text-sm font-medium text-gray-700">{{ __('settings.company_state') }}</label>
                        <input type="text" name="company_state" id="company_state"
                               value="{{ old('company_state', $company_state) }}"
                               class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                               maxlength="64">
                        @error('company_state')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label for="company_phone" class="block text-sm font-medium text-gray-700">{{ __('settings.company_phone') }}</label>
                        <input type="text" name="company_phone" id="company_phone"
                               value="{{ old('company_phone', $company_phone) }}"
                               class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                               maxlength="50">
                        @error('company_phone')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label for="company_email" class="block text-sm font-medium text-gray-700">{{ __('settings.company_email') }}</label>
                        <input type="email" name="company_email" id="company_email"
                               value="{{ old('company_email', $company_email) }}"
                               class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                               maxlength="255">
                        @error('company_email')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                @if ($company_lat && $company_lon)
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700">{{ __('settings.company_lat') }}</label>
                            <p class="mt-1 text-sm text-gray-900">{{ $company_lat }}</p>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">{{ __('settings.company_lon') }}</label>
                            <p class="mt-1 text-sm text-gray-900">{{ $company_lon }}</p>
                        </div>
                    </div>
                @endif
                <p class="text-sm text-gray-500">{{ __('settings.company_geocode_manual_hint') }}</p>
            </div>

            {{-- Datenschutzbeauftragter --}}
            <div class="bg-white shadow-sm rounded-lg p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">{{ __('settings.dpo_title') }}</h3>
                <p class="text-sm text-gray-500">{{ __('settings.dpo_help') }}</p>

                <div>
                    <label for="dpo_contact" class="block text-sm font-medium text-gray-700">{{ __('settings.dpo_contact') }}</label>
                    <input type="text" name="dpo_contact" id="dpo_contact"
                           value="{{ old('dpo_contact', $dpo_contact) }}"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                           maxlength="255"
                           placeholder="{{ __('settings.dpo_contact_placeholder') }}">
                    @error('dpo_contact')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="dpo_email" class="block text-sm font-medium text-gray-700">{{ __('settings.dpo_email') }}</label>
                    <input type="email" name="dpo_email" id="dpo_email"
                           value="{{ old('dpo_email', $dpo_email) }}"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                           maxlength="255">
                    @error('dpo_email')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            {{-- Saisonzeitraum --}}
            <div class="bg-white shadow-sm rounded-lg p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">{{ __('settings.season_title') }}</h3>
                <p class="text-sm text-gray-500">{{ __('settings.season_help') }}</p>

                @php
                    // Month numbers as VALUES, not keys: PHP silently turns the
                    // numeric string keys '10'…'12' into integers, and the strict
                    // comparisons below then never match — which is how every
                    // season starting in October or later fell back to January.
                    $months = [
                        ['num' => '01', 'name' => __('January'),   'last' => '31'],
                        ['num' => '02', 'name' => __('February'),  'last' => '28'],
                        ['num' => '03', 'name' => __('March'),     'last' => '31'],
                        ['num' => '04', 'name' => __('April'),     'last' => '30'],
                        ['num' => '05', 'name' => __('May'),       'last' => '31'],
                        ['num' => '06', 'name' => __('June'),      'last' => '30'],
                        ['num' => '07', 'name' => __('July'),      'last' => '31'],
                        ['num' => '08', 'name' => __('August'),    'last' => '31'],
                        ['num' => '09', 'name' => __('September'), 'last' => '30'],
                        ['num' => '10', 'name' => __('October'),   'last' => '31'],
                        ['num' => '11', 'name' => __('November'),  'last' => '30'],
                        ['num' => '12', 'name' => __('December'),  'last' => '31'],
                    ];
                    $seasonFromMonth = substr(old('season_from', $season_from), 0, 2);
                    $seasonToMonth = substr(old('season_to', $season_to), 0, 2);
                @endphp

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label for="season_from" class="block text-sm font-medium text-gray-700">{{ __('settings.season_from') }}</label>
                        <select name="season_from" id="season_from"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                            @foreach ($months as $month)
                                <option value="{{ $month['num'] }}-01" @selected($seasonFromMonth === $month['num'])>{{ $month['name'] }}</option>
                            @endforeach
                        </select>
                        @error('season_from')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label for="season_to" class="block text-sm font-medium text-gray-700">{{ __('settings.season_to') }}</label>
                        <select name="season_to" id="season_to"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                            @foreach ($months as $month)
                                <option value="{{ $month['num'] }}-{{ $month['last'] }}" @selected($seasonToMonth === $month['num'])>{{ $month['name'] }}</option>
                            @endforeach
                        </select>
                        @error('season_to')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>

            {{-- Alert-Schwellenwerte --}}
            <div class="bg-white shadow-sm rounded-lg p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">{{ __('settings.alert_title') }}</h3>

                <div>
                    <label for="alert_overdue_hours" class="block text-sm font-medium text-gray-700">{{ __('settings.alert_overdue_hours') }}</label>
                    <input type="number" name="alert_overdue_hours" id="alert_overdue_hours"
                           value="{{ old('alert_overdue_hours', $alert_overdue_hours) }}"
                           class="mt-1 block w-32 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                           min="1" required>
                    <p class="mt-1 text-sm text-gray-500">{{ __('settings.alert_overdue_hours_help') }}</p>
                    @error('alert_overdue_hours')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            {{-- Abrechnung --}}
            <div class="bg-white shadow-sm rounded-lg p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">{{ __('settings.billing_title') }}</h3>

                <div>
                    <label for="billing_increment_minutes" class="block text-sm font-medium text-gray-700">{{ __('settings.billing_increment') }}</label>
                    <select name="billing_increment_minutes" id="billing_increment_minutes"
                            class="mt-1 block w-64 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                        @foreach (\App\Services\Pricing\JobPricing::INCREMENTS as $minutes)
                            <option value="{{ $minutes }}" @selected((int) old('billing_increment_minutes', $billing_increment_minutes) === $minutes)>
                                {{ $minutes === 1 ? __('settings.billing_increment_exact') : __('settings.billing_increment_step', ['minutes' => $minutes]) }}
                            </option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-sm text-gray-500">{{ __('settings.billing_increment_help') }}</p>
                    @error('billing_increment_minutes')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <input type="hidden" name="report_show_amounts_present" value="1">
                    <label for="report_show_amounts" class="inline-flex items-center gap-2 text-sm font-medium text-gray-700">
                        <input type="checkbox" name="report_show_amounts" id="report_show_amounts" value="1"
                               class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                               @checked(old('report_show_amounts', $report_show_amounts))>
                        {{ __('settings.report_show_amounts') }}
                    </label>
                    <p class="mt-1 text-sm text-gray-500">{{ __('settings.report_show_amounts_help') }}</p>
                </div>
            </div>

            {{-- Fahrer: Objekt-Zuweisung (1.3.0) --}}
            <div class="bg-white shadow-sm rounded-lg p-6 space-y-4"
                 x-data="{ wasOn: {{ $driver_object_restriction ? 'true' : 'false' }}, on: {{ old('driver_object_restriction', $driver_object_restriction) ? 'true' : 'false' }} }">
                <h3 class="text-lg font-medium text-gray-900">{{ __('settings.drivers_title') }}</h3>
                <div>
                    <input type="hidden" name="driver_object_restriction_present" value="1">
                    <label for="driver_object_restriction" class="inline-flex items-center gap-2 text-sm font-medium text-gray-700">
                        <input type="checkbox" name="driver_object_restriction" id="driver_object_restriction" value="1" x-model="on"
                               class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                               @checked(old('driver_object_restriction', $driver_object_restriction))>
                        {{ __('settings.driver_object_restriction') }}
                    </label>
                    <p class="mt-1 text-sm text-gray-500">{{ __('settings.driver_object_restriction_help') }}</p>
                    @if ($unassigned_object_count > 0)
                        <p x-show="on && ! wasOn" x-cloak class="mt-2 rounded-md bg-yellow-50 p-3 text-sm text-yellow-800">
                            {{ trans_choice('settings.driver_object_restriction_confirm', $unassigned_object_count, ['count' => $unassigned_object_count]) }}
                        </p>
                    @endif
                </div>
            </div>

            {{-- Pausen (1.4.0) --}}
            <div class="bg-white shadow-sm rounded-lg p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">{{ __('settings.breaks_title') }}</h3>

                <div>
                    <label for="break_reminder_hours" class="block text-sm font-medium text-gray-700">{{ __('settings.break_reminder_hours') }}</label>
                    <input type="number" name="break_reminder_hours" id="break_reminder_hours"
                           value="{{ old('break_reminder_hours', $break_reminder_hours) }}"
                           class="mt-1 block w-32 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                           min="0" max="24" step="0.25" aria-describedby="break_reminder_hours_help">
                    <p id="break_reminder_hours_help" class="mt-1 text-sm text-gray-500">{{ __('settings.break_reminder_hours_help') }}</p>
                    @error('break_reminder_hours')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="paid_break_max_minutes" class="block text-sm font-medium text-gray-700">{{ __('settings.paid_break_max_minutes') }}</label>
                    <input type="number" name="paid_break_max_minutes" id="paid_break_max_minutes"
                           value="{{ old('paid_break_max_minutes', $paid_break_max_minutes) }}"
                           class="mt-1 block w-32 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                           min="0" max="120" step="1" aria-describedby="paid_break_max_minutes_help">
                    <p id="paid_break_max_minutes_help" class="mt-1 text-sm text-gray-500">{{ __('settings.paid_break_max_minutes_help') }}</p>
                    @error('paid_break_max_minutes')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            {{-- Sprache & Format --}}
            <div class="bg-white shadow-sm rounded-lg p-6 space-y-4">
                <h3 class="text-lg font-medium text-gray-900">{{ __('settings.locale_title') }}</h3>

                <div>
                    <label for="default_locale" class="block text-sm font-medium text-gray-700">{{ __('settings.locale_default') }}</label>
                    <select name="default_locale" id="default_locale"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                        @foreach ($locales as $code => $label)
                            <option value="{{ $code }}" @selected(old('default_locale', $default_locale) === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-sm text-gray-500">{{ __('settings.locale_help') }}</p>
                    @error('default_locale')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="display_timezone" class="block text-sm font-medium text-gray-700">{{ __('settings.timezone_label') }}</label>
                    <select name="display_timezone" id="display_timezone"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                        @foreach ($timezones as $region => $zones)
                            <optgroup label="{{ $region }}">
                                @foreach ($zones as $identifier => $label)
                                    <option value="{{ $identifier }}" @selected(old('display_timezone', $display_timezone) === $identifier)>{{ $label }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p class="mt-1 text-sm text-gray-500">{{ __('settings.timezone_help') }}</p>
                    @error('display_timezone')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="app_brand" class="block text-sm font-medium text-gray-700">{{ __('settings.brand_label') }}</label>
                    <select name="app_brand" id="app_brand"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                        @foreach ($brands as $slug => $label)
                            <option value="{{ $slug }}" @selected(old('app_brand', $app_brand) === $slug)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-sm text-gray-500">{{ __('settings.brand_help') }}</p>
                    @error('app_brand')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="flex items-center gap-4">
                <button type="submit" class="inline-flex items-center px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-indigo-700 focus:bg-indigo-700 active:bg-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150">
                    {{ __('settings.button_save') }}
                </button>
            </div>
        </form>
    </div>
</x-admin-layout>
