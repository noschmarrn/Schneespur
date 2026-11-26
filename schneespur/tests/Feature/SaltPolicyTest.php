<?php

namespace Tests\Feature;

use App\Enums\SaltPolicy;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Salz am Objekt hat drei Werte. „Nicht angegeben" ist die Vorgabe und darf
 * dem Fahrer nichts anzeigen — das alte Häkchen konnte das nicht ausdrücken.
 */
class SaltPolicyTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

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
        $user = User::create(['name' => 'Admin', 'email' => 'salt-admin@test.local', 'password' => Hash::make('x')]);
        $user->assignRole('admin');
        $user->dsgvo_informed_at = now();
        $user->confirmed_version = 99;
        $user->save();

        return $user->fresh();
    }

    private function store(Customer $customer, mixed $policy)
    {
        return $this->actingAs($this->admin())->post(route('admin.customers.objects.store', $customer), [
            'name' => 'Objekt '.json_encode($policy),
            'notify_recipients' => 'customer',
            'salt_policy' => $policy,
        ]);
    }

    public function test_form_stores_each_policy(): void
    {
        $customer = Customer::create(['name' => 'Kunde']);

        foreach (['allowed' => SaltPolicy::Allowed, 'forbidden' => SaltPolicy::Forbidden, '' => null] as $input => $expected) {
            CustomerObject::query()->delete();
            User::query()->delete();

            $this->store($customer, $input)->assertSessionHasNoErrors();

            $object = CustomerObject::firstOrFail();
            $this->assertSame($expected, $object->salt_policy, 'Eingabe '.json_encode($input));
            $this->assertNull(
                $input === '' ? \Illuminate\Support\Facades\DB::table('customer_objects')->where('id', $object->id)->value('salt_policy') : null,
                'Leere Auswahl muß NULL speichern, nicht einen leeren Text',
            );
        }
    }

    public function test_invalid_policy_is_rejected(): void
    {
        $customer = Customer::create(['name' => 'Kunde']);

        $this->store($customer, 'maybe')->assertSessionHasErrors('salt_policy');
        $this->assertSame(0, CustomerObject::count());
    }

    public function test_form_renders_three_options(): void
    {
        $customer = Customer::create(['name' => 'Kunde']);

        $this->actingAs($this->admin())->get(route('admin.customers.objects.create', $customer))
            ->assertOk()
            ->assertSee('name="salt_policy"', false)
            ->assertSee('value=""', false)
            ->assertSee('value="allowed"', false)
            ->assertSee('value="forbidden"', false)
            ->assertDontSee('salt_enabled', false);
    }
}
