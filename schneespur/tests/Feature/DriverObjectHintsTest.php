<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\User;
use App\Services\JobLifecycleService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Die Hinweise lagen immer am Objekt und erreichten den Fahrer nie. Geprüft
 * wird die gerenderte Seite, nicht ein Dienst: der Defekt war, daß kein View
 * die Daten las.
 */
class DriverObjectHintsTest extends TestCase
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

    private function driver(): User
    {
        $user = User::create([
            'name' => 'Driver User',
            'email' => 'hints-driver@test.local',
            'password' => Hash::make('password'),
        ]);
        $user->role = UserRole::Driver;
        $user->dsgvo_informed_at = now();
        $user->confirmed_version = 99;
        $user->save();

        return $user->fresh();
    }

    private function object(array $overrides = []): CustomerObject
    {
        $customer = Customer::create(['name' => 'Hausverwaltung Donaublick']);

        return CustomerObject::create(array_merge([
            'customer_id' => $customer->id,
            'name' => 'Wohnanlage',
            'access_notes' => 'Hoftor Schlüssel Nr. 14, Torcode 2408',
            'site_notes' => 'Kein Salz auf dem Innenhofpflaster',
            'salt_policy' => 'forbidden',
            'plow_threshold_value' => 5,
            'plow_threshold_unit' => 'cm',
        ], $overrides));
    }

    public function test_the_embedded_object_list_carries_the_four_hint_fields(): void
    {
        $this->object();

        $response = $this->actingAs($this->driver())->get(route('driver.home'));

        $response->assertOk();
        $response->assertSee('Torcode 2408', false);
        $response->assertSee('Kein Salz auf dem Innenhofpflaster', false);
        $response->assertSee('"salt_policy":"forbidden"', false);
        $response->assertSee('"plow_threshold":'.json_encode(format_snow_depth(5.0), 15), false);
    }

    public function test_an_object_without_a_threshold_embeds_null_not_a_zero(): void
    {
        $this->object(['plow_threshold_value' => null, 'plow_threshold_unit' => null]);

        $response = $this->actingAs($this->driver())->get(route('driver.home'));

        $response->assertSee('"plow_threshold":null', false);
    }

    /**
     * Der Kasten steht an zwei Stellen. Ein Kunde mit nur einem Objekt hat
     * keinen Objekt-Auswähler — der Kasten hängt deshalb an selectedHints,
     * nicht am Auswähler.
     */
    public function test_the_hint_box_is_rendered_before_the_start_and_in_the_running_job(): void
    {
        $this->object();

        $response = $this->actingAs($this->driver())->get(route('driver.home'));

        $response->assertSee('data-object-hints="selectedHints"', false);
        $response->assertSee('data-object-hints="activeHints"', false);
        $response->assertSee(__('driver.hints_title'));
        $response->assertSee(__('driver.hints_no_salt'));
    }

    public function test_the_active_job_names_its_object_so_the_box_can_find_the_hints(): void
    {
        $object = $this->object();
        $driver = $this->driver();

        $service = app(JobLifecycleService::class);
        $service->startShift($driver);
        $service->startJob($driver, $object, 'raumen');

        $this->actingAs($driver)
            ->getJson(route('driver.job.active'))
            ->assertOk()
            ->assertJsonPath('job.object_id', $object->id);
    }

    /**
     * /dashboard fällt für einen Benutzer ohne Rolle in dieselbe Ansicht wie
     * der Fahrer. Seit die Ansicht die Objekthinweise (Torcodes) einbettet,
     * darf dieser Zweig keinerlei Kunden- oder Objektdaten mehr liefern.
     */
    public function test_a_user_without_a_role_gets_no_customer_or_site_data_on_the_dashboard(): void
    {
        $customer = Customer::create(['name' => 'Hausverwaltung Rollenlos']);
        CustomerObject::create([
            'customer_id' => $customer->id,
            'name' => 'Wohnanlage Rollenlos',
            'street' => 'Geheimgasse 17',
            'access_notes' => 'Hoftor Torcode 2408',
            'site_notes' => 'Kein Salz auf dem Innenhofpflaster',
        ]);

        $nobody = User::create([
            'name' => 'Nobody',
            'email' => 'hints-nobody@test.local',
            'password' => Hash::make('password'),
        ]);
        $nobody->dsgvo_informed_at = now();
        $nobody->confirmed_version = 99;
        $nobody->save();
        $nobody = $nobody->fresh();

        $this->assertFalse($nobody->isAdmin());
        $this->assertFalse($nobody->isDriver());

        $response = $this->actingAs($nobody)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('Torcode 2408', false);
        $response->assertDontSee('Kein Salz auf dem Innenhofpflaster', false);
        $response->assertDontSee('Hausverwaltung Rollenlos', false);
        $response->assertDontSee('Wohnanlage Rollenlos', false);
        $response->assertDontSee('Geheimgasse 17', false);

        // Gegenprobe: dieselben Daten sind für einen echten Fahrer da.
        $driverResponse = $this->actingAs($this->driver())->get(route('driver.home'));
        $driverResponse->assertOk();
        $driverResponse->assertSee('Torcode 2408', false);
        $driverResponse->assertSee('Hausverwaltung Rollenlos', false);
        $driverResponse->assertSee('Geheimgasse 17', false);
    }

    public function test_a_site_without_salt_information_embeds_null(): void
    {
        $this->object(['salt_policy' => null]);

        $this->actingAs($this->driver())->get(route('driver.home'))
            ->assertOk()
            ->assertSee('"salt_policy":null', false)
            ->assertDontSee('salt_enabled', false);
    }

    /**
     * Die alte Regel zeigte die Salz-Zeile nur, wenn irgendein Objekt Salz
     * hatte — dann aber an allen anderen rot. Jetzt gilt nur die Angabe am
     * Objekt selbst.
     */
    public function test_a_forbidden_site_shows_forbidden_even_when_no_site_allows_salt(): void
    {
        $this->object(['salt_policy' => 'forbidden']);

        $this->actingAs($this->driver())->get(route('driver.home'))
            ->assertOk()
            ->assertSee('"salt_policy":"forbidden"', false)
            ->assertDontSee('"salt_policy":"allowed"', false);
    }

    public function test_an_allowed_site_embeds_allowed(): void
    {
        $this->object(['salt_policy' => 'allowed']);

        $this->actingAs($this->driver())->get(route('driver.home'))
            ->assertOk()
            ->assertSee('"salt_policy":"allowed"', false);
    }

    public function test_the_hint_box_is_only_shown_when_there_is_something_to_show(): void
    {
        $this->object();

        $this->actingAs($this->driver())->get(route('driver.home'))
            ->assertSee('x-show="hasHints(selectedHints)"', false)
            ->assertSee('x-show="hasHints(activeHints)"', false)
            ->assertSee('hasHints(h)', false);
    }
}
