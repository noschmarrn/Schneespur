<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Support\LocalDay;
use App\Support\Timezones;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Lokale Kalendertage → halboffene UTC-Intervalle [start, endExclusive).
 */
class LocalDayTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function zone(string $tz): void
    {
        Setting::set('display_timezone', $tz);
        Timezones::apply();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function utc(Carbon $c): string
    {
        return $c->copy()->utc()->format('Y-m-d H:i');
    }

    public function test_chicago_day(): void
    {
        $this->zone('America/Chicago');

        $this->assertSame('2026-01-31 06:00', $this->utc(LocalDay::startUtc('2026-01-31')));
        $this->assertSame('2026-02-01 06:00', $this->utc(LocalDay::endExclusiveUtc('2026-01-31')));
    }

    public function test_berlin_winter_day(): void
    {
        $this->zone('Europe/Berlin');

        $this->assertSame('2026-01-30 23:00', $this->utc(LocalDay::startUtc('2026-01-31')));
    }

    public function test_dst_day_has_23_hours(): void
    {
        $this->zone('America/Chicago');

        $this->assertSame(23.0, LocalDay::startUtc('2026-03-08')->diffInHours(LocalDay::endExclusiveUtc('2026-03-08')));
    }

    public function test_range_ignores_empty_and_invalid(): void
    {
        $this->zone('America/Chicago');

        $this->assertSame([null, null], LocalDay::range('', null));
        [$from, $to] = LocalDay::range('2026-02-30', '2026-03-01');
        $this->assertNull($from);
        $this->assertSame('2026-03-02 06:00', $this->utc($to));
    }

    public function test_invalid_string_throws_for_direct_calls(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LocalDay::startUtc('gestern');
    }

    public function test_today_is_local(): void
    {
        $this->zone('America/Chicago');
        Carbon::setTestNow(Carbon::parse('2026-02-01 03:00:00', 'UTC'));

        $this->assertSame('2026-01-31', LocalDay::today()->format('Y-m-d'));
    }

    public function test_local_date_of_a_moment(): void
    {
        $this->zone('America/Chicago');

        $this->assertSame('2026-01-31', LocalDay::localDate(Carbon::parse('2026-02-01 02:00:00', 'UTC')));
    }
}
