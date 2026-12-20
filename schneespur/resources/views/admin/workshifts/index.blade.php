<x-admin-layout>
    <x-slot name="header">{{ __('workshift.page_list') }} <x-help-icon topic="jobs" /></x-slot>

    {{-- Filters --}}
    <form method="GET" action="{{ route('admin.workshifts.index') }}" class="mt-4 space-y-2">
        <x-filter-panel :names="['started_after', 'started_before', 'user_id']" columns="lg:grid-cols-5">
            <div>
                <label for="user_id" class="block text-sm font-medium text-gray-700">{{ __('workshift.filter_driver') }}</label>
                <select name="user_id" id="user_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                    <option value="">{{ __('workshift.filter_all') }}</option>
                    @foreach ($drivers as $driver)
                        <option value="{{ $driver->id }}" @selected(request('user_id') == $driver->id)>{{ $driver->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="started_after" class="block text-sm font-medium text-gray-700">{{ __('workshift.filter_date_from') }}</label>
                <input type="date" name="started_after" id="started_after" value="{{ request('started_after') }}" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
            </div>
            <div>
                <label for="started_before" class="block text-sm font-medium text-gray-700">{{ __('workshift.filter_date_to') }}</label>
                <input type="date" name="started_before" id="started_before" value="{{ request('started_before') }}" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
            </div>
            <div class="flex flex-wrap items-end gap-2">
                <button type="submit" class="inline-flex items-center px-4 py-2 bg-gray-800 border border-transparent rounded-md font-semibold text-sm text-white hover:bg-gray-700 focus:bg-gray-700 active:bg-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150">
                    {{ __('workshift.filter_btn') }}
                </button>
                <a href="{{ route('admin.workshifts.index') }}" class="text-sm text-gray-600 hover:text-gray-900 underline">{{ __('workshift.filter_reset') }}</a>
            </div>
        </x-filter-panel>
        <x-date-range-presets fromId="started_after" toId="started_before" :submit="true" />
    </form>

    <div class="mt-6">
        @if ($shifts->count())
            <div class="mb-3 flex flex-wrap justify-end gap-2">
                @foreach (['pdf' => __('export.shift_btn_pdf'), 'csv' => __('export.csv_btn_download')] as $format => $label)
                    <a href="{{ route('admin.workshifts.export', ['format' => $format] + request()->only(['user_id', 'started_after', 'started_before'])) }}" class="inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-sm text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150">{{ $label }}</a>
                @endforeach
            </div>
            <div class="bg-white overflow-hidden shadow-sm rounded-lg">
                <div class="overflow-x-auto">
                    <table data-cards class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('workshift.col_date') }}</th>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('workshift.col_driver') }}</th>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('workshift.col_started_at') }}</th>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('workshift.col_ended_at') }}</th>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('me.breaks_total') }} (h:mm)</th>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('me.work_time') }} (h:mm)</th>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('workshift.col_jobs') }}</th>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('workshift.col_status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            @foreach ($shifts as $shift)
                                @php($row = $rows[$shift->id])
                                <tr>
                                    <td class="px-4 py-4 text-sm text-gray-900">
                                        <a data-row-link href="{{ route('admin.workshifts.show', $shift) }}" class="whitespace-nowrap text-indigo-600 hover:text-indigo-900">{{ format_date($shift->started_at) }}</a>
                                        @if ($shift->is_manual)
                                            <span class="block text-xs text-gray-500">{{ __('workshift.manual') }}@if ($row->contained) · {{ __('me.contained') }}@endif</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-4 whitespace-nowrap text-sm text-gray-500">{{ $shift->user->displayName() }}</td>
                                    <td class="px-4 py-4 whitespace-nowrap text-sm text-gray-500">{{ format_time($shift->started_at) }}</td>
                                    <td class="px-4 py-4 whitespace-nowrap text-sm text-gray-500">
                                        @if ($shift->ended_at)
                                            {{ format_time($shift->ended_at) }}
                                        @else
                                            <span class="inline-flex items-center rounded-full bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700 ring-1 ring-inset ring-green-600/20">{{ __('workshift.status_active') }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-4 whitespace-nowrap text-sm text-gray-500 tabular-nums">
                                        {{ $row->running ? '–' : format_hours($row->breakSeconds) }}
                                        @if ($row->deductedSeconds !== $row->breakSeconds)
                                            <span class="block text-xs">{{ __('me.breaks_deducted') }} {{ format_hours($row->deductedSeconds) }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-4 whitespace-nowrap text-sm font-medium text-gray-900 tabular-nums">{{ $row->running ? '–' : format_hours($row->workSeconds) }}</td>
                                    <td class="px-4 py-4 whitespace-nowrap text-sm">
                                        <a href="{{ route('admin.workshifts.show', $shift) }}" class="text-indigo-600 hover:text-indigo-900">{{ $shift->jobs_count }} {{ trans_choice('workshift.jobs_label', $shift->jobs_count) }}</a>
                                    </td>
                                    <td class="px-4 py-4 whitespace-nowrap text-sm">
                                        @if ($shift->ended_at)
                                            <span class="inline-flex items-center rounded-full bg-gray-50 px-2 py-1 text-xs font-medium text-gray-600 ring-1 ring-inset ring-gray-500/10">{{ __('workshift.status_completed') }}</span>
                                        @else
                                            <span class="inline-flex items-center rounded-full bg-green-50 px-2 py-1 text-xs font-medium text-green-700 ring-1 ring-inset ring-green-600/20">{{ __('workshift.status_active') }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="mt-4">
                {{ $shifts->links() }}
            </div>
        @else
            <x-empty-state :heading="__('workshift.empty_heading')" :body="__('workshift.empty_body')" />
        @endif
    </div>
</x-admin-layout>
