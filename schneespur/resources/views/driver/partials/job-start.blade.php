{{-- Kunde, Objekt, Art und Fahrzeug wählen, Einsatz starten. Steht in der Schicht und in der Pause. --}}
{{-- Ab 1024 px (Tablet quer) zwei Spalten: links wohin, rechts womit. --}}
<div class="space-y-6 lg:grid lg:grid-cols-2 lg:items-start lg:gap-6 lg:space-y-0">
<div class="min-w-0 space-y-6">
{{-- Customer selector --}}
@if (! empty($noObjectsAssigned))
    <p class="rounded-xl border border-amber-500/40 bg-gray-800 px-4 py-3 text-sm text-amber-200">{{ __('driver.no_objects_assigned') }}</p>
@endif
<div>
    <label class="block text-sm font-medium text-gray-300 mb-2">{{ __('driver.dash_select_customer') }}</label>
    <div class="bg-gray-800 rounded-xl overflow-hidden max-h-[240px] overflow-y-auto border border-gray-700">
        @forelse($customers ?? [] as $customer)
            <button
                type="button"
                @click="selectCustomer({{ $customer->id }}, '{{ addslashes($customer->name) }}')"
                :class="selectedCustomerId === {{ $customer->id }}
                    ? 'bg-blue-600 text-white border-blue-500'
                    : 'text-gray-300 hover:bg-gray-700 border-transparent'"
                class="w-full text-left min-h-[56px] px-4 py-3 border-b border-gray-700 last:border-b-0 transition text-base font-medium flex items-center"
            >
                <span class="truncate">{{ $customer->name }}</span>
                @if (($recentCustomerIds ?? collect())->contains($customer->id))
                    <span class="ml-2 shrink-0 rounded-full bg-gray-700 px-2 py-0.5 text-xs text-gray-300">{{ __('driver.customer_recent') }}</span>
                @endif
                <span class="ml-auto pl-2 shrink-0 text-sm opacity-60 truncate max-w-[120px]">{{ $customer->objects->first()?->street }}</span>
            </button>
        @empty
            <div class="px-4 py-6 text-center text-gray-500 text-sm">
                {{ __('driver.dash_no_customers') }}
            </div>
        @endforelse
    </div>
</div>

{{-- Object selector (shown when customer has >1 objects) --}}
<div x-show="selectedCustomerId && customerObjects.length > 1" x-transition>
    <label class="block text-sm font-medium text-gray-300 mb-2">{{ __('driver.dash_select_object') }}</label>
    <div class="bg-gray-800 rounded-xl overflow-hidden max-h-[200px] overflow-y-auto border border-gray-700">
        <template x-for="obj in customerObjects" :key="obj.id">
            <button
                type="button"
                @click="selectedObjectId = obj.id"
                :class="selectedObjectId === obj.id
                    ? 'bg-blue-600 text-white border-blue-500'
                    : 'text-gray-300 hover:bg-gray-700 border-transparent'"
                class="w-full text-left min-h-[48px] px-4 py-3 border-b border-gray-700 last:border-b-0 transition text-base font-medium flex items-center"
            >
                <span class="truncate" x-text="obj.name"></span>
                <span class="ml-auto text-sm opacity-60 truncate max-w-[160px]" x-text="[obj.street, obj.city].filter(Boolean).join(', ')"></span>
            </button>
        </template>
    </div>
</div>

@include('driver.partials.object-hints', ['source' => 'selectedHints', 'open' => false])

</div>
<div class="min-w-0 space-y-6">
{{-- Job type picker --}}
<div>
    <label class="block text-sm font-medium text-gray-300 mb-2">{{ __('driver.dash_select_type') }}</label>
    <div class="grid grid-cols-2 gap-3">
        @foreach(app(\App\Services\Extension\JobTypeRegistry::class)->selectableTypes() as $type)
            <button
                type="button"
                @click="selectedJobType = '{{ $type->value }}'"
                :class="selectedJobType === '{{ $type->value }}'
                    ? 'bg-blue-600 text-white border-blue-500 ring-2 ring-blue-400'
                    : 'bg-gray-800 text-gray-300 border-gray-700 hover:bg-gray-700'"
                class="min-h-[56px] px-4 py-3 rounded-xl border-2 text-base font-semibold transition text-center"
            >
                {{ $type->label() }}
            </button>
        @endforeach
    </div>
</div>

{{-- Vehicle selector --}}
@if(($vehicleRequired ?? false) && ($vehicles ?? collect())->isEmpty())
    <p class="text-sm text-amber-400">{{ __('driver.dash_vehicle_required_none') }}</p>
@endif
@if(($vehicles ?? collect())->isNotEmpty())
<div>
    <label class="block text-sm font-medium text-gray-300 mb-2">{{ ($vehicleRequired ?? false) ? __('driver.dash_vehicle_required') : __('driver.dash_select_vehicle') }}</label>
    <div class="bg-gray-800 rounded-xl overflow-hidden max-h-[200px] overflow-y-auto border border-gray-700">
        @unless($vehicleRequired ?? false)
        <button
            type="button"
            @click="selectedVehicleId = null"
            :class="selectedVehicleId === null
                ? 'bg-blue-600 text-white border-blue-500'
                : 'text-gray-400 hover:bg-gray-700 border-transparent'"
            class="w-full text-left min-h-[48px] px-4 py-2 border-b border-gray-700 transition text-sm font-medium italic"
        >
            {{ __('driver.dash_vehicle_none') }}
        </button>
        @endunless
        @foreach($vehicles as $vehicle)
            <button
                type="button"
                @click="selectedVehicleId = {{ $vehicle->id }}"
                :class="selectedVehicleId === {{ $vehicle->id }}
                    ? 'bg-blue-600 text-white border-blue-500'
                    : 'text-gray-300 hover:bg-gray-700 border-transparent'"
                class="w-full text-left min-h-[48px] px-4 py-2 border-b border-gray-700 last:border-b-0 transition text-base font-medium flex items-center"
            >
                <span class="truncate">{{ $vehicle->name }}</span>
                @if($vehicle->license_plate)
                    <span class="ml-auto text-sm opacity-60">{{ $vehicle->license_plate }}</span>
                @endif
            </button>
        @endforeach
    </div>
</div>
@endif
</div>
</div>

{{-- Start job button --}}
<form id="job-start-form" method="POST" action="{{ route('driver.job.start') }}" x-ref="jobStartForm">
    @csrf
    <input type="hidden" name="customer_object_id" :value="selectedObjectId">
    <input type="hidden" name="type" :value="selectedJobType">
    <input type="hidden" name="vehicle_id" :value="selectedVehicleId">
    <input type="hidden" name="client_ref" :value="clientRef">
    @lifecycleFields('job.start')
    <p x-show="state === 'on_break'" class="mb-2 text-sm text-amber-300">{{ __('driver.break_job_start_hint') }}</p>
</form>

{{-- Außerhalb des Formulars: so bleibt der Knopf beim Blättern immer am unteren Rand sichtbar. --}}
<div class="sticky bottom-[var(--driver-bottom,0px)] z-20 -mx-4 bg-gray-900/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
    <button
        type="submit"
        form="job-start-form"
        :disabled="submitting || !selectedObjectId || !selectedJobType || ({{ ($vehicleRequired ?? false) ? 'true' : 'false' }} && !selectedVehicleId)"
        :class="selectedObjectId && selectedJobType && !({{ ($vehicleRequired ?? false) ? 'true' : 'false' }} && !selectedVehicleId)
            ? 'bg-green-600 hover:bg-green-500 active:bg-green-700'
            : 'bg-gray-700 text-gray-500 cursor-not-allowed'"
        class="w-full min-h-[56px] px-6 py-4 text-white text-lg font-semibold rounded-xl shadow-lg transition focus:outline-none focus:ring-2 focus:ring-green-400 focus:ring-offset-2 focus:ring-offset-gray-900"
    >
        {{ __('driver.dash_job_start') }}
    </button>
</div>
