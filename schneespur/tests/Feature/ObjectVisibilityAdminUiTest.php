<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Setting;
use App\Models\User;
use App\Services\ObjectVisibility;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Die Bedienung der Fahrer-Zuweisung: Schalter unter Betrieb & Standort,
 * Häkchen am Objekt, „sieht alle Objekte" am Fahrer.
 */
class ObjectVisibilityAdminUiTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $admin;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 200)]);
        $this->admin = $this->user('ui-admin@test.local', UserRole::Admin);
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function user(string $email, UserRole $role): User
    {
        $u = User::create(['name' => 'U'.(++$this->n), 'email' => $email, 'password' => Hash::make('x')]);
        $u->role = $role;
        $u->dsgvo_informed_at = now();
        $u->confirmed_version = 99;
        $u->save();

        return $u->fresh();
    }

    private function companyPayload(array $overrides = []): array
    {
        return array_merge([
            'company_name' => 'Winterdienst', 'season_from' => '11-01', 'season_to' => '03-31',
            'alert_overdue_hours' => 4, 'default_locale' => 'de', 'display_timezone' => 'Europe/Berlin',
            'driver_object_restriction_present' => '1',
        ], $overrides);
    }

    public function test_setting_can_be_switched_on_and_off(): void
    {
        $this->actingAs($this->admin)->post(route('admin.settings.company.update'), $this->companyPayload(['driver_object_restriction' => '1']))
            ->assertSessionHasNoErrors();
        $this->assertTrue(app(ObjectVisibility::class)->isEnabled());

        // Leeres Kästchen schickt nichts — die _present-Marke macht daraus „aus".
        $this->actingAs($this->admin)->post(route('admin.settings.company.update'), $this->companyPayload())
            ->assertSessionHasNoErrors();
        $this->assertFalse(app(ObjectVisibility::class)->isEnabled());
    }

    public function test_settings_page_shows_unassigned_count(): void
    {
        $c = Customer::create(['name' => 'K']);
        $a = CustomerObject::create(['customer_id' => $c->id, 'name' => 'A', 'notify_recipients' => 'customer']);
        CustomerObject::create(['customer_id' => $c->id, 'name' => 'B', 'notify_recipients' => 'customer']);
        CustomerObject::create(['customer_id' => $c->id, 'name' => 'C', 'notify_recipients' => 'customer']);
        app(ObjectVisibility::class)->assign($this->user('d@test.local', UserRole::Driver), $a);

        $this->actingAs($this->admin)->get(route('admin.settings.company'))->assertOk()
            ->assertSee('name="driver_object_restriction"', false)
            ->assertSee(trans_choice('settings.driver_object_restriction_confirm', 2, ['count' => 2]));
    }

    public function test_object_form_saves_driver_assignments(): void
    {
        $d1 = $this->user('d1@test.local', UserRole::Driver);
        $d2 = $this->user('d2@test.local', UserRole::Driver);
        $c = Customer::create(['name' => 'K']);

        $this->actingAs($this->admin)->post(route('admin.customers.objects.store', $c), [
            'name' => 'Objekt', 'notify_recipients' => 'customer', 'driver_ids' => [$d1->id, $d2->id],
        ])->assertSessionHasNoErrors();
        $o = CustomerObject::firstOrFail();
        $this->assertEqualsCanonicalizing([$d1->id, $d2->id], $o->drivers()->pluck('users.id')->all());

        $this->actingAs($this->admin)->put(route('admin.customers.objects.update', [$c, $o]), [
            'name' => 'Objekt', 'notify_recipients' => 'customer', 'driver_ids' => [$d2->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame([$d2->id], $o->drivers()->pluck('users.id')->all());

        // Alle abgewählt: das Formular schickt nur die Marke.
        $this->actingAs($this->admin)->put(route('admin.customers.objects.update', [$c, $o]), [
            'name' => 'Objekt', 'notify_recipients' => 'customer', 'driver_ids_present' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, $o->drivers()->count());
    }

    public function test_non_driver_ids_are_ignored(): void
    {
        $c = Customer::create(['name' => 'K']);

        $this->actingAs($this->admin)->post(route('admin.customers.objects.store', $c), [
            'name' => 'Objekt', 'notify_recipients' => 'customer', 'driver_ids' => [$this->admin->id],
        ]);

        $this->assertSame(0, CustomerObject::firstOrFail()->drivers()->count());
    }

    public function test_object_form_lists_drivers_and_hint_when_off(): void
    {
        $this->user('d@test.local', UserRole::Driver);
        $c = Customer::create(['name' => 'K']);

        $this->actingAs($this->admin)->get(route('admin.customers.objects.create', $c))->assertOk()
            ->assertSee('name="driver_ids[]"', false)
            ->assertSee(__('customer_object.drivers_restriction_off_hint'));
    }

    public function test_object_list_shows_drivers_only_when_enabled(): void
    {
        $d = $this->user('anna@test.local', UserRole::Driver);
        $c = Customer::create(['name' => 'K']);
        $o = CustomerObject::create(['customer_id' => $c->id, 'name' => 'A', 'notify_recipients' => 'customer']);
        CustomerObject::create(['customer_id' => $c->id, 'name' => 'B', 'notify_recipients' => 'customer']);
        app(ObjectVisibility::class)->assign($d, $o);

        // „Fahrer" steht auch in der Navigation — geprüft wird der Spalteninhalt.
        $this->actingAs($this->admin)->get(route('admin.customers.objects.index', $c))
            ->assertDontSee(__('customer_object.no_driver_assigned'))
            ->assertDontSee($d->name);

        Setting::set(ObjectVisibility::SETTING, '1');
        $this->actingAs($this->admin)->get(route('admin.customers.objects.index', $c))
            ->assertSee(__('customer_object.col_drivers'))
            ->assertSee($d->name)
            ->assertSee(__('customer_object.no_driver_assigned'));
    }

    public function test_driver_form_saves_sees_all_flag(): void
    {
        $d = $this->user('d@test.local', UserRole::Driver);

        $this->actingAs($this->admin)->put(route('admin.drivers.update', $d), [
            'name' => $d->name, 'email' => $d->email, 'sees_all_objects' => '1', 'sees_all_objects_present' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertTrue($d->fresh()->sees_all_objects);

        $this->actingAs($this->admin)->put(route('admin.drivers.update', $d), [
            'name' => $d->name, 'email' => $d->email, 'sees_all_objects_present' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertFalse($d->fresh()->sees_all_objects);
    }

    public function test_driver_edit_lists_assigned_objects(): void
    {
        $d = $this->user('d@test.local', UserRole::Driver);
        $c = Customer::create(['name' => 'K']);
        $o = CustomerObject::create(['customer_id' => $c->id, 'name' => 'Filiale Innstadt', 'notify_recipients' => 'customer']);
        app(ObjectVisibility::class)->assign($d, $o);

        $this->actingAs($this->admin)->get(route('admin.drivers.edit', $d))->assertOk()
            ->assertSee('name="sees_all_objects"', false)
            ->assertSee('Filiale Innstadt')
            ->assertSee(route('admin.customers.objects.edit', [$c, $o]), false);
    }
}
