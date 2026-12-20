<div class="grid grid-cols-1 gap-6 sm:grid-cols-3">
    <a href="{{ route('admin.customers.index') }}" class="block bg-white overflow-hidden shadow-sm rounded-lg p-6 transition hover:shadow-md focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <div class="text-sm font-medium text-gray-500">{{ __('admin.stat_customers') }}</div>
        <div class="mt-1 text-3xl font-semibold text-gray-900">{{ $widget['data']['customerCount'] }}</div>
    </a>

    <a href="{{ route('admin.drivers.index') }}" class="block bg-white overflow-hidden shadow-sm rounded-lg p-6 transition hover:shadow-md focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <div class="text-sm font-medium text-gray-500">{{ __('admin.stat_drivers') }}</div>
        <div class="mt-1 text-3xl font-semibold text-gray-900">{{ $widget['data']['driverCount'] }}</div>
    </a>

    <a href="{{ route('admin.vehicles.index') }}" class="block bg-white overflow-hidden shadow-sm rounded-lg p-6 transition hover:shadow-md focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <div class="text-sm font-medium text-gray-500">{{ __('admin.stat_vehicles') }}</div>
        <div class="mt-1 text-3xl font-semibold text-gray-900">{{ $widget['data']['vehicleCount'] }}</div>
    </a>
</div>
