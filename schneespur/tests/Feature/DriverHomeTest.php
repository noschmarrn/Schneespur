<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\DriverHome;
use App\Services\Weather\WeatherProviderRegistry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class DriverHomeTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Carbon::setTestNow('2026-12-20 15:00:00');
        $this->driver = $this->user('Anton Huber', UserRole::Driver);
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function user(string $name, UserRole $role): User
    {
        $user = User::create(['name' => $name, 'email' => md5($name).'@test.local', 'password' => 'x']);
        $user->forceFill(['role' => $role, 'dsgvo_informed_at' => now(), 'confirmed_version' => 99, 'sees_all_objects' => true])->save();
        if ($role === UserRole::Admin) {
            $user->assignRole('admin');
        }

        return $user->fresh();
    }

    private function customer(string $name): CustomerObject
    {
        return CustomerObject::create(['customer_id' => Customer::create(['name' => $name])->id, 'name' => 'Hof']);
    }

    private function shift(string $start, ?string $end, array $jobs = [], ?User $driver = null): void
    {
        $driver ??= $this->driver;
        $shift = WorkShift::create(['user_id' => $driver->id, 'started_at' => $start, 'ended_at' => $end]);
        foreach ($jobs as [$object, $at]) {
            Job::create(['work_shift_id' => $shift->id, 'user_id' => $driver->id, 'customer_id' => $object->customer_id, 'customer_object_id' => $object->id,
                'type' => 'raumen', 'started_at' => $at, 'ended_at' => Carbon::parse($at)->addMinutes(10)]);
        }
    }

    public function test_the_last_customers_of_the_driver_come_first_and_the_rest_stays_sorted_by_name(): void
    {
        [$a, $b, $c, $d, $e] = array_map($this->customer(...), ['Anger', 'Berg', 'Chor', 'Dorf', 'Esche']);
        $this->shift('2026-12-19 05:00:00', '2026-12-19 08:00:00', [[$d, '2026-12-19 05:10:00'], [$e, '2026-12-19 06:00:00'], [$d, '2026-12-19 07:00:00']]);
        $this->shift('2026-11-01 05:00:00', '2026-11-01 08:00:00', [[$c, '2026-11-01 05:10:00']]);
        $this->shift('2026-12-20 05:00:00', '2026-12-20 08:00:00', [[$b, '2026-12-20 05:10:00']], $this->user('Lena', UserRole::Driver));

        $this->actingAs($this->driver)->get('/driver')->assertOk()
            ->assertViewHas('customers', fn ($customers) => $customers->pluck('name')->all() === ['Dorf', 'Esche', 'Anger', 'Berg', 'Chor']);
    }

    public function test_after_the_shift_the_driver_sees_jobs_and_working_time_of_the_day(): void
    {
        $object = $this->customer('Anger');
        $this->shift('2026-12-20 04:00:00', '2026-12-20 06:00:00', [[$object, '2026-12-20 04:10:00'], [$object, '2026-12-20 05:00:00']]);
        $this->shift('2026-12-20 12:00:00', '2026-12-20 13:30:00', [[$object, '2026-12-20 12:10:00']]);

        $closing = app(DriverHome::class)->dayClosing($this->driver);

        $this->assertSame('3 Einsätze, 3:30 h Arbeitszeit. Gute Heimfahrt!', $closing['text']);
        $this->actingAs($this->driver)->get('/driver')->assertSee('Guten Morgen, Anton')->assertSee('Gute Heimfahrt');
    }

    public function test_a_shift_over_midnight_counts_as_a_whole_and_yesterday_shows_nothing(): void
    {
        $home = app(DriverHome::class);
        $object = $this->customer('Anger');
        $this->shift('2026-12-18 12:00:00', '2026-12-18 13:00:00');
        $this->assertNull($home->dayClosing($this->driver));

        $this->shift('2026-12-19 20:00:00', '2026-12-20 02:00:00', [[$object, '2026-12-19 21:00:00']]);
        $this->assertSame('1 Einsatz, 6:00 h Arbeitszeit. Gute Heimfahrt!', $home->dayClosing($this->driver)['text']);

        // Eine zweite Schicht am selben Tag lässt die Nachtschicht nicht verschwinden.
        $this->shift('2026-12-20 04:00:00', '2026-12-20 07:00:00', [[$object, '2026-12-20 05:00:00']]);
        $this->assertSame('2 Einsätze, 9:00 h Arbeitszeit. Gute Heimfahrt!', $home->dayClosing($this->driver)['text']);
    }

    public function test_the_driver_view_shows_stored_weather_but_never_asks_for_it(): void
    {
        Http::preventStrayRequests();
        Setting::set('company_lat', '48.5');
        Setting::set('company_lon', '13.4');
        $home = app(DriverHome::class);
        $this->assertNull($home->weather());

        Cache::put('weather_forecast_'.app(WeatherProviderRegistry::class)->activeSlug(), ['temperature' => -2.5, 'label' => 'Schneefall'], 60);
        $this->assertSame('-2,5 °C, Schneefall', $home->weather());
    }

    public function test_company_name_replaces_the_software_name_for_office_and_driver(): void
    {
        $admin = $this->user('Chefin', UserRole::Admin);
        $this->actingAs($admin)->get('/admin/dashboard')->assertOk()->assertDontSee('Winterdienst Muster');

        Setting::set('company_name', 'Winterdienst Muster');
        $this->get('/admin/dashboard')->assertSee('Winterdienst Muster')
            ->assertSee('href="'.route('admin.customers.index').'" class="block', false)
            ->assertSee('href="'.route('admin.drivers.index').'" class="block', false)
            ->assertSee('href="'.route('admin.vehicles.index').'" class="block', false);
        $this->actingAs($this->driver)->get('/driver')->assertSee('Winterdienst Muster');
    }

    public function test_delete_dialogs_show_plain_text(): void
    {
        $this->customer('Anger <3 Sohn');
        $this->actingAs($this->user('Chefin', UserRole::Admin))->get(route('admin.customers.index'))
            ->assertSee('Kunde Anger &lt;3 Sohn wirklich löschen?', false)->assertDontSee('&lt;strong&gt;', false);
    }

    public function test_no_page_loads_a_font_from_another_server(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $this->assertDoesNotMatchRegularExpression('~fonts\.(bunny|googleapis)~', file_get_contents($file), $file);
        }
    }
}
