<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ObjectVisibility;
use App\Models\User;
use App\Http\Requests\Admin\StoreCustomerObjectRequest;
use App\Http\Requests\Admin\UpdateCustomerObjectRequest;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Services\GeocodingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class CustomerObjectController extends Controller
{
    public function index(Customer $customer): View
    {
        Gate::authorize('customers.view');

        $objects = $customer->objects()->with('drivers')->orderBy('name')->get();

        return view('admin.customer_objects.index', compact('customer', 'objects'));
    }

    public function create(Customer $customer): View
    {
        Gate::authorize('customers.view');

        return view('admin.customer_objects.create', ['customer' => $customer, 'drivers' => User::drivers()->orderBy('name')->get()]);
    }

    public function store(StoreCustomerObjectRequest $request, Customer $customer): RedirectResponse
    {
        Gate::authorize('customers.edit');

        $object = DB::transaction(function () use ($request, $customer) {
            $object = $customer->objects()->create(\Illuminate\Support\Arr::except($request->validated(), ['driver_ids', 'driver_ids_present']));
            $this->syncDrivers($request, $object);
            $object->syncPrices($request->priceRows());

            return $object;
        });

        return $this->withGeocodeWarning($object, redirect()
            ->route('admin.customers.objects.index', $customer)
            ->with('success', __('customer_object.flash_created', ['name' => $object->name])));
    }

    public function edit(Customer $customer, CustomerObject $object): View
    {
        Gate::authorize('customers.view');

        return view('admin.customer_objects.edit', ['customer' => $customer, 'object' => $object, 'drivers' => User::drivers()->orderBy('name')->get()]);
    }

    public function update(UpdateCustomerObjectRequest $request, Customer $customer, CustomerObject $object): RedirectResponse
    {
        Gate::authorize('customers.edit');

        DB::transaction(function () use ($request, $object): void {
            $object->update(\Illuminate\Support\Arr::except($request->validated(), ['driver_ids', 'driver_ids_present']));
            $this->syncDrivers($request, $object);
            $object->syncPrices($request->priceRows());
        });

        return $this->withGeocodeWarning($object, redirect()
            ->route('admin.customers.objects.index', $customer)
            ->with('success', __('customer_object.flash_updated', ['name' => $object->name])));
    }

    public function destroy(Customer $customer, CustomerObject $object): RedirectResponse
    {
        Gate::authorize('customers.delete');

        if ($object->serviceJobs()->exists()) {
            return redirect()
                ->route('admin.customers.objects.index', $customer)
                ->with('error', __('customer_object.flash_delete_has_jobs', ['name' => $object->name]));
        }

        $name = $object->name;
        $object->delete();

        return redirect()
            ->route('admin.customers.objects.index', $customer)
            ->with('success', __('customer_object.flash_deleted', ['name' => $name]));
    }

    /**
     * Ohne Koordinaten gibt es kein Wetter im Nachweis (bei Julian traf das
     * alle zehn Objekte). Gesucht wird nur, wenn beide Werte fehlen und eine
     * Adresse da ist — eine von Hand gesetzte Kartennadel bleibt immer, auch
     * bei geänderter Adresse. Der Netzaufruf liegt bewußt außerhalb der
     * Speicher-Transaktion; ein Fehlschlag verhindert das Speichern nie.
     */
    private function withGeocodeWarning(CustomerObject $object, RedirectResponse $redirect): RedirectResponse
    {
        return $this->fillMissingCoordinates($object) === false
            ? $redirect->with('warning', __('customer_object.geocode_auto_failed'))
            : $redirect;
    }

    /**
     * @return bool|null null = nicht versucht, true = gefunden, false = nichts gefunden
     */
    private function fillMissingCoordinates(CustomerObject $object): ?bool
    {
        if ($object->lat !== null && $object->lon !== null) {
            return null;
        }

        if (trim((string) $object->street) === '' && trim((string) $object->city) === '') {
            return null;
        }

        $coordinates = app(GeocodingService::class)->resolve(
            (string) $object->street,
            (string) $object->zip,
            (string) $object->city,
            $object->state,
        );

        if ($coordinates === null) {
            return false;
        }

        $object->update(['lat' => $coordinates['lat'], 'lon' => $coordinates['lon']]);

        return true;
    }

    /**
     * Zuweisung der Fahrer übernehmen. Das Formular schickt die Marke
     * driver_ids_present mit; ohne Häkchen kommt sonst gar nichts und
     * „alle abgewählt" wäre von „Feld fehlt" nicht zu unterscheiden.
     * Nur Benutzer mit Fahrerrolle werden übernommen.
     */
    private function syncDrivers(\Illuminate\Foundation\Http\FormRequest $request, CustomerObject $object): void
    {
        if (! $request->has('driver_ids') && ! $request->has('driver_ids_present')) {
            return;
        }

        $ids = User::drivers()->whereIn('users.id', (array) $request->validated('driver_ids', []))->pluck('users.id')->all();

        app(ObjectVisibility::class)->syncDrivers($object, $ids);
    }
}
