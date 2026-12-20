<?php

namespace Tests\Feature;

use App\Http\Controllers\DsgvoOnboardingController;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class DsgvoNoticeVersionTest extends TestCase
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
        $user = User::create(['name' => 'Fahrer', 'email' => 'f@test.local', 'password' => 'x']);
        $user->assignRole('driver');

        return $user->fresh();
    }

    public function test_notice_shows_the_day_its_text_was_saved(): void
    {
        $this->travelTo('2026-11-05 23:30:00'); // UTC; in Deutschland schon der 6.
        Setting::set('dsgvo_template_markdown', "# Info\n\n- Punkt");
        $this->travelTo('2026-12-20 10:00:00');

        $this->actingAs($this->driver())->get(route('onboarding.dsgvo'))->assertOk()
            ->assertSee('06.11.2026')->assertDontSee('20.12.2026');
    }

    public function test_supplied_notice_has_no_known_date(): void
    {
        $this->travelTo('2026-12-20 10:00:00');

        $this->actingAs($this->driver())->get(route('onboarding.dsgvo'))->assertOk()
            ->assertSee(__('dsgvo.notice_version', ['version' => 1]))->assertDontSee('20.12.2026');
    }

    public function test_notice_text_is_styled_wherever_it_is_shown(): void
    {
        $this->actingAs($this->driver())->get(route('onboarding.dsgvo'))->assertSee('notice-text', false);
        $this->actingAs($this->admin())->get(route('admin.dsgvo.index'))->assertSee('notice-text', false);
        $this->assertStringContainsString('.notice-text', file_get_contents(resource_path('css/app.css')));
    }

    /** Beschreibt App\Services\PendingGpsPoints; bestätigte Fassungen und eigene Texte bleiben, wie sie sind. */
    public function test_supplied_notice_names_shift_times_and_the_buffer_for_late_locations(): void
    {
        $driver = $this->driver();
        $driver->forceFill(['dsgvo_informed_at' => now(), 'confirmed_version' => 1])->save();
        $this->actingAs($driver)->get('/driver')->assertOk();

        foreach (['de' => ['Schicht- und Pausenzeiten', 'bis zu 24 Stunden', 'auch außerhalb der Einsatzzeiten'], 'en' => ['Shift and break times', 'up to 24 hours', 'outside operational hours']] as $locale => $texts) {
            app()->setLocale($locale);
            $this->assertStringContainsStringIgnoringCase($texts[0], $notice = view(DsgvoOnboardingController::resolveDefaultTemplateView())->render());
            $this->assertStringContainsString($texts[1], $notice);
            // OwnTracks sendet auch außerhalb von Einsätzen, erst der Server verwirft diese Punkte.
            $this->assertStringContainsString($texts[2], $notice);
        }

        Setting::set('dsgvo_template_markdown', '# Eigener Text');
        $this->get(route('onboarding.dsgvo'))->assertSee('Eigener Text')->assertDontSee('Schicht- und Pausenzeiten');
    }
}
