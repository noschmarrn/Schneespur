<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class DriverPasswordTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private const NEW = 'Neues-Passwort-123';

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

    private function user(string $role, bool $setByAdmin = false): User
    {
        $user = User::create(['name' => $role, 'email' => $role.'@test.local', 'password' => Hash::make('password')]);
        $user->forceFill(['dsgvo_informed_at' => now(), 'confirmed_version' => 1, 'password_set_by_admin' => $setByAdmin])->save();
        $user->assignRole($role);

        return $user->fresh();
    }

    /** Neues Gerät bzw. abgelaufene Sitzung: nichts bleibt außer den mitgegebenen Cookies. */
    private function freshDevice(): void
    {
        $this->flushSession();
        $this->defaultCookies = [];
        Auth::forgetGuards();
    }

    private function login(User $user): string
    {
        $this->freshDevice();

        return $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->getCookie($this->recaller())->getValue();
    }

    private function recaller(): string
    {
        return Auth::guard('web')->getRecallerName();
    }

    private function change(string $current = 'password')
    {
        return $this->from('/driver/me')->put(route('password.update'), [
            'current_password' => $current, 'password' => self::NEW, 'password_confirmation' => self::NEW,
        ]);
    }

    public function test_wrong_current_password_is_refused_and_shown(): void
    {
        $user = $this->user('driver');
        $this->actingAs($user);
        $this->change('falsch')->assertRedirect('/driver/me')->assertSessionHasErrorsIn('updatePassword', 'current_password');
        $this->get('/driver/me')->assertSee(__('validation.current_password'));
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_own_device_stays_logged_in_after_its_session_ends_the_other_does_not(): void
    {
        $user = $this->user('driver');
        $other = $this->login($user);
        $own = $this->login($user);

        $this->withCookie($this->recaller(), $own);
        $renewed = $this->change()->assertSessionHasNoErrors()->getCookie($this->recaller())->getValue();
        $this->get('/driver/me')->assertOk()->assertSee(__('me.password_changed'));

        foreach ([$other, $own] as $old) {
            $this->freshDevice();
            $this->withCookie($this->recaller(), $old)->get('/driver/me')->assertRedirect(route('login'));
        }
        $this->freshDevice();
        $this->withCookie($this->recaller(), $renewed)->get('/driver/me')->assertOk();
    }

    public function test_no_remember_cookie_is_issued_without_a_valid_one(): void
    {
        $this->actingAs($this->user('admin'));
        $this->change()->assertCookieMissing($this->recaller());

        $this->freshDevice();
        $driver = $this->user('driver');
        $this->actingAs($driver)->withCookie($this->recaller(), $driver->id.'|alt|x');
        $this->change()->assertCookieMissing($this->recaller());
    }

    public function test_flag_is_set_by_admin_forms_only_when_they_set_a_password(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin);

        $this->post(route('admin.drivers.store'), ['name' => 'Neu', 'email' => 'neu@test.local', 'password' => 'geheim-123'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(User::firstWhere('email', 'neu@test.local')->password_set_by_admin);

        $driver = $this->user('driver');
        $data = ['name' => 'Alt', 'email' => $driver->email];
        $this->put(route('admin.drivers.update', $driver), $data)->assertSessionHasNoErrors();
        $this->assertFalse($driver->fresh()->password_set_by_admin);
        $this->put(route('admin.drivers.update', $driver), $data + ['password' => 'geheim-123'])->assertSessionHasNoErrors();
        $this->assertTrue($driver->fresh()->password_set_by_admin);
    }

    public function test_flag_in_the_user_administration_ignores_the_own_password(): void
    {
        $admin = $this->user('admin');
        $roles = ['roles' => [Role::where('slug', 'admin')->value('id')]];
        $this->actingAs($admin);

        $this->post(route('admin.users.store'), ['name' => 'Neu', 'email' => 'neu@test.local', 'password' => 'geheim-123'] + $roles)
            ->assertSessionHasNoErrors();
        $created = User::firstWhere('email', 'neu@test.local');
        $this->assertTrue($created->password_set_by_admin);

        $created->forceFill(['password_set_by_admin' => false])->save();
        $this->put(route('admin.users.update', $created), ['name' => 'Neu', 'email' => $created->email] + $roles)->assertSessionHasNoErrors();
        $this->assertFalse($created->fresh()->password_set_by_admin);
        $this->put(route('admin.users.update', $created), ['name' => 'Neu', 'email' => $created->email, 'password' => 'geheim-456'] + $roles)->assertSessionHasNoErrors();
        $this->assertTrue($created->fresh()->password_set_by_admin);

        $this->put(route('admin.users.update', $admin), ['name' => 'Chef', 'email' => $admin->email, 'password' => 'geheim-789'] + $roles)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('geheim-789', $admin->fresh()->password));
        $this->assertFalse($admin->fresh()->password_set_by_admin);
    }

    public function test_hint_shows_until_the_driver_changes_the_password(): void
    {
        $user = $this->user('driver', setByAdmin: true);
        $this->actingAs($user)->get('/driver')->assertSee(__('me.password_hint'));

        $this->change()->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->password_set_by_admin);
        $this->get('/driver')->assertDontSee(__('me.password_hint'));
    }

    public function test_reset_by_mail_clears_the_flag(): void
    {
        $user = $this->user('driver', setByAdmin: true);
        $this->post(route('password.store'), [
            'token' => Password::createToken($user), 'email' => $user->email,
            'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->password_set_by_admin);
    }

    public function test_session_id_changes_with_the_password_also_without_remember_cookie(): void
    {
        $this->actingAs($this->user('admin'));
        $this->get('/profile')->assertOk();
        $before = session()->getId();
        // Ohne Sitzungscookie vergäbe schon der nächste Request eine neue ID.
        $this->withCookie(config('session.cookie'), $before);
        $this->get('/profile');
        $this->assertSame($before, session()->getId());

        $this->change()->assertSessionHasNoErrors();
        $this->assertNotSame($before, session()->getId());
    }

    public function test_password_errors_name_the_field_readably(): void
    {
        app()->setLocale('de');
        $this->actingAs($this->user('driver'))->put(route('password.update'), [
            'current_password' => 'password', 'password' => 'kurz', 'password_confirmation' => 'kurz',
        ])->assertSessionHasErrorsIn('updatePassword', ['password' => 'Das Feld Passwort muss mindestens 8 Zeichen lang sein.']);

        $this->assertSame(array_keys(trans('validation.attributes', [], 'de')), array_keys(trans('validation.attributes', [], 'en')));
        $this->assertSame('Aktuelles Passwort', trans('validation.attributes.current_password', [], 'de'));
        $this->assertSame('E-Mail-Adresse', trans('validation.attributes.email', [], 'de'));
    }
}
