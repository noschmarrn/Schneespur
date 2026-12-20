@php $retentionStats = $widget['data']['retentionStats']; @endphp
<div class="mt-6">
    <div class="bg-amber-50 border-l-4 border-amber-500 rounded-lg p-4">
        <div class="flex">
            <div class="flex-shrink-0">
                <svg class="h-5 w-5 text-amber-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z" />
                </svg>
            </div>
            <div class="ml-3">
                <p class="text-sm text-amber-700">
                    @if ($retentionStats->count > 0)
                        {{ trans_choice('job.retention_hint_jobs', $retentionStats->count) }}
                    @endif
                    @if ($retentionStats->shiftCount > 0)
                        {{ trans_choice('job.retention_hint_shifts', $retentionStats->shiftCount) }}
                    @endif
                    {{ __('job.retention_hint_oldest', ['date' => format_date(\Carbon\Carbon::parse($retentionStats->oldestDate))]) }}
                </p>
                <p class="mt-1">
                    <a href="{{ route('admin.settings.retention') }}" class="text-sm font-medium text-amber-700 underline hover:text-amber-600">{{ __('job.retention_hint_action') }} &rarr;</a>
                </p>
            </div>
        </div>
    </div>
</div>
