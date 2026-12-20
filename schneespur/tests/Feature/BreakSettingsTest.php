<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class BreakSettingsTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Http::fake();
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    /** @param array<string, mixed> $fields */
    private function save(array $fields): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs(\App\Models\User::where('email', 'admin@test.local')->first() ?? $this->admin())
            ->post(route('admin.settings.company.update'), [
                'company_name' => 'Winterdienst',
                'season_from' => '11-01',
                'season_to' => '03-31',
                'alert_overdue_hours' => 4,
                'default_locale' => 'de',
                'display_timezone' => 'Europe/Berlin',
            ] + $fields);
    }

    public function test_hours_are_stored_as_minutes_and_shown_as_hours(): void
    {
        $this->save(['break_reminder_hours' => '5.75', 'paid_break_max_minutes' => '10'])->assertSessionHasNoErrors();

        $this->assertSame(345, Setting::get('break_reminder_minutes'));
        $this->assertSame(10, Setting::get('paid_break_max_minutes'));

        $html = $this->get(route('admin.settings.company'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="break_reminder_hours"[^>]*value="5\.75"/s', $html);
        $this->assertMatchesRegularExpression('/name="paid_break_max_minutes"[^>]*value="10"/s', $html);
    }

    public function test_empty_means_off(): void
    {
        Setting::set('break_reminder_minutes', 345, 'int');
        Setting::set('paid_break_max_minutes', 10, 'int');

        $this->save(['break_reminder_hours' => '', 'paid_break_max_minutes' => ''])->assertSessionHasNoErrors();

        $this->assertSame(0, Setting::get('break_reminder_minutes'));
        $this->assertSame(0, Setting::get('paid_break_max_minutes'));
        $html = $this->get(route('admin.settings.company'))->getContent();
        $this->assertMatchesRegularExpression('/name="break_reminder_hours"[^>]*value=""/s', $html);
    }

    /** Ältere Formulare und API-Clients, die die Felder nicht kennen, ändern nichts. */
    public function test_missing_fields_keep_the_stored_values(): void
    {
        Setting::set('break_reminder_minutes', 345, 'int');
        Setting::set('paid_break_max_minutes', 10, 'int');

        $this->save([])->assertSessionHasNoErrors();

        $this->assertSame(345, Setting::get('break_reminder_minutes'));
        $this->assertSame(10, Setting::get('paid_break_max_minutes'));
    }

    #[DataProvider('invalid')]
    public function test_invalid_values_are_rejected(string $field, string $value): void
    {
        $this->save([$field => $value])->assertSessionHasErrors($field);
    }

    /** @return array<string, array{string, string}> */
    public static function invalid(): array
    {
        return [
            'no quarter hour' => ['break_reminder_hours', '5.8'],
            'more than a day' => ['break_reminder_hours', '24.25'],
            'negative hours' => ['break_reminder_hours', '-1'],
            'text' => ['break_reminder_hours', 'abc'],
            'over two hours' => ['paid_break_max_minutes', '121'],
            'negative minutes' => ['paid_break_max_minutes', '-5'],
            'half a minute' => ['paid_break_max_minutes', '7.5'],
        ];
    }
}
