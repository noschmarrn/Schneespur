<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Setting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/** Der Kunde sieht im Portal den Betrieb, den er beauftragt hat, nicht die Software. */
class PortalCompanyTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private const GUEST = ['/portal/login', '/portal/forgot-password', '/portal/reset-password/abc'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        $this->admin();
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function pages(): array
    {
        $html = array_map(fn ($url) => $this->get($url)->assertOk()->getContent(), self::GUEST);
        $this->actingAs(Customer::create(['name' => 'Aldi', 'portal_enabled' => true]), 'customer');

        return [...$html, $this->get('/portal')->assertOk()->getContent()];
    }

    public function test_company_name_and_contact_on_every_page(): void
    {
        Setting::set('company_name', 'Müller & Söhne');
        Setting::set('company_phone', '+49 (0) 89 / 123-45');
        Setting::set('company_email', 'info@mueller.test');

        foreach ($this->pages() as $html) {
            $this->assertStringContainsString('Müller &amp; Söhne</title>', $html);
            $this->assertStringContainsString('href="tel:+498912345"', $html);
            $this->assertStringContainsString('+49 (0) 89 / 123-45', $html);
            $this->assertStringContainsString('href="mailto:info@mueller.test"', $html);
            $this->assertStringNotContainsString('admin@test.local', $html);
            $this->assertStringNotContainsString('<img', $html);
            // Oben steht der Betrieb, der Name der Software höchstens klein im Fuß.
            $this->assertStringNotContainsString(brand(), strstr($html, '<footer', true));
        }
    }

    public function test_logo_replaces_the_name_on_top(): void
    {
        Setting::set('company_name', 'Müller');
        Setting::set('company_logo_path', 'branding/logo.png');

        foreach ($this->pages() as $html) {
            $this->assertMatchesRegularExpression('#<img src="[^"]*branding/logo\.png"\s+alt="Müller"#', $html);
        }
    }

    public function test_without_company_data_nothing_changes(): void
    {
        foreach ($this->pages() as $html) {
            $this->assertStringContainsString(brand(), strstr($html, '<footer', true) ?: $html);
            $this->assertStringNotContainsString('tel:', $html);
            $this->assertStringNotContainsString('mailto:', $html);
        }
    }

    public function test_staff_login_keeps_the_software_name(): void
    {
        Setting::set('company_name', 'Müller');

        $this->get('/login')->assertOk()->assertSee(brand())->assertDontSee('Müller');
    }
}
