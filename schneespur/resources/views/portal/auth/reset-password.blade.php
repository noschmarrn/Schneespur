<x-guest-layout>
    <div class="mb-4 text-center">
        <h2 class="text-lg font-semibold text-gray-800">{{ __('portal.reset_title') }}</h2>
    </div>

    <form method="POST" action="{{ route('portal.password.store') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <div>
            <x-input-label for="email" :value="__('portal.email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email"
                          :value="old('email', $email)" required autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="password" :value="__('portal.profile_new_password')" />
            <x-text-input id="password" class="block mt-1 w-full" type="password" name="password"
                          required autofocus autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="password_confirmation" :value="__('portal.profile_confirm_password')" />
            <x-text-input id="password_confirmation" class="block mt-1 w-full" type="password" name="password_confirmation"
                          required autocomplete="new-password" />
        </div>

        <div class="mt-4">
            <x-primary-button class="w-full justify-center">
                {{ __('portal.reset_button') }}
            </x-primary-button>
        </div>
    </form>

    <p class="mt-4 text-center text-sm">
        <a class="text-gray-600 underline hover:text-gray-900" href="{{ route('portal.password.request') }}">{{ __('portal.reset_new_link') }}</a>
    </p>
</x-guest-layout>
