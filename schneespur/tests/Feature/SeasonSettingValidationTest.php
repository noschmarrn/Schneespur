<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Die Regex \d{2}-\d{2} ließ „02-30" durch; Carbon wirft dabei nicht, sondern
 * läuft still auf den 2. März über — eine Pauschale zählte dann einen Monat
 * zuviel (1.2.1 Phase 4).
 */
class SeasonSettingValidationTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 200)]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function saveCompany(array $overrides)
    {
        $admin = User::where('email', 'season-admin@test.local')->first();
        if ($admin === null) {
            $admin = User::create(['name' => 'Admin', 'email' => 'season-admin@test.local', 'password' => Hash::make('x')]);
            $admin->assignRole('admin');
            $admin->dsgvo_informed_at = now();
            $admin->confirmed_version = 99;
            $admin->save();
        }

        return $this->actingAs($admin->fresh())->post(route('admin.settings.company.update'), array_merge([
            'company_name' => 'Winterdienst',
            'season_from' => '11-01',
            'season_to' => '03-31',
            'alert_overdue_hours' => 4,
            'default_locale' => 'de',
            'display_timezone' => 'Europe/Berlin',
        ], $overrides));
    }

    public static function invalid(): array
    {
        return [['02-30'], ['13-01'], ['00-10'], ['11-31'], ['04-31'], ['1-1']];
    }

    #[DataProvider('invalid')]
    public function test_impossible_dates_are_rejected(string $value): void
    {
        $this->saveCompany(['season_from' => $value])->assertSessionHasErrors('season_from');
        $this->saveCompany(['season_to' => $value])->assertSessionHasErrors('season_to');
    }

    public static function valid(): array
    {
        return [['02-29'], ['11-01'], ['12-31'], ['01-01']];
    }

    #[DataProvider('valid')]
    public function test_real_dates_are_accepted(string $value): void
    {
        $this->saveCompany(['season_from' => $value])->assertSessionHasNoErrors();
    }
}
