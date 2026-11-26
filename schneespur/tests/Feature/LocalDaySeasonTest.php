<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\SeasonService;
use App\Support\Timezones;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Chicago, Saison 11-01 bis 03-31: am 31.03. um 22:00 lokal (01.04. 03:00
 * UTC) läuft die Saison noch.
 */
class LocalDaySeasonTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('display_timezone', 'America/Chicago');
        Timezones::apply();
        Setting::set('season_from', '11-01');
        Setting::set('season_to', '03-31');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_season_is_still_running_on_the_local_last_evening(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-04-01 03:00:00', 'UTC'));

        $season = app(SeasonService::class)->currentOrLastSeason();

        $this->assertSame('2025-11-01', $season->start->format('Y-m-d'));
        $this->assertSame('2026-03-31', $season->end->format('Y-m-d'));
        $this->assertTrue($season->isCurrent);
    }

    public function test_season_starts_on_the_local_first_morning(): void
    {
        // 01.11. 04:00 UTC = 31.10. 23:00 lokal: noch keine neue Saison.
        Carbon::setTestNow(Carbon::parse('2026-11-01 04:00:00', 'UTC'));

        $season = app(SeasonService::class)->currentOrLastSeason();

        $this->assertSame('2025-11-01', $season->start->format('Y-m-d'));
    }
}
