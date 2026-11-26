<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\SeasonService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Der Knopf „Saison" rechnete fest 1. Okt bis 30. Apr — unabhängig von der
 * Saison unter Betrieb & Standort.
 */
class DateRangePresetsSeasonTest extends TestCase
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

    public function test_component_receives_season_bounds(): void
    {
        Setting::set('season_from', '12-01');
        Setting::set('season_to', '02-28');
        $season = app(SeasonService::class)->currentOrLastSeason();

        $admin = User::create(['name' => 'Admin', 'email' => 'preset-admin@test.local', 'password' => Hash::make('x')]);
        $admin->assignRole('admin');
        $admin->dsgvo_informed_at = now();
        $admin->confirmed_version = 99;
        $admin->save();

        $this->actingAs($admin->fresh())->get(route('admin.jobs.index'))
            ->assertOk()
            ->assertSee("'".$season->start->format('Y-m-d')."', '".$season->end->format('Y-m-d')."')", false);
    }
}
