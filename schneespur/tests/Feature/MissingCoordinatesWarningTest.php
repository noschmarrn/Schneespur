<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Eine fehlende Koordinate ließ das Wetter lautlos ausfallen. Liste und
 * Dashboard sagen es jetzt.
 */
class MissingCoordinatesWarningTest extends TestCase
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
        $user = User::create(['name' => 'Admin', 'email' => 'coords-admin@test.local', 'password' => Hash::make('x')]);
        $user->assignRole('admin');
        $user->dsgvo_informed_at = now();
        $user->confirmed_version = 99;
        $user->save();

        return $user->fresh();
    }

    private function object(Customer $c, string $name, bool $withCoordinates): CustomerObject
    {
        return CustomerObject::create(['customer_id' => $c->id, 'name' => $name, 'notify_recipients' => 'customer']
            + ($withCoordinates ? ['lat' => 48.5, 'lon' => 13.4] : []));
    }

    public function test_list_flags_object_without_coordinates(): void
    {
        $c = Customer::create(['name' => 'Kunde']);
        $this->object($c, 'Mit', true);
        $this->object($c, 'Ohne', false);

        $html = $this->actingAs($this->admin())->get(route('admin.customers.objects.index', $c))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, __('customer_object.no_coordinates_badge')));
    }

    public function test_dashboard_shows_count_and_links(): void
    {
        $c = Customer::create(['name' => 'Kunde']);
        $objects = [$this->object($c, 'A', false), $this->object($c, 'B', false), $this->object($c, 'C', false)];
        $this->object($c, 'D', true);

        $response = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk();

        $response->assertSee(trans_choice('dashboard.missing_coordinates_title', 3, ['count' => 3]));
        foreach ($objects as $o) {
            $response->assertSee(route('admin.customers.objects.edit', [$c, $o]), false);
        }
    }

    public function test_dashboard_hides_widget_when_all_have_coordinates(): void
    {
        $c = Customer::create(['name' => 'Kunde']);
        $this->object($c, 'A', true);

        $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee(__('dashboard.missing_coordinates_text'));
    }
}
