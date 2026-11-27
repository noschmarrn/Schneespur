<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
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

    public function test_remember_cookie_lives_30_days_not_laravel_default_400(): void
    {
        $this->user('driver');

        $cookie = collect($this->login()->headers->getCookies())
            ->first(fn ($c) => $c->getName() === Auth::guard('web')->getRecallerName());

        $days = ($cookie->getExpiresTime() - time()) / 86400;
        $this->assertEqualsWithDelta(30, $days, 0.1);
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

    public function test_logout_keeps_remember_token_of_other_devices(): void
    {
        $user = $this->user('driver');
        $user->forceFill(['remember_token' => 'x'])->save();

        $this->actingAs($user)->post('/logout')->assertRedirect('/');

        $this->assertGuest();
        $this->assertSame('x', $user->fresh()->remember_token);
    }

    /**
     * Vorfall 2026-11: Sitzung abgelaufen, die Warteschlange bekam 419.
     * Die Warteschlange holt das Token frisch von /driver und schickt es nur
     * im Header (foreground-sync.js). Hier: das klappt allein mit dem
     * Erinnerungs-Cookie, während das alte Formular-Token scheitert.
     */
    public function test_queued_action_after_lost_session_passes_csrf_with_token_from_driver_page(): void
    {
        $user = $this->user('driver');
        $user->forceFill(['dsgvo_informed_at' => now(), 'confirmed_version' => 99])->save();

        $recaller = Auth::guard('web')->getRecallerName();
        $cookie = $this->login()->getCookie($recaller);
        $this->assertNotNull($cookie);
        $oldToken = session()->token();

        // Laravel überspringt die CSRF-Prüfung in Tests — ab hier soll sie laufen.
        $this->app->instance(ValidateCsrfToken::class, new class($this->app, $this->app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        // Sitzung verloren (abgelaufen): Session leeren, Guard vergessen.
        $this->app['session']->driver()->flush();
        $this->app['auth']->forgetGuards();

        $this->get('/driver')->assertRedirect('/login');

        $page = $this->withCookie($recaller, $cookie->getValue())->get('/driver');
        $page->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, preg_match('/<meta name="csrf-token" content="([^"]+)"/', $page->getContent(), $m));
        $this->assertNotSame($oldToken, $m[1]);

        // Das alte Formular-Token im Body gewinnt vor dem Header → 419.
        $this->post('/driver/job/end', ['_token' => $oldToken], ['X-CSRF-TOKEN' => $m[1]])->assertStatus(419);

        // Ohne Body-Token zählt der frische Header → kein 419.
        $response = $this->post('/driver/job/end', [], ['X-CSRF-TOKEN' => $m[1]]);
        $this->assertNotSame(419, $response->getStatusCode());
        $response->assertRedirect();
    }
}
