<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/** Eine Dauer sieht überall gleich aus: Dashboard, Übersichten, Einsätze, Portal. */
class DurationFormatTest extends TestCase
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

    public static function durations(): array
    {
        return [
            [0, '< 1 min'],
            [59, '< 1 min'],
            [60, '1 min'],
            [1500, '25 min'],
            [3569, '59 min'],
            [3570, '1:00 h'], // gerundet wie CSV und Abrechnung
            [5400, '1:30 h'],
            [360300, '100:05 h'],
        ];
    }

    #[DataProvider('durations')]
    public function test_one_format_for_every_length(int $seconds, string $expected): void
    {
        $this->assertSame($expected, format_duration($seconds));
    }

    public function test_every_page_prints_the_same_duration(): void
    {
        $admin = $this->admin();
        $admin->assignRole('driver');
        $this->travelTo('2026-01-06 12:00:00');
        $job = $this->job($admin);
        $job->update(['started_at' => '2026-01-06 08:00:00', 'ended_at' => '2026-01-06 09:30:00']);
        $job->customer->update(['portal_enabled' => true]);

        $this->actingAs($admin);
        $pages = [
            route('admin.dashboard'), '/admin/jobs', "/admin/jobs/{$job->id}",
            route('admin.overview.daily', ['date' => '2026-01-06']),
            route('admin.overview.monthly', ['month' => '2026-01']),
            route('admin.overview.day-detail', ['date' => '2026-01-06']),
            route('admin.overview.driver-report', ['driver' => $admin->id, 'from' => '2026-01-01', 'to' => '2026-01-31']),
            route('admin.overview.customer-report', ['customer' => $job->customer_id, 'from' => '2026-01-01', 'to' => '2026-01-31']),
        ];
        foreach ($pages as $page) {
            $this->get($page)->assertOk()->assertSee('1:30 h');
        }

        $this->actingAs($job->customer, 'customer');
        foreach (['/portal', '/portal/jobs', "/portal/jobs/{$job->id}"] as $page) {
            $this->get($page)->assertOk()->assertSee('1:30 h');
        }
    }
}
