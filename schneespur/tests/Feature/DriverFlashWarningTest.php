<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Die Fahrer-Meldung kannte nur success und error — eine Warnung (z. B.
 * „Koordinaten fehlen") rendert sie gar nicht.
 */
class DriverFlashWarningTest extends TestCase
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
        $user = User::create(['name' => 'Fahrer', 'email' => 'warn-driver@test.local', 'password' => Hash::make('x')]);
        $user->role = UserRole::Driver;
        $user->dsgvo_informed_at = now();
        $user->confirmed_version = 99;
        $user->save();

        return $user->fresh();
    }

    public function test_driver_page_shows_warning_flash(): void
    {
        $this->actingAs($this->driver())
            ->withSession(['warning' => 'Koordinaten fehlen am Objekt'])
            ->get(route('driver.home'))
            ->assertOk()
            ->assertSee('Koordinaten fehlen am Objekt');
    }

    /** Eine Warnung soll stehen bleiben, bis der Fahrer sie wegklickt. */
    public function test_warning_is_not_hidden_automatically(): void
    {
        $html = $this->actingAs($this->driver())
            ->withSession(['warning' => 'Koordinaten fehlen am Objekt'])
            ->get(route('driver.home'))
            ->getContent();

        $pos = strpos($html, 'Koordinaten fehlen am Objekt');
        $this->assertNotFalse($pos);
        $start = strrpos(substr($html, 0, $pos), 'role="alert"');
        $this->assertNotFalse($start, 'Die Warnung steht nicht in einem role="alert"-Block');
        $blockStart = strrpos(substr($html, 0, $start), '<div');
        $this->assertStringNotContainsString('setTimeout', substr($html, $blockStart, $pos - $blockStart));
    }
}
