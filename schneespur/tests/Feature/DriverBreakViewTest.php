<?php

namespace Tests\Feature;

use App\Enums\LifecyclePoint;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\User;
use App\Services\Extension\LifecycleFieldRegistry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Pausen in der Fahreransicht (1.4.0). Den Ablauf selbst prüfen
 * tests/js/driver-state.test.mjs und der Browser-Durchgang.
 */
class DriverBreakViewTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();

        $this->driver = User::create(['name' => 'Fahrer', 'email' => 'break-view@test.local', 'password' => Hash::make('x')]);
        $this->driver->role = UserRole::Driver;
        $this->driver->dsgvo_informed_at = now();
        $this->driver->confirmed_version = 99;
        $this->driver->save();
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function page(): string
    {
        return $this->actingAs($this->driver->fresh())->get(route('driver.home'))->assertOk()->getContent();
    }

    public function test_the_page_offers_break_and_resume(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('action="'.route('driver.break.end').'"', $html);
        // Hauptknopf und Knopf im Erinnerungs-Hinweis.
        $this->assertSame(2, substr_count($html, 'action="'.route('driver.break.start').'"'));
        $this->assertStringContainsString(__('driver.break_start'), $html);
        $this->assertStringContainsString(__('driver.break_resume'), $html);
        $this->assertStringContainsString(__('driver.break_start_now'), $html);
    }

    /** Sonst wartet die Warteschlange still, bis jemand die Seite neu lädt. */
    public function test_every_driver_page_can_ask_to_sign_in_again(): void
    {
        foreach (['de' => 'melden Sie sich neu an', 'en' => 'sign in again'] as $locale => $text) {
            $this->driver->forceFill(['locale' => $locale])->save();

            foreach (['driver.home', 'driver.jobs.index', 'driver.me'] as $route) {
                $html = $this->actingAs($this->driver->fresh())->get(route($route))->assertOk()->getContent();

                $this->assertStringContainsString($text, $html);
                $this->assertStringContainsString("\$event.detail.reason === 'signed_out'", $html);
                $this->assertMatchesRegularExpression('/<a href="'.preg_quote(route('driver.home'), '/').'"[^>]*>'.preg_quote(__('driver.signed_out_link', [], $locale), '/').'/', $html);
            }
        }
    }

    public function test_the_job_forms_identify_the_job(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('name="job_id"', $html);
        $this->assertSame(2, substr_count($html, 'name="client_ref"'));
    }

    public function test_the_job_form_is_shared_by_shift_and_break_and_keeps_module_fields(): void
    {
        $view = sys_get_temp_dir().'/schneespur-break-view-'.getmypid();
        @mkdir($view);
        file_put_contents($view.'/field.blade.php', '<input name="probe_field">');
        view()->addNamespace('probe', $view);
        app(LifecycleFieldRegistry::class)->registerField(LifecyclePoint::JobStart, 'probe', ['view' => 'probe::field']);

        $html = $this->page();
        unlink($view.'/field.blade.php');
        rmdir($view);

        // Ein Formular für beide Zustände: ein Wechsel verwirft keine Eingaben,
        // und das Modulfeld steht nie doppelt im Dokument.
        $this->assertSame(1, substr_count($html, 'name="probe_field"'));
        $this->assertSame(1, substr_count($html, 'action="'.route('driver.job.start').'"'));
        $this->assertStringContainsString("state === 'shift_active' || state === 'on_break'", $html);
    }

    public function test_the_page_carries_the_names_an_offline_job_needs(): void
    {
        $customer = Customer::create(['name' => 'Bäckerei Huber']);
        CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Filiale', 'notify_recipients' => 'customer']);

        $this->assertStringContainsString('"customer_name":"B\u00e4ckerei Huber"', $this->page());
    }

    /** Offline stammt die Seite aus dem Speicher; ihre Meldung gehört zu einer alten Aktion. */
    public function test_a_flash_of_a_stored_page_stays_hidden_offline(): void
    {
        $html = $this->actingAs($this->driver->fresh())->withSession(['success' => 'Schicht gestartet'])
            ->get(route('driver.home'))->getContent();

        $this->assertStringContainsString('x-data="{ show: navigator.onLine }"', $html);
    }

    /** So schickt foreground-sync.js einen Eintrag: JSON, Token nur im Header. */
    public function test_a_queued_entry_with_a_list_field_passes_validation(): void
    {
        $seen = null;
        app(LifecycleFieldRegistry::class)->registerField(LifecyclePoint::ShiftStart, 'probe', [
            'rules' => ['probe_tags' => ['required', 'array'], 'probe_tags.*' => ['string']],
            'persist' => function ($entity, $data) use (&$seen) { $seen = $data; },
        ]);

        $this->actingAs($this->driver->fresh())->json('POST', route('driver.shift.start'), [
            'probe_tags' => ['x', 'y'],
            'client_occurred_at' => now()->getTimestampMs(),
        ])->assertRedirect();

        $this->assertSame(['x', 'y'], $seen['probe_tags'] ?? null);
    }

    public function test_the_client_message_can_be_closed(): void
    {
        $this->assertStringContainsString('@click="closeFlash()"', $this->page());
    }

    /** Gleiche Uhr wie renderedAt der Seite: der Date-Header des Webservers kann abweichen. */
    public function test_the_active_answer_carries_the_application_time(): void
    {
        $this->travelTo(now()->startOfSecond());

        $this->actingAs($this->driver->fresh())->getJson(route('driver.job.active'))
            ->assertJsonPath('server_time', now()->getTimestampMs());
        $this->assertStringContainsString('renderedAt: '.now()->getTimestampMs(), $this->page());
    }

    /** Wartende Fotos überleben das Abmelden, gehen aber erst nach neuer Anmeldung hinaus. */
    public function test_the_page_explains_offline_photos_and_asks_before_signing_out(): void
    {
        foreach (['de' => ['auf diesem Gerät gespeichert', 'Trotzdem abmelden?'], 'en' => ['saved on this device', 'Sign out anyway?']] as $locale => [$hint, $confirm]) {
            $this->driver->forceFill(['locale' => $locale])->save();
            $html = $this->page();

            $this->assertStringContainsString(trim(json_encode($hint), '"'), $html);
            $this->assertMatchesRegularExpression('/action="[^"]*\/logout" data-pending-confirm="[^"]*:count[^"]*'.preg_quote($confirm, '/').'"/', $html);
        }
    }
}
