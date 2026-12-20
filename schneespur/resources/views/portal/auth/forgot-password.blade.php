<x-guest-layout>
    <div class="mb-4 text-center">
        <h2 class="text-lg font-semibold text-gray-800">{{ __('portal.forgot_title') }}</h2>
        <p class="mt-1 text-sm text-gray-500">{{ __('portal.forgot_text') }}</p>
    </div>

    <x-auth-session-status class="mb-4" role="status" :status="session('status')" />

    <form method="POST" action="{{ route('portal.password.email') }}">
        @csrf

        <div>
            <x-input-label for="email" :value="__('portal.email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email"
                          :value="old('email')" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-primary-button class="w-full justify-center">
                {{ __('portal.forgot_button') }}
            </x-primary-button>
        </div>
    </form>

    <p class="mt-4 text-center text-sm">
        <a class="text-gray-600 underline hover:text-gray-900" href="{{ route('portal.login') }}">{{ __('portal.back_to_login') }}</a>
    </p>
</x-guest-layout>
