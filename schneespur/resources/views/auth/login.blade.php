<x-guest-layout>
    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    {{-- „Als Fahrer anmelden": für Admins, die auch Fahrer sind (1.3.0). Ohne JS
         führt der Link auf ?as=driver, das das Feld vorbelegt. --}}
    <form method="POST" action="{{ route('login') }}" x-data="{ asDriver: {{ request('as') === 'driver' || old('as') === 'driver' ? 'true' : 'false' }} }">
        @csrf
        <input type="hidden" name="as" x-bind:value="asDriver ? 'driver' : ''" value="{{ request('as') === 'driver' || old('as') === 'driver' ? 'driver' : '' }}">
        <p x-show="asDriver" @if (! (request('as') === 'driver' || old('as') === 'driver')) x-cloak @endif class="mb-4 rounded-md bg-indigo-50 p-3 text-sm text-indigo-800">{{ __('auth.login_as_driver_hint') }}</p>

        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />

            <x-text-input id="password" class="block mt-1 w-full"
                            type="password"
                            name="password"
                            required autocomplete="current-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Remember Me -->
        <div class="block mt-4">
            <label for="remember_me" class="inline-flex items-center">
                <input id="remember_me" type="checkbox" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" name="remember">
                <span class="ms-2 text-sm text-gray-600">{{ __('Remember me') }}</span>
            </label>
        </div>

        <div class="flex items-center justify-between mt-4">
            @if (Route::has('password.request'))
                <a class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500" href="{{ route('password.request') }}">
                    {{ __('Forgot your password?') }}
                </a>
            @endif

            <x-primary-button class="ms-3">
                {{ __('Log in') }}
            </x-primary-button>
        </div>

        <div class="mt-4 text-center">
            <a href="{{ route('login', ['as' => 'driver']) }}" x-on:click.prevent="asDriver = ! asDriver"
               class="text-sm text-gray-600 underline hover:text-gray-900">{{ __('auth.login_as_driver') }}</a>
        </div>
    </form>
</x-guest-layout>
