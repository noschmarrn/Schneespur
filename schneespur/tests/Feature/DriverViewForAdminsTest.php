<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Ein Admin, der auch Fahrer ist, landete nach dem Login immer im
 * Admin-Bereich und fand die Fahreransicht nicht (Backlog 2026-11-21).
 */
class DriverViewForAdminsTest extends TestCase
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

    private function user(string $email, array $roles): User
    {
        $u = User::create(['name' => 'U '.$email, 'email' => $email, 'password' => Hash::make('geheim-123')]);
        foreach ($roles as $role) {
            $u->role = $role;
            $u->save();
        }
        $u->dsgvo_informed_at = now();
        $u->confirmed_version = 99;
        $u->save();

        return $u->fresh();
    }

    private function login(User $u, array $extra = [])
    {
        return $this->post(route('login'), ['email' => $u->email, 'password' => 'geheim-123'] + $extra);
    }

    public function test_login_page_offers_the_link(): void
    {
        $this->get(route('login'))->assertOk()->assertSee(__('auth.login_as_driver'));
    }

    public function test_login_as_driver_redirects_admin_driver_to_driver_home(): void
    {
        $u = $this->user('ad@test.local', [UserRole::Admin, UserRole::Driver]);

        $this->login($u, ['as' => 'driver'])->assertRedirect(route('driver.home'));
    }

    public function test_login_as_driver_for_pure_admin_falls_back_to_dashboard(): void
    {
        $u = $this->user('a@test.local', [UserRole::Admin]);

        $this->login($u, ['as' => 'driver'])->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_normal_login_of_admin_driver_still_goes_to_dashboard(): void
    {
        $u = $this->user('ad@test.local', [UserRole::Admin, UserRole::Driver]);

        $this->login($u)->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_query_parameter_prefills_the_hidden_field(): void
    {
        $this->get(route('login', ['as' => 'driver']))->assertOk()
            ->assertSee('name="as"', false)
            ->assertSee(__('auth.login_as_driver_hint'));
    }

    public function test_admin_menu_shows_driver_view_only_for_admin_drivers(): void
    {
        $ad = $this->user('ad@test.local', [UserRole::Admin, UserRole::Driver]);
        $a = $this->user('a@test.local', [UserRole::Admin]);

        $this->actingAs($ad)->get(route('admin.dashboard'))->assertOk()
            ->assertSee(__('admin.nav_driver_view'))
            ->assertSee(route('driver.home'), false);

        $this->actingAs($a)->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee(__('admin.nav_driver_view'));
    }

    public function test_driver_layout_shows_admin_link_only_for_admins(): void
    {
        $ad = $this->user('ad@test.local', [UserRole::Admin, UserRole::Driver]);
        $d = $this->user('d@test.local', [UserRole::Driver]);

        $this->actingAs($ad)->get(route('driver.home'))->assertOk()
            ->assertSee(__('driver.nav_admin_area'));
        $this->actingAs($d)->get(route('driver.home'))->assertOk()
            ->assertDontSee(__('driver.nav_admin_area'));
    }
}
