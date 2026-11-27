<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Wer sein Passwort ändert, weil ein Gerät weg ist, muß damit auch die schon
 * laufenden Sitzungen beenden — nicht nur die Merk-Cookies (Audit 2026-11).
 */
class SessionInvalidationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        @mkdir(storage_path('app'), 0755, true);
        file_put_contents(storage_path('app/installed.lock'), 'test');
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/installed.lock'));

        parent::tearDown();
    }

    /** Nächster Request kommt nur mit dem alten Session-Cookie, wie von einem anderen Gerät. */
    private function asOtherDevice(string $sessionId)
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultCookies = [];

        return $this->withCookie(config('session.cookie'), $sessionId);
    }

    public function test_staff_session_ends_after_password_change(): void
    {
        $user = User::create(['name' => 'a', 'email' => 'a@test.local', 'password' => Hash::make('password')]);
        $user->assignRole('admin');

        $sid = $this->post('/login', ['email' => 'a@test.local', 'password' => 'password'])
            ->getCookie(config('session.cookie'))->getValue();
        $this->asOtherDevice($sid)->get('/profile')->assertOk();

        $user->refresh();
        $user->password = 'changed-pass-789';
        $user->save();

        $this->asOtherDevice($sid)->get('/profile')->assertRedirect(route('login'));
    }

    public function test_customer_session_ends_after_password_change(): void
    {
        $customer = Customer::create(['name' => 'C', 'email' => 'c@test.local', 'password' => 'old-pass-123', 'portal_enabled' => true]);

        $sid = $this->post('/portal/login', ['email' => 'c@test.local', 'password' => 'old-pass-123'])
            ->getCookie(config('session.cookie'))->getValue();
        $this->asOtherDevice($sid)->get('/portal/profile')->assertOk();

        $customer->password = 'new-pass-456';
        $customer->save();

        $response = $this->asOtherDevice($sid)->get('/portal/profile');
        $response->assertRedirect();
        $this->assertStringContainsString('login', (string) $response->headers->get('Location'));
    }
}
