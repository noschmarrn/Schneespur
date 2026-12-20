<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class IconButtonNamesTest extends TestCase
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

    public function test_icon_links_menu_buttons_and_search_fields_have_names(): void
    {
        $admin = $this->admin();
        $admin->assignRole('driver');
        $admin->forceFill(['dsgvo_informed_at' => now(), 'confirmed_version' => 1])->save();
        $job = $this->job($admin);
        $job->customer->forceFill(['portal_enabled' => true, 'email' => 'k@test.local'])->save();

        foreach (['customers', 'users', 'vehicles', 'drivers', 'dsgvo.confirmations'] as $list) {
            $name = str_contains($list, '.') ? "admin.{$list}" : "admin.{$list}.index";
            $html = $this->actingAs($admin)->get(route($name))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/<input(?=[^>]*name="search")[^>]*aria-label="'.__('ui.search_label').'"/', $html, $list);
        }
        $this->assertMatchesRegularExpression('/<button[^>]*sidebarOpen[^>]*aria-label="'.__('ui.menu').'"/', $html);
        $this->assertMatchesRegularExpression('/<a [^>]*help\/[^>]*aria-label="'.__('help.page_title').'"/', $html);

        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(route('driver.jobs.index'), '/').'"[^>]*aria-label="'.__('driver.history_detail_back').'"/',
            $this->actingAs($admin->fresh())->get(route('driver.jobs.show', $job))->assertOk()->getContent(),
        );
        $this->assertMatchesRegularExpression(
            '/<button[^>]*open = !open[^>]*aria-label="'.__('ui.menu').'"/',
            $this->actingAs($job->customer->fresh(), 'customer')->get(route('portal.home'))->assertOk()->getContent(),
        );
    }
}
