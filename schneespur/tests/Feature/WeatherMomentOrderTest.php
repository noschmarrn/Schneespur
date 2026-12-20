<?php

namespace Tests\Feature;

use App\Enums\WeatherMoment;
use App\Models\WeatherSnapshot;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

class WeatherMomentOrderTest extends TestCase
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

    public function test_start_comes_before_end_although_end_was_stored_first(): void
    {
        $driver = $this->admin();
        $driver->assignRole('driver');
        $driver->forceFill(['dsgvo_informed_at' => now(), 'confirmed_version' => 1])->save();
        $job = $this->job($driver);
        $job->customer->forceFill(['portal_enabled' => true, 'email' => 'k@test.local'])->save();

        foreach ([WeatherMoment::End, WeatherMoment::Start] as $moment) {
            WeatherSnapshot::create([
                'job_id' => $job->id, 'moment' => $moment, 'provider' => 'brightsky', 'temperature' => -1,
                'precipitation' => 0, 'weather_code' => 71, 'fetched_at' => now(),
            ]);
        }
        $job = $job->fresh();

        $order = [WeatherMoment::Start->label(), WeatherMoment::End->label()];
        $this->assertStringContainsString($order[0], $html = view('pdf.partials.job-section', [
            'job' => $job, 'staticMapPath' => null, 'photoFiles' => [], 'showPrices' => false, 'index' => 1, 'total' => 1,
        ])->render());
        $this->assertLessThan(strpos($html, $order[1]), strpos($html, $order[0]));

        $this->actingAs($job->customer, 'customer')->get(route('portal.jobs.show', $job))->assertOk()->assertSeeInOrder($order);
        $this->actingAs($driver->fresh())->get(route('driver.jobs.show', $job))->assertOk()
            ->assertSeeInOrder([__('driver.history_detail_weather_start'), __('driver.history_detail_weather_end')]);
        $this->assertSame([WeatherMoment::Start, WeatherMoment::End], $job->weatherSnapshots->pluck('moment')->all());
    }
}
