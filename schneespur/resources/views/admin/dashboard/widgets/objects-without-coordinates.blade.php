@php($missing = $widget['data'])
<div class="mb-6 p-4 bg-yellow-50 border-l-4 border-yellow-400 rounded-md">
    <div class="flex">
        <svg class="w-5 h-5 text-yellow-400 mt-0.5 mr-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.072 16.5c-.77.833.192 2.5 1.732 2.5z" /></svg>
        <div>
            <p class="text-sm font-medium text-yellow-800">{{ trans_choice('dashboard.missing_coordinates_title', $missing['count'], ['count' => $missing['count']]) }}</p>
            <p class="mt-1 text-sm text-yellow-700">{{ __('dashboard.missing_coordinates_text') }}</p>
            <ul class="mt-2 space-y-0.5 text-sm">
                @foreach ($missing['objects'] as $object)
                    <li>
                        <a href="{{ route('admin.customers.objects.edit', [$object->customer_id, $object]) }}" class="text-yellow-900 underline hover:text-yellow-700">{{ $object->name }}</a>
                        <span class="text-yellow-700">· {{ $object->customer?->name }}</span>
                    </li>
                @endforeach
                @if ($missing['count'] > $missing['objects']->count())
                    <li class="text-yellow-700">{{ __('dashboard.missing_coordinates_more', ['count' => $missing['count'] - $missing['objects']->count()]) }}</li>
                @endif
            </ul>
        </div>
    </div>
</div>
