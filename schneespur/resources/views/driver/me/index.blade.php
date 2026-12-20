<x-driver-layout>
    <div class="space-y-4">
        <a href="{{ route('driver.home') }}" class="inline-flex min-h-[44px] items-center text-sm text-blue-400 hover:text-blue-300">&larr; {{ __('me.back_to_driver') }}</a>
        <h1 class="text-xl font-bold text-gray-100">{{ __('me.title') }}</h1>

        @if (session('status') === 'password-updated')
            <p role="status" class="rounded-lg border border-green-700 bg-green-900/50 p-4 text-sm font-medium text-green-300">{{ __('me.password_changed') }}</p>
        @endif

        <section class="rounded-xl bg-gray-800 p-4 space-y-4">
            <h2 class="text-lg font-semibold text-gray-100">{{ __('me.shifts') }}</h2>
            <form method="GET" action="{{ route('driver.me') }}" class="grid grid-cols-1 gap-3 min-[360px]:grid-cols-2">
                @foreach (['from' => $from, 'to' => $to] as $field => $value)
                    <div class="min-w-0">
                        <label for="{{ $field }}" class="block text-sm font-medium text-gray-300">{{ __('me.'.$field) }}</label>
                        <input id="{{ $field }}" name="{{ $field }}" type="date" value="{{ $value }}" class="mt-1 block w-full min-h-[44px] rounded-lg bg-gray-900 border-gray-600 text-gray-100 [color-scheme:dark] focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                @endforeach
                <button type="submit" class="min-h-[44px] rounded-lg bg-gray-700 px-4 text-sm font-semibold text-gray-100 hover:bg-gray-600 transition min-[360px]:col-span-2">{{ __('me.show') }}</button>
            </form>

            @if ($rows)
                <ul class="divide-y divide-gray-700">
                    @foreach ($rows as $row)
                        <li>
                            <a href="{{ route('driver.me.shift', $row->shift) }}" class="flex min-h-[56px] items-center justify-between gap-3 py-3">
                                <span class="min-w-0">
                                    <span class="block font-medium text-gray-100">{{ format_date($row->shift->started_at) }}</span>
                                    <span class="block text-sm text-gray-400">
                                        @if ($row->running)
                                            {{ format_time($row->shift->started_at) }}–
                                        @else
                                            {{ format_time_range($row->shift->started_at, $row->shift->ended_at) }}
                                            @if ($row->breakSeconds) · {{ __('me.breaks_total') }} {{ format_hours($row->breakSeconds) }} @endif
                                        @endif
                                    </span>
                                    @if ($row->shift->is_manual)
                                        <span class="block text-xs text-gray-400">{{ __('me.manual') }}@if ($row->contained) · {{ __('me.contained') }}@endif</span>
                                    @endif
                                </span>
                                @if ($row->running)
                                    <span class="shrink-0 text-sm font-medium text-green-400">{{ __('me.running') }}</span>
                                @else
                                    <span class="shrink-0 text-lg font-semibold tabular-nums text-gray-100">{{ format_hours($row->workSeconds) }}</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
                <p class="flex items-center justify-between border-t border-gray-600 pt-3 font-semibold text-gray-100">
                    <span>{{ __('me.total') }}</span>
                    <span class="text-lg tabular-nums">{{ format_hours($totals['work_seconds']) }}</span>
                </p>
                <div class="grid grid-cols-1 gap-3 min-[360px]:grid-cols-2">
                    @foreach (['pdf' => __('export.shift_btn_pdf'), 'csv' => __('export.csv_btn_download')] as $format => $label)
                        <a href="{{ route('driver.me.export', ['format' => $format, 'from' => $from, 'to' => $to]) }}" class="flex min-h-[44px] items-center justify-center rounded-lg bg-gray-700 px-4 text-center text-sm font-semibold text-gray-100 hover:bg-gray-600 transition">{{ $label }}</a>
                    @endforeach
                </div>
            @else
                <p class="text-sm text-gray-400">{{ __('me.no_shifts') }}</p>
            @endif
        </section>

        <section class="rounded-xl bg-gray-800 p-4 space-y-3">
            <h2 class="text-lg font-semibold text-gray-100">{{ __('me.data') }}</h2>
            <dl class="space-y-2">
                @foreach (['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'vehicle' => $user->defaultVehicle?->name] as $key => $value)
                    <div>
                        <dt class="text-sm text-gray-400">{{ __('me.'.$key) }}</dt>
                        <dd class="break-words text-gray-100">{{ $value ?: __('me.none') }}</dd>
                    </div>
                @endforeach
            </dl>
            <p class="text-sm text-gray-400">{{ __('me.data_hint') }}</p>
        </section>

        @php($passwordErrors = $errors->updatePassword)
        <section id="change-password" class="rounded-xl bg-gray-800 p-4 space-y-3">
            <h2 class="text-lg font-semibold text-gray-100">{{ __('me.password') }}</h2>
            <p class="text-sm text-gray-400">{{ __('me.password_note') }}</p>
            <form method="POST" action="{{ route('password.update') }}" class="space-y-3">
                @csrf
                @method('PUT')
                <input type="email" name="username" value="{{ $user->email }}" autocomplete="username" class="hidden" tabindex="-1" aria-hidden="true">
                @foreach (['current_password' => ['password_current', 'current-password'], 'password' => ['password_new', 'new-password'], 'password_confirmation' => ['password_confirm', 'new-password']] as $field => [$label, $autocomplete])
                    <div>
                        <label for="{{ $field }}" class="block text-sm font-medium text-gray-300">{{ __('me.'.$label) }}</label>
                        {{-- Der Fokus holt den Fahrer nach einem Fehler zurück zum Formular. --}}
                        <input id="{{ $field }}" name="{{ $field }}" type="password" required autocomplete="{{ $autocomplete }}" @if (($passwordErrors->keys()[0] ?? null) === $field) autofocus @endif class="mt-1 block w-full min-h-[44px] rounded-lg bg-gray-900 border-gray-600 text-gray-100 [color-scheme:dark] focus:border-indigo-500 focus:ring-indigo-500">
                        <x-input-error :messages="$passwordErrors->get($field)" class="mt-2 !text-red-400" />
                    </div>
                @endforeach
                <button type="submit" class="w-full min-h-[48px] rounded-lg bg-blue-600 px-4 text-base font-semibold text-white hover:bg-blue-500 transition">{{ __('me.password_save') }}</button>
            </form>
        </section>

        <section class="rounded-xl bg-gray-800 p-4">
            @if ($confirmation)
                <details>
                    <summary class="flex min-h-[48px] cursor-pointer items-center justify-between text-lg font-semibold text-gray-100">{{ __('me.privacy') }}<span aria-hidden="true">&#9662;</span></summary>
                    <p class="text-sm text-gray-400">{{ __('me.privacy_confirmed', ['date' => format_date($confirmation->confirmed_at)]) }}</p>
                    <div class="mt-3 space-y-3 break-words text-sm text-gray-300 [&_h1]:text-lg [&_h1]:font-semibold [&_h2]:text-base [&_h2]:font-semibold [&_h3]:font-semibold [&_ul]:list-disc [&_ul]:pl-5 [&_ol]:list-decimal [&_ol]:pl-5 [&_a]:text-blue-400 [&_a]:underline">{!! $privacyHtml !!}</div>
                </details>
            @else
                <h2 class="text-lg font-semibold text-gray-100">{{ __('me.privacy') }}</h2>
                <p class="mt-2 text-sm text-gray-400">{{ __('me.privacy_none') }}</p>
            @endif
        </section>
    </div>
</x-driver-layout>
