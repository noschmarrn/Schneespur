<x-admin-layout>
    <x-slot name="header">
        <a href="{{ route('admin.jobs.show', $job) }}" class="text-indigo-600 hover:text-indigo-900">&larr; {{ __('job.page_detail') }}</a>
        <span class="mx-2 text-gray-400">/</span>
        {{ __('job.edit_title') }} <x-help-icon topic="jobs" />
    </x-slot>

    <x-page-header :title="__('job.edit_title')" />

    <div class="mt-6 bg-white shadow-sm rounded-lg p-6">
        <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2 mb-6">
            <div>
                <dt class="text-sm font-medium text-gray-500">{{ __('job.detail_customer') }}</dt>
                <dd class="mt-1 text-sm text-gray-900">{{ $job->customerObject?->customer?->name ?? $job->customer?->name ?? '–' }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">{{ __('job.detail_object') }}</dt>
                <dd class="mt-1 text-sm text-gray-900">{{ $job->customerObject?->name ?? '–' }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">{{ __('job.detail_driver') }}</dt>
                <dd class="mt-1 text-sm text-gray-900">{{ $job->user->name }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">{{ __('job.detail_type') }}</dt>
                <dd class="mt-1 text-sm text-gray-900">{{ $job->type->label() }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">{{ __('job.detail_started_at') }}</dt>
                <dd class="mt-1 text-sm text-gray-900">{{ format_datetime($job->started_at) }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">{{ __('job.detail_ended_at') }}</dt>
                <dd class="mt-1 text-sm text-gray-900">{{ format_datetime($job->ended_at) }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">{{ __('job.edit_grace_remaining') }}</dt>
                <dd class="mt-1 text-sm text-amber-600 font-medium">
                    {{ $job->graceDeadline()->diffForHumans() }}
                </dd>
            </div>
        </dl>

        <form method="POST" action="{{ route('admin.jobs.update', $job) }}">
            @csrf
            @method('PUT')

            @if ($travelOnly ?? false)
                <p class="mb-4 rounded-md bg-amber-50 p-3 text-sm text-amber-800">{{ __('job.edit_travel_only_hint') }}</p>
            @else
            <div>
                <x-input-label for="notes" :value="__('job.edit_notes_label')" />
                <textarea
                    id="notes"
                    name="notes"
                    rows="5"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                    maxlength="2000"
                >{{ old('notes', $job->notes) }}</textarea>
                <x-input-error :messages="$errors->get('notes')" class="mt-2" />
            </div>

            <div class="mt-4">
                <x-input-label for="internal_notes" :value="__('job.field_internal_notes')" />
                <textarea
                    id="internal_notes"
                    name="internal_notes"
                    rows="3"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                    maxlength="2000"
                >{{ old('internal_notes', $job->internal_notes) }}</textarea>
                <p class="mt-1 text-sm text-gray-500">{{ __('job.internal_notes_help') }}</p>
                <x-input-error :messages="$errors->get('internal_notes')" class="mt-2" />
            </div>

            @endif

            {{-- Anfahrt/Abfahrt: bei „Anfahrt erfassen" oder wenn schon Werte da sind. --}}
            @if ($job->customerObject?->track_travel || $job->travelSummary() !== null)
            <div class="mt-4 grid grid-cols-2 gap-4">
                <div>
                    <x-input-label for="travel_to_minutes" :value="__('job.field_travel_to_minutes')" />
                    <input id="travel_to_minutes" name="travel_to_minutes" type="number" min="0" max="600" value="{{ old('travel_to_minutes', $job->travel_to_minutes) }}"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                    <x-input-error :messages="$errors->get('travel_to_minutes')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="travel_from_minutes" :value="__('job.field_travel_from_minutes')" />
                    <input id="travel_from_minutes" name="travel_from_minutes" type="number" min="0" max="600" value="{{ old('travel_from_minutes', $job->travel_from_minutes) }}"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                    <x-input-error :messages="$errors->get('travel_from_minutes')" class="mt-2" />
                </div>
            </div>
            @endif
            <div>
            </div>

            <div class="mt-6 flex items-center gap-4">
                <x-primary-button>{{ __('job.edit_save') }}</x-primary-button>
                <a href="{{ route('admin.jobs.show', $job) }}" class="text-sm text-gray-600 hover:text-gray-900">{{ __('job.edit_cancel') }}</a>
            </div>
        </form>
    </div>
</x-admin-layout>
