<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Bei Julian hatten alle zehn Objekte nur eine Adresse und damit nie Wetter.
 * Gespeichert wird jetzt mit automatisch gesuchten Koordinaten — aber nie
 * über eine von Hand gesetzte Kartennadel hinweg, und nie so, daß ein
 * Fehlschlag das Speichern verhindert.
 */
class ObjectAutoGeocodeTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private const HIT = [['lat' => '48.5665', 'lon' => '13.4312']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function admin(): User
    {
        $user = User::where('email', 'geo-admin@test.local')->first();
        if ($user) {
            return $user;
        }
        $user = User::create(['name' => 'Admin', 'email' => 'geo-admin@test.local', 'password' => Hash::make('x')]);
        $user->assignRole('admin');
        $user->dsgvo_informed_at = now();
        $user->confirmed_version = 99;
        $user->save();

        return $user->fresh();
    }

    private function store(array $fields)
    {
        $customer = Customer::firstOrCreate(['name' => 'Kunde']);

        return $this->actingAs($this->admin())->post(route('admin.customers.objects.store', $customer), array_merge([
            'name' => 'Objekt',
            'notify_recipients' => 'customer',
        ], $fields));
    }

    private function address(): array
    {
        return ['street' => 'Ludwigstraße 1', 'zip' => '94032', 'city' => 'Passau'];
    }

    public function test_store_fills_coordinates_from_address(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response(self::HIT, 200)]);

        $this->store($this->address())->assertSessionHas('success')->assertSessionMissing('warning');

        $object = CustomerObject::firstOrFail();
        $this->assertEqualsWithDelta(48.5665, (float) $object->lat, 0.00001);
        $this->assertEqualsWithDelta(13.4312, (float) $object->lon, 0.00001);
    }

    public function test_failed_lookup_still_saves_and_warns(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 500)]);

        $this->store($this->address())->assertSessionHas('warning', __('customer_object.geocode_auto_failed'));

        $this->assertNull(CustomerObject::firstOrFail()->lat);
    }

    public function test_timeout_still_saves(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->store($this->address())->assertSessionHas('warning', __('customer_object.geocode_auto_failed'));

        $this->assertSame(1, CustomerObject::count());
    }

    public function test_manual_coordinates_are_never_replaced(): void
    {
        Http::fake();

        $this->store($this->address() + ['lat' => '48.1', 'lon' => '13.1'])->assertSessionHasNoErrors();

        Http::assertNothingSent();
        $this->assertEqualsWithDelta(48.1, (float) CustomerObject::firstOrFail()->lat, 0.00001);
    }

    public function test_update_with_changed_address_keeps_existing_pin(): void
    {
        Http::fake();
        $customer = Customer::firstOrCreate(['name' => 'Kunde']);
        $object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Objekt', 'notify_recipients' => 'customer', 'lat' => 48.1, 'lon' => 13.1] + $this->address());

        $this->actingAs($this->admin())->put(route('admin.customers.objects.update', [$customer, $object]), [
            'name' => 'Objekt', 'notify_recipients' => 'customer', 'street' => 'Neue Straße 5', 'zip' => '94032', 'city' => 'Passau',
            'lat' => '48.1', 'lon' => '13.1',
        ])->assertSessionHasNoErrors();

        Http::assertNothingSent();
        $this->assertEqualsWithDelta(48.1, (float) $object->fresh()->lat, 0.00001);
    }

    public function test_no_address_no_lookup(): void
    {
        Http::fake();

        $this->store([])->assertSessionMissing('warning');

        Http::assertNothingSent();
    }

    public function test_update_fills_missing_coordinates(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response(self::HIT, 200)]);
        $customer = Customer::firstOrCreate(['name' => 'Kunde']);
        $object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Objekt', 'notify_recipients' => 'customer'] + $this->address());

        $this->actingAs($this->admin())->put(route('admin.customers.objects.update', [$customer, $object]), [
            'name' => 'Objekt', 'notify_recipients' => 'customer',
        ] + $this->address())->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(48.5665, (float) $object->fresh()->lat, 0.00001);
    }
}
