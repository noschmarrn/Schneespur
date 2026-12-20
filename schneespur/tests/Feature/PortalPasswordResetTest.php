<?php

namespace Tests\Feature;

use App\Mail\PortalPasswordResetMail;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class PortalPasswordResetTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private const NEW = 'Neues-Passwort-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function customer(array $attributes = []): Customer
    {
        return Customer::create($attributes + ['name' => 'Aldi', 'email' => 'kunde@test.local', 'password' => 'Altes-Passwort-1', 'portal_enabled' => true]);
    }

    private function request(string $email = 'kunde@test.local')
    {
        return $this->from(route('portal.password.request'))->post(route('portal.password.email'), ['email' => $email]);
    }

    private function reset(string $token, string $email = 'kunde@test.local')
    {
        return $this->from(route('portal.password.reset', $token))->post(route('portal.password.store'), [
            'token' => $token, 'email' => $email, 'password' => self::NEW, 'password_confirmation' => self::NEW,
        ]);
    }

    private function login(string $password, string $email = 'kunde@test.local', bool $remember = false)
    {
        $this->newDevice();

        return $this->post('/portal/login', ['email' => $email, 'password' => $password] + ($remember ? ['remember' => '1'] : []));
    }

    private function newDevice(): void
    {
        $this->flushSession();
        $this->defaultCookies = [];
        Auth::forgetGuards();
    }

    public function test_customer_gets_a_link_in_their_language_and_sets_a_new_password(): void
    {
        Mail::fake();
        $customer = $this->customer(['locale' => 'en']);

        $this->get('/portal/login')->assertOk()->assertSee(route('portal.password.request'));
        $this->get(route('portal.password.request'))->assertOk();
        $this->request()->assertRedirect(route('portal.password.request'))->assertSessionHas('status', __('portal.reset_sent'));

        $url = null;
        Mail::assertSent(PortalPasswordResetMail::class, function (PortalPasswordResetMail $mail) use (&$url) {
            $url = $mail->url;
            $mail->assertHasSubject(__('notification.portal_reset_subject', [], 'en'));
            $mail->assertSeeInHtml(__('notification.portal_reset_button', [], 'en'));
            $mail->assertSeeInText($url);

            return $mail->hasTo('kunde@test.local');
        });
        $this->assertSame(['sent'], $customer->notificationLogs()->where('type', 'portal_password_reset')->pluck('status')->all());

        $this->get($url)->assertOk()->assertSee('kunde@test.local');
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $this->reset($token)->assertRedirect(route('portal.login'))->assertSessionHas('status', __('portal.reset_done'));
        $this->get('/portal/login')->assertSee(__('portal.reset_done'));

        $this->login('Altes-Passwort-1')->assertSessionHasErrors('email');
        $this->login(self::NEW)->assertRedirect(route('portal.home'));

        // Einmalig.
        $this->newDevice();
        $this->reset($token)->assertSessionHasErrors(['email' => __('portal.reset_invalid')]);
    }

    public function test_the_answer_never_tells_whether_the_address_is_known(): void
    {
        $this->customer(['email' => 'aus@test.local', 'portal_enabled' => false]);
        $this->customer();
        User::create(['name' => 'F', 'email' => 'fahrer@test.local', 'password' => Hash::make('x')]);
        Mail::fake();

        foreach (['unbekannt@test.local', 'aus@test.local', 'fahrer@test.local', 'kunde@test.local', 'kunde@test.local'] as $email) {
            $this->request($email)->assertRedirect(route('portal.password.request'))
                ->assertSessionHasNoErrors()->assertSessionHas('status', __('portal.reset_sent'));
        }
        Mail::assertSentCount(1);

        // Auch die zweite Seite verrät nichts.
        foreach (['unbekannt@test.local', 'aus@test.local', 'kunde@test.local'] as $email) {
            $this->reset('falsch', $email)->assertSessionHasErrors(['email' => __('portal.reset_invalid')]);
        }
    }

    public function test_failed_delivery_is_logged_not_shown_and_can_be_retried(): void
    {
        $customer = $this->customer();
        Mail::shouldReceive('to')->twice()->andThrow(new \RuntimeException('SMTP weg'));
        Log::shouldReceive('error')->twice()->withArgs(fn ($message, $context) => $context['error'] === 'SMTP weg');
        Log::shouldReceive('warning', 'info', 'debug')->zeroOrMoreTimes();

        $this->request()->assertSessionHasNoErrors()->assertSessionHas('status', __('portal.reset_sent'));
        $this->assertSame(0, DB::table('customer_password_reset_tokens')->count());
        $this->request();

        $this->assertSame(['failed', 'failed'], $customer->notificationLogs()->pluck('status')->all());
    }

    public function test_requests_are_throttled_like_the_driver_login(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->request('x@test.local')->assertSessionHasNoErrors();
        }
        $this->request('x@test.local')->assertSessionHasErrors('email');
    }

    public function test_a_token_is_only_valid_for_its_own_area(): void
    {
        $customer = $this->customer();
        $user = User::create(['name' => 'Chef', 'email' => 'kunde@test.local', 'password' => Hash::make('password')]);

        $this->reset(Password::broker('users')->createToken($user))->assertSessionHasErrors('email');
        $this->post(route('password.store'), [
            'token' => Password::broker('customers')->createToken($customer), 'email' => 'kunde@test.local',
            'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->assertTrue(Hash::check('Altes-Passwort-1', $customer->fresh()->password));
    }

    public function test_token_expires_and_dies_with_the_portal_access(): void
    {
        $customer = $this->customer();
        $token = Password::broker('customers')->createToken($customer);

        $customer->update(['portal_enabled' => false]);
        $this->reset($token)->assertSessionHasErrors('email');

        $customer->update(['portal_enabled' => true]);
        $this->travel(61)->minutes();
        $this->reset($token)->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('Altes-Passwort-1', $customer->fresh()->password));
    }

    public function test_other_sessions_and_remember_cookies_end(): void
    {
        $customer = $this->customer();
        $response = $this->login('Altes-Passwort-1', remember: true);
        $session = $response->getCookie(config('session.cookie'))->getValue();
        $name = Auth::guard('customer')->getRecallerName();
        $recaller = $response->getCookie($name)->getValue();

        $asDevice = function (array $cookies) {
            $this->newDevice();

            return $this->withCookies($cookies)->get('/portal/profile');
        };
        $asDevice([config('session.cookie') => $session])->assertOk();
        $asDevice([$name => $recaller])->assertOk();

        $this->newDevice();
        $this->reset(Password::broker('customers')->createToken($customer))->assertRedirect(route('portal.login'));

        $asDevice([config('session.cookie') => $session])->assertRedirect();
        $asDevice([$name => $recaller])->assertRedirect(route('portal.login'));
    }

    /** Das Portal meldet mit dem aktuellen Passwort noch an, der Kunde hat es aber vergessen: der Link muß trotzdem aufgehen. */
    public function test_link_also_works_in_a_browser_that_is_still_signed_in(): void
    {
        $customer = $this->customer();
        $this->login('Altes-Passwort-1')->assertRedirect(route('portal.home'));
        $token = Password::broker('customers')->createToken($customer);

        $this->get(route('portal.password.reset', ['token' => $token, 'email' => $customer->email]))->assertOk();
        $this->reset($token)->assertRedirect(route('portal.login'));
        $this->get('/portal/login')->assertOk()->assertSee(__('portal.reset_done'));

        // Dieselbe Browsersitzung: der alte Passwort-Hash darf die neue Anmeldung nicht gleich wieder beenden.
        $this->post('/portal/login', ['email' => $customer->email, 'password' => self::NEW])->assertRedirect(route('portal.home'));
        $this->get('/portal/profile')->assertOk();
        $this->get('/portal/profile')->assertOk();
    }

    /** customers.email ist nicht eindeutig: Anmeldung und Reset müssen denselben Kunden meinen. */
    public function test_shared_address_resets_the_customer_who_can_sign_in(): void
    {
        $off = $this->customer(['name' => 'Aus', 'portal_enabled' => false]);
        $first = $this->customer(['name' => 'Erster']);
        $second = $this->customer(['name' => 'Zweiter', 'password' => 'Zweites-Passwort-2']);

        $this->login('Altes-Passwort-1')->assertRedirect(route('portal.home'));
        $this->assertSame($first->id, Auth::guard('customer')->id());

        $this->newDevice();
        $this->reset(Password::broker('customers')->createToken($first))->assertSessionHasNoErrors();

        $this->login(self::NEW)->assertRedirect(route('portal.home'));
        $this->assertSame($first->id, Auth::guard('customer')->id());
        $this->assertTrue(Hash::check('Altes-Passwort-1', $off->fresh()->password));
        $this->assertTrue(Hash::check('Zweites-Passwort-2', $second->fresh()->password));
    }

    /** Der Host-Header kommt vom Absender der Anfrage; stünde er im Link, ginge der Token an eine fremde Seite. */
    #[TestWith(['https://winter.example/app', 'https://winter.example/app/'])]
    #[TestWith(['http://localhost', 'http://evil.example/'])]
    #[TestWith(['', 'http://evil.example/'])]
    public function test_links_in_mails_use_the_configured_address_not_the_host_header(string $appUrl, string $expected): void
    {
        config(['app.url' => $appUrl, 'mail.default' => 'array']);
        $this->customer();
        User::create(['name' => 'Chef', 'email' => 'chef@test.local', 'password' => Hash::make('password')]);

        $this->post('http://evil.example/portal/forgot-password', ['email' => 'kunde@test.local'])->assertSessionHasNoErrors();
        $this->post('http://evil.example/forgot-password', ['email' => 'chef@test.local'])->assertSessionHasNoErrors();

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(2, $messages);
        foreach ([$expected.'portal/reset-password/', $expected.'reset-password/'] as $i => $link) {
            $mail = $messages[$i]->getOriginalMessage();
            foreach ([$mail->getHtmlBody(), $mail->getTextBody()] as $body) {
                $this->assertStringContainsString($link, $body);
                if ($appUrl === 'https://winter.example/app') {
                    $this->assertStringNotContainsString('evil.example', $body);
                }
            }
        }
    }

    /**
     * Der Installer schreibt APP_URL ohne Unterordner. Derselbe Host darf ihn aus der Anfrage ergänzen,
     * ein fremder Host oder fremder Port nie: auf geteilten Servern kann dort jemand anderes lauschen.
     */
    #[TestWith(['https://winter.example', 'http://winter.example/sub/', 'http://winter.example/sub/login'])]
    #[TestWith(['https://Winter.Example', 'http://WINTER.example/sub/', 'http://winter.example/sub/login'])]
    #[TestWith(['http://winter.example:8080', 'http://winter.example:8080/sub/', 'http://winter.example:8080/sub/login'])]
    #[TestWith(['https://winter.example', 'http://winter.example:8443/sub/', 'https://winter.example/login'])]
    #[TestWith(['https://winter.example', 'http://winter.example.evil.example/sub/', 'https://winter.example/login'])]
    #[TestWith(['https://winter.example', 'http://evil.example/sub/', 'https://winter.example/login'])]
    public function test_mail_links_keep_the_folder_only_on_the_own_host(string $appUrl, string $requestUrl, string $expected): void
    {
        config(['app.url' => $appUrl]);
        $request = Request::create($requestUrl, server: ['SCRIPT_NAME' => '/sub/index.php', 'SCRIPT_FILENAME' => '/x/sub/index.php']);
        $this->app->instance('request', $request);
        url()->setRequest($request);

        $this->assertSame($expected, mail_route('login'));
    }

    public function test_changing_the_password_discards_an_open_link(): void
    {
        Mail::fake();
        $customer = $this->customer();
        $tokens = fn () => DB::table('customer_password_reset_tokens')->count();

        // Im Profil, auch zusammen mit einer neuen Adresse.
        Password::broker('customers')->createToken($customer);
        $this->login('Altes-Passwort-1');
        $this->patch(route('portal.profile.update'), [
            'email' => 'neu@test.local', 'locale' => 'de', 'current_password' => 'Altes-Passwort-1',
            'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, $tokens());

        // Andere Änderungen lassen ihn gelten.
        $customer->refresh();
        Password::broker('customers')->createToken($customer);
        $customer->update(['phone' => '123']);
        $this->assertSame(1, $tokens());

        // Durch den Betrieb.
        $admin = User::create(['name' => 'Chef', 'email' => 'chef@test.local', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $this->actingAs($admin)->post(route('admin.customers.portal-access', $customer))->assertSessionHas('success');
        $this->assertSame(0, $tokens());
    }
}
