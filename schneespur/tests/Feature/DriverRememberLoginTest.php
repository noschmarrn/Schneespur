<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class DriverRememberLoginTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $lock = storage_path('app/installed.lock');
        if (! file_exists($lock)) {
            @mkdir(dirname($lock), 0755, true);
            file_put_contents($lock, 'test');
        }
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/installed.lock'));

        parent::tearDown();
    }

    private function user(string ...$roles): User
    {
        $user = User::create([
            'name' => 'u',
            'email' => 'u@test.local',
            'password' => Hash::make('password'),
        ]);
        foreach ($roles as $role) {
            $user->assignRole($role);
        }

        return $user->fresh();
    }

    private function login(array $extra = [])
    {
        return $this->post('/login', ['email' => 'u@test.local', 'password' => 'password'] + $extra);
    }

    public function test_driver_login_without_checkbox_sets_remember_cookie(): void
    {
        $user = $this->user('driver');

        $this->login()->assertCookie(Auth::guard('web')->getRecallerName());
        $this->assertNotNull($user->fresh()->remember_token);
    }

    public function test_admin_login_without_checkbox_sets_no_remember_cookie(): void
    {
        $this->user('admin');

        $this->login()->assertCookieMissing(Auth::guard('web')->getRecallerName());
    }

    public function test_admin_with_driver_role_as_driver_sets_remember_cookie(): void
    {
        $this->user('admin', 'driver');

        $this->login(['as' => 'driver'])->assertCookie(Auth::guard('web')->getRecallerName());
    }

    public function test_admin_with_driver_role_without_as_sets_no_remember_cookie(): void
    {
        $this->user('admin', 'driver');

        $this->login()->assertCookieMissing(Auth::guard('web')->getRecallerName());
    }

    public function test_password_change_rotates_remember_token(): void
    {
        $user = $this->user('driver');
        $user->forceFill(['remember_token' => 'alt'])->save();

        $user->password = 'neu-geheim-123';
        $user->save();

        $token = $user->fresh()->remember_token;
        $this->assertNotSame('alt', $token);
        $this->assertNotEmpty($token);
    }

    public function test_saving_without_password_change_keeps_remember_token(): void
    {
        $user = $this->user('driver');
        $user->forceFill(['remember_token' => 'alt'])->save();

        $user->name = 'neu';
        $user->save();

        $this->assertSame('alt', $user->fresh()->remember_token);
    }

    public function test_password_reset_changes_remember_token(): void
    {
        $user = $this->user('driver');
        $user->forceFill(['remember_token' => 'alt'])->save();
        $token = Password::broker()->createToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'u@test.local',
            'password' => 'neu-geheim-123-X',
            'password_confirmation' => 'neu-geheim-123-X',
        ])->assertSessionHasNoErrors();

        $new = $user->fresh()->remember_token;
        $this->assertNotSame('alt', $new);
        $this->assertNotEmpty($new);
    }
}
