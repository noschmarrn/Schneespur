<x-admin-layout>
    <x-slot name="header">{{ __('job.types_settings_title') }}</x-slot>

    <div class="max-w-2xl space-y-6">

        @if(session('success'))
            <div class="rounded-md bg-green-50 p-4"><p class="text-sm text-green-800">{{ session('success') }}</p></div>
        @endif
        @if($errors->any())
            <div class="rounded-md bg-red-50 p-4"><p class="text-sm text-red-800">{{ $errors->first() }}</p></div>
        @endif

        <p class="text-sm text-gray-600">{{ __('job.types_price_hint') }}</p>

        <div class="bg-white shadow-sm rounded-lg divide-y">
            @foreach($types as $type)
                <div class="p-4 flex flex-wrap items-center gap-3 {{ $type->is_hidden ? 'opacity-60' : '' }}">
                    @if($type->is_builtin)
                        <span class="flex-1 text-sm text-gray-900">{{ __('job.type_' . $type->key) }}
                            <span class="ml-2 text-xs text-gray-500">{{ __('job.types_builtin') }}</span></span>
                    @else
                        <form method="POST" action="{{ route('admin.settings.job-types.update', $type) }}" class="flex-1 flex gap-2">
                            @csrf @method('PATCH')
                            <input type="text" name="name" value="{{ $type->name }}" maxlength="100" required
                                   aria-label="{{ __('job.types_name') }}"
                                   class="block w-full rounded-md border-gray-300 shadow-sm sm:text-sm">
                            <button class="px-3 py-1 text-sm rounded-md bg-indigo-600 text-white">{{ __('job.edit_save') }}</button>
                        </form>
                    @endif

                    @foreach(['up' => 'types_move_up', 'down' => 'types_move_down'] as $dir => $label)
                        <form method="POST" action="{{ route('admin.settings.job-types.move', $type) }}">
                            @csrf
                            <input type="hidden" name="direction" value="{{ $dir }}">
                            <button class="px-2 py-1 text-sm border rounded-md" title="{{ __('job.' . $label) }}" aria-label="{{ __('job.' . $label) }}">{{ $dir === 'up' ? '↑' : '↓' }}</button>
                        </form>
                    @endforeach

                    <form method="POST" action="{{ route('admin.settings.job-types.toggle', $type) }}">
                        @csrf
                        <button class="px-3 py-1 text-sm border rounded-md">{{ $type->is_hidden ? __('job.types_show') : __('job.types_hide') }}</button>
                    </form>
                </div>
            @endforeach
        </div>

        <form method="POST" action="{{ route('admin.settings.job-types.store') }}" class="bg-white shadow-sm rounded-lg p-6 space-y-3">
            @csrf
            <label for="new_name" class="block text-sm font-medium text-gray-700">{{ __('job.types_add') }}</label>
            <input type="text" name="name" id="new_name" maxlength="100" required value="{{ old('name') }}"
                   class="block w-full rounded-md border-gray-300 shadow-sm sm:text-sm">
            <button class="px-4 py-2 bg-gray-800 rounded-md font-semibold text-sm text-white hover:bg-gray-700 focus:bg-gray-700 active:bg-gray-900">{{ __('job.types_add') }}</button>
        </form>
    </div>
</x-admin-layout>
