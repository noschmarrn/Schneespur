<?php

namespace Tests\Feature;

use App\Models\AlertDismissal;
use App\Models\Job;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class AlertListTest extends TestCase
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

    public function test_all_types_lists_every_open_alert(): void
    {
        $admin = $this->admin();
        $finished = $this->job($admin); // ohne GPS und ohne Wetter: zwei Warnungen
        $overdue = $this->job($admin);
        $overdue->update(['ended_at' => null]);

        $page = $this->actingAs($admin)->get(route('admin.alerts.index'))->assertOk();

        $rows = $page->viewData('alerts');
        $this->assertSame(3, $rows->total());
        $this->assertSame($page->viewData('counts')['total'], $rows->total());
        $this->assertEqualsCanonicalizing(
            [[$finished->id, 'missing_gps'], [$finished->id, 'missing_weather'], [$overdue->id, 'overdue']],
            $rows->map(fn (Job $job) => [$job->id, $job->alert_type])->all(),
        );
        foreach (['missing_gps', 'missing_weather', 'overdue'] as $type) {
            $page->assertSee('name="alert_type" value="'.$type.'"', false);
        }
        $page->assertDontSee(route('admin.alerts.bulk-resolve'), false);

        $this->actingAs($admin)->get(route('admin.alerts.index', ['type' => 'overdue']))->assertOk()
            ->assertViewHas('alerts', fn ($alerts) => $alerts->total() === 1 && $alerts->first()->id === $overdue->id);
    }

    public function test_all_types_lists_every_resolved_alert_with_its_type(): void
    {
        $admin = $this->admin();
        $job = $this->job($admin);
        foreach (['missing_gps', 'missing_weather'] as $type) {
            AlertDismissal::create(['job_id' => $job->id, 'alert_type' => $type, 'resolved_at' => now(), 'resolved_by' => $admin->id]);
        }

        $this->actingAs($admin)->get(route('admin.alerts.index', ['type' => '', 'status' => 'resolved']))->assertOk()
            ->assertViewHas('alerts', fn ($alerts) => $alerts->total() === 2);
        $this->actingAs($admin)->get(route('admin.alerts.index'))->assertOk()->assertSee(__('alert.empty_heading'));
    }

    public function test_list_is_paginated_across_types(): void
    {
        $admin = $this->admin();
        foreach (range(1, 9) as $i) {
            $this->job($admin);
        }

        $first = $this->actingAs($admin)->get(route('admin.alerts.index'))->viewData('alerts');
        $second = $this->actingAs($admin)->get(route('admin.alerts.index', ['page' => 2]))->assertOk()->viewData('alerts');

        $this->assertSame([18, 15, 3], [$first->total(), $first->count(), $second->count()]);
        $key = fn ($job) => $job->id.$job->alert_type;
        $this->assertCount(18, $first->map($key)->merge($second->map($key))->unique());
    }
}
