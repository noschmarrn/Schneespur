<?php

namespace Tests\Feature;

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
}
