<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Exceptions\JobLifecycleException;
use App\Services\ObjectVisibility;
use App\Http\Requests\Admin\StoreManualJobRequest;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\JobLifecycleService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ManualJobController extends Controller
{
    public function __construct(
        private readonly JobLifecycleService $service,
    ) {}

    public function create(): View
    {
        Gate::authorize('jobs.edit');

        return view('admin.jobs.manual.create', [
            'customers' => Customer::with('objects')->orderBy('name')->get(),
            'drivers' => $drivers = User::drivers()->get(),
            // Je Fahrer die sichtbaren Objekt-IDs (null = alle) — das Formular
            // bietet nur diese an; die Sperre selbst sitzt im Service.
            'visibleByDriver' => (object) $drivers->mapWithKeys(fn ($d) => [$d->id => app(ObjectVisibility::class)->visibleObjectIds($d)])->all(),
            'vehicles' => Vehicle::all(),
            'jobTypes' => app(\App\Services\Extension\JobTypeRegistry::class)->selectableTypes(),
        ]);
    }

    public function store(StoreManualJobRequest $request): RedirectResponse
    {
        Gate::authorize('jobs.edit');

        $validated = $request->validated();

        // started_at/ended_at leave the FormRequest already converted to UTC
        // with an explicit offset; parse() reads that offset. Do not add a
        // timezone here — it would be applied twice.
        $driver = User::findOrFail($validated['user_id']);
        $customerObject = CustomerObject::findOrFail($validated['customer_object_id']);
        $vehicle = isset($validated['vehicle_id']) ? Vehicle::find($validated['vehicle_id']) : null;

        try {
            $this->service->createManualJob(
            driver: $driver,
            customerObject: $customerObject,
            type: $validated['type'],
            startedAt: Carbon::parse($validated['started_at']),
            endedAt: Carbon::parse($validated['ended_at']),
            notes: $validated['notes'] ?? null,
            internalNotes: $validated['internal_notes'] ?? null,
            vehicle: $vehicle,
            travelToMinutes: CustomerObject::travelMinutesFor($customerObject, $validated)[0],
            travelFromMinutes: CustomerObject::travelMinutesFor($customerObject, $validated)[1],
            );
        } catch (JobLifecycleException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.jobs.manual.create')
            ->with('success', __('job.manual_created'));
    }
}
