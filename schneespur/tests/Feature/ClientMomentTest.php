<?php

namespace Tests\Feature;

use App\Support\ClientMoment;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Die Geräteuhr ist die einzige Quelle für „wann hat der Fahrer offline
 * gedrückt" — aber keine vertrauenswürdige. Grobe Fehler fallen auf die
 * Serverzeit zurück, die Reihenfolge kippt nie.
 */
class ClientMomentTest extends TestCase
{
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-11-26 10:00:00');
    }

    private function ms(string $at): int
    {
        return Carbon::parse($at)->getTimestampMs();
    }

    public function test_missing_value_is_now(): void
    {
        $this->assertTrue(ClientMoment::resolve(null, null, $this->now)->equalTo($this->now));
    }

    public function test_garbage_is_now(): void
    {
        $this->assertTrue(ClientMoment::resolve('abc', null, $this->now)->equalTo($this->now));
        $this->assertTrue(ClientMoment::resolve(0, null, $this->now)->equalTo($this->now));
        $this->assertTrue(ClientMoment::resolve(-5, null, $this->now)->equalTo($this->now));
    }

    public function test_future_is_now(): void
    {
        $this->assertTrue(ClientMoment::resolve($this->ms('2026-11-26 11:00:00'), null, $this->now)->equalTo($this->now));
    }

    public function test_older_than_a_day_is_now(): void
    {
        $this->assertTrue(ClientMoment::resolve($this->ms('2026-11-25 09:00:00'), null, $this->now)->equalTo($this->now));
    }

    public function test_plausible_value_is_kept(): void
    {
        $this->assertSame('2026-11-26 08:00:00', ClientMoment::resolve($this->ms('2026-11-26 08:00:00'), null, $this->now)->format('Y-m-d H:i:s'));
    }

    public function test_numeric_string_is_accepted(): void
    {
        $this->assertSame('2026-11-26 08:00:00', ClientMoment::resolve((string) $this->ms('2026-11-26 08:00:00'), null, $this->now)->format('Y-m-d H:i:s'));
    }

    public function test_value_before_lower_bound_is_raised(): void
    {
        $bound = Carbon::parse('2026-11-26 09:00:00');

        $this->assertTrue(ClientMoment::resolve($this->ms('2026-11-26 08:00:00'), $bound, $this->now)->equalTo($bound));
    }

    /** Michael 2026-11-26: beim Einsatzende Gerätezeit auch nach >24 h, solange ≥ Einsatzbeginn. */
    public function test_old_value_is_accepted_with_lower_bound_when_allowed(): void
    {
        $bound = Carbon::parse('2026-11-25 03:00:00');
        $device = $this->ms('2026-11-25 04:00:00');

        $this->assertSame('2026-11-25 04:00:00', ClientMoment::resolve($device, $bound, $this->now, true)->format('Y-m-d H:i:s'));
        $this->assertTrue(ClientMoment::resolve($device, $bound, $this->now)->equalTo($this->now));
        $this->assertTrue(ClientMoment::resolve($device, null, $this->now, true)->equalTo($this->now));
    }
}
