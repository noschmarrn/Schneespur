<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DriverPhoneBatteryTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $lockFile = storage_path('app/installed.lock');
        if (! file_exists($lockFile)) {
            @mkdir(dirname($lockFile), 0755, true);
            file_put_contents($lockFile, 'test');
        }
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/installed.lock'));
        parent::tearDown();
    }

    private function driver(): User
    {
        $user = User::create([
            'name' => 'Fahrer',
            'email' => 'fahrer@test.local',
            'password' => Hash::make('password'),
            'owntracks_username' => 'driver-ot',
        ]);
        $user->role = UserRole::Driver;
        $user->owntracks_password_hash = Hash::make('secret');
        $user->dsgvo_informed_at = now();
        $user->confirmed_version = 99;
        $user->save();

        return $user->fresh();
    }

    private function ping(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', '/api/owntracks', [], [], [], [
            'PHP_AUTH_USER' => 'driver-ot',
            'PHP_AUTH_PW' => 'secret',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(array_merge([
            '_type' => 'location', 'lat' => 48.5, 'lon' => 13.4, 'tst' => 1719500000,
        ], $extra)));
    }

    public function test_owntracks_ping_caches_battery_without_active_job(): void
    {
        $user = $this->driver();

        $this->ping(['batt' => 37])->assertOk();

        $this->assertSame(37, Cache::get('driver_battery:'.$user->id)['level']);
        $this->assertSame(1719500000, Cache::get('driver_battery:'.$user->id)['at']);
    }

    public function test_owntracks_ping_without_batt_leaves_cache_untouched(): void
    {
        $user = $this->driver();
        Cache::put('driver_battery:'.$user->id, ['level' => 50, 'at' => 1], 3600);

        $this->ping()->assertOk();

        $this->assertSame(50, Cache::get('driver_battery:'.$user->id)['level']);
    }

    public function test_owntracks_unknown_battery_minus_one_leaves_cache_untouched(): void
    {
        $user = $this->driver();
        $this->ping(['batt' => -1])->assertOk();
        $this->assertNull(Cache::get('driver_battery:'.$user->id));

        Cache::put('driver_battery:'.$user->id, ['level' => 50, 'at' => 1], 3600);
        $this->ping(['batt' => -1])->assertOk();
        $this->ping(['batt' => 101])->assertOk();
        $this->assertSame(50, Cache::get('driver_battery:'.$user->id)['level']);
    }

    public function test_older_ping_does_not_overwrite_newer_value(): void
    {
        $user = $this->driver();
        $newer = now()->subMinutes(2)->timestamp;
        Cache::put('driver_battery:'.$user->id, ['level' => 30, 'at' => $newer], 3600);

        $this->ping(['batt' => 80, 'tst' => $newer - 600])->assertOk();
        $this->assertSame(30, Cache::get('driver_battery:'.$user->id)['level']);

        $this->ping(['batt' => 25, 'tst' => time() + 99999])->assertOk();
        $this->assertLessThanOrEqual(time(), Cache::get('driver_battery:'.$user->id)['at']);
        $this->assertSame(25, Cache::get('driver_battery:'.$user->id)['level']);
    }

    public function test_active_returns_fresh_battery(): void
    {
        $user = $this->driver();
        Cache::put('driver_battery:'.$user->id, ['level' => 18, 'at' => now()->subMinutes(5)->timestamp], 3600);

        $this->actingAs($user)->getJson('/driver/job/active')
            ->assertOk()
            ->assertJsonPath('phone_battery.level', 18);
    }

    public function test_active_returns_null_for_stale_battery(): void
    {
        $user = $this->driver();
        Cache::put('driver_battery:'.$user->id, ['level' => 18, 'at' => now()->subMinutes(31)->timestamp], 3600);

        $this->actingAs($user)->getJson('/driver/job/active')
            ->assertOk()
            ->assertJsonPath('phone_battery', null);
    }

    public function test_active_returns_null_without_battery(): void
    {
        $this->actingAs($this->driver())->getJson('/driver/job/active')
            ->assertOk()
            ->assertJsonPath('phone_battery', null);
    }

    public function test_dashboard_contains_battery_banner_text_key(): void
    {
        $this->actingAs($this->driver())->get('/driver')
            ->assertOk()
            ->assertSee('Handy-Akku (OwnTracks)', false);
    }
}
