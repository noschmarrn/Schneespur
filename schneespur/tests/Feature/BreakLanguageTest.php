<?php

namespace Tests\Feature;

use App\Models\JobTypeDefinition;
use App\Models\ShiftBreak;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\ShiftExportService;
use App\Support\WorkTime;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class BreakLanguageTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $admin;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        config(['app.display_timezone' => 'Europe/Berlin']);
        Carbon::setTestNow('2026-12-23 12:00:00');
        $this->admin = $this->user('Chefin', 'admin');
        $this->driver = $this->user('Max Muster', 'driver');
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function user(string $name, string $role): User
    {
        $user = User::create(['name' => $name, 'email' => md5($name).'@test.local', 'password' => Hash::make('password')]);
        $user->forceFill(['dsgvo_informed_at' => now(), 'confirmed_version' => 1])->save();
        $user->assignRole($role);

        return $user->fresh();
    }

    private function inEnglish(User $user): User
    {
        $user->forceFill(['locale' => 'en'])->save();

        return $user->fresh();
    }

    public function test_german_and_english_have_the_same_keys(): void
    {
        foreach (glob(lang_path('de/*.php')) as $file) {
            $de = array_keys(Arr::dot(require $file));
            $en = array_keys(Arr::dot(require lang_path('en/'.basename($file))));
            $this->assertEqualsCanonicalizing($de, $en, basename($file));
        }
    }

    public function test_help_explains_breaks_my_area_and_exports(): void
    {
        $topics = [
            'jobs' => ['jobs_breaks_text', 'jobs_breaks_changes_text'],
            'drivers' => ['drivers_me_text'],
            'settings' => ['settings_breaks_text', 'settings_retention_text'],
            'exports' => ['exports_shifts_text'],
            'dsgvo' => ['dsgvo_export_text', 'dsgvo_retention_text'],
        ];

        foreach (['de', 'en'] as $locale) {
            $this->admin->forceFill(['locale' => $locale])->save();
            foreach ($topics as $topic => $keys) {
                $page = $this->actingAs($this->admin->fresh())->get(route('admin.help.show', $topic))->assertOk();
                foreach ($keys as $key) {
                    $this->assertTrue(trans()->has("help.$key", $locale, false), "$locale help.$key");
                    $page->assertSee(__("help.$key", [], $locale));
                }
            }
        }

        $this->assertStringContainsString('rest or meal break requirements', __('help.settings_breaks_text', [], 'en'));
    }

    public function test_english_menu_page_titles_and_export_heading_are_neutral(): void
    {
        $this->assertSame('Privacy notice', __('admin.nav_dsgvo', [], 'en'));
        $this->assertSame('Driver data export', __('driver.export_section_heading', [], 'en'));

        $keys = [
            'admin.nav_dsgvo', 'admin.page_dsgvo', 'dsgvo.admin_page_title', 'dsgvo.company_data_missing_body',
            'driver.export_section_heading', 'driver.col_dsgvo', 'driver.profile_dsgvo_card_heading',
            'help.topic_dsgvo', 'help.tooltip_dsgvo', 'permission.dsgvo_view', 'permission.dsgvo_edit',
        ];
        foreach ($keys as $key) {
            $this->assertStringNotContainsString('GDPR', __($key, [], 'en'), $key);
        }

        $this->actingAs($this->inEnglish($this->admin));
        $this->get(route('admin.drivers.edit', $this->driver))->assertOk()->assertSee('Driver data export')->assertDontSee('GDPR');
        $this->get(route('admin.drivers.index'))->assertOk()->assertSee('Privacy notice')->assertDontSee('GDPR');
    }

    public function test_job_start_without_type_names_the_field(): void
    {
        $error = fn (array $data = []) => $this->post(route('driver.job.start'), $data)->assertSessionHasErrors('type')
            ? session('errors')->first('type') : '';

        $this->actingAs($this->driver);
        $this->assertStringContainsString('Einsatzart', $error());
        $this->assertStringContainsString('Einsatzart', $error(['type' => 'unbekannt']));
        $this->actingAs($this->inEnglish($this->driver));
        $this->assertStringContainsString('job type', strtolower($error()));
    }

    public function test_job_types_page_has_a_short_save_button(): void
    {
        JobTypeDefinition::create(['key' => 'custom_99', 'name' => 'Laub', 'sort_order' => 99]);

        $this->actingAs($this->admin)->get(route('admin.settings.job-types'))->assertOk()
            ->assertSee('>Speichern</button>', false)->assertDontSee('Einstellungen speichern');
    }

    public function test_open_break_in_a_finished_shift_has_no_end_instead_of_running(): void
    {
        $shift = WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-12-21 06:00:00', 'ended_at' => '2026-12-21 14:00:00']);
        ShiftBreak::create(['work_shift_id' => $shift->id, 'started_at' => '2026-12-21 11:00:00', 'ended_at' => null]);

        foreach (['de' => 'ohne Ende', 'en' => 'no end'] as $locale => $text) {
            foreach ([[$this->admin, 'admin.workshifts.show', 2], [$this->driver, 'driver.me.shift', 1]] as [$user, $route, $times]) {
                $user->forceFill(['locale' => $locale])->save();
                $html = $this->actingAs($user->fresh())->get(route($route, $shift))->assertOk()
                    ->assertDontSee('– '.__('me.running', [], $locale))->getContent();
                // Im Büro steht die Zeit auch im Löschdialog.
                $this->assertSame($times, substr_count($html, "– $text"), "$locale $route");
            }
            app()->setLocale($locale);
            $this->assertStringEndsWith("-$text", ShiftExportService::breaks(WorkTime::forShift($shift), '-'));
        }
    }
}
