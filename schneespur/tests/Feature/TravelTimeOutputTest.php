<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\JobCompletedMail;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\CsvExportService;
use App\Services\PdfReportService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Anfahrt/Abfahrt erscheint überall, wo der Einsatz nachgewiesen wird —
 * und nirgends, wenn nichts erfaßt ist (keine „0 min"-Zeilen).
 */
class TravelTimeOutputTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    private Customer $customer;

    private Job $withTravel;

    private Job $without;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        $this->driver = $this->user('o-driver@test.local', UserRole::Driver);
        $this->customer = Customer::create(['name' => 'Aldi', 'email' => 'aldi@test.local', 'password' => Hash::make('x'), 'portal_enabled' => true]);
        $o = CustomerObject::create(['customer_id' => $this->customer->id, 'name' => 'Filiale', 'notify_recipients' => 'customer', 'track_travel' => true]);
        $shift = WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-01-15 08:00:00', 'ended_at' => '2026-01-15 12:00:00']);
        $make = fn (string $from, string $to, ?int $a, ?int $b) => Job::create([
            'work_shift_id' => $shift->id, 'user_id' => $this->driver->id, 'customer_id' => $this->customer->id,
            'customer_object_id' => $o->id, 'type' => 'raumen', 'started_at' => $from, 'ended_at' => $to,
            'travel_to_minutes' => $a, 'travel_from_minutes' => $b,
        ]);
        $this->withTravel = $make('2026-01-15 08:10:00', '2026-01-15 08:20:00', 30, 25);
        $this->without = $make('2026-01-15 09:10:00', '2026-01-15 09:20:00', null, null);
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function user(string $email, UserRole $role): User
    {
        $u = User::create(['name' => 'U '.$email, 'email' => $email, 'password' => Hash::make('x')]);
        $u->role = $role;
        $u->dsgvo_informed_at = now();
        $u->confirmed_version = 99;
        $u->save();

        return $u->fresh();
    }

    private function expected(): string
    {
        return __('job.travel_to', ['minutes' => 30]);
    }

    private function jobPdfHtml(Job $job): string
    {
        return view('pdf.job-report', [
            'job' => $job->fresh()->load(['customer', 'customerObject', 'user', 'gpsPoints', 'weatherSnapshots', 'jobPhotos']),
            'svgTrack' => null,
            'gpsTableData' => ['points' => collect(), 'total' => 0, 'sampled' => false],
        ])->render();
    }

    private function collectiveHtml(array $jobs): string
    {
        $jobs = collect($jobs)->map->fresh();

        return view('pdf.customer-report', [
            'customer' => $this->customer->load('objects'),
            'jobs' => $jobs,
            'jobData' => $jobs->mapWithKeys(fn ($j) => [$j->id => ['svgTrack' => null, 'gpsTableData' => ['points' => collect(), 'total' => 0, 'sampled' => false]]])->all(),
            'from' => Carbon::parse('2026-01-01'),
            'to' => Carbon::parse('2026-01-31'),
            // buildCoverData() ist privat; der Test borgt sie sich, statt die API zu öffnen.
            'coverData' => (fn ($j) => $this->buildCoverData($j))->call(app(PdfReportService::class), $jobs),
            'revenue' => null,
        ])->render();
    }

    public function test_job_pdf_shows_travel_only_when_recorded(): void
    {
        $this->assertStringContainsString($this->expected(), $this->jobPdfHtml($this->withTravel));
        $this->assertStringNotContainsString(__('job.detail_travel'), $this->jobPdfHtml($this->without));
    }

    public function test_collective_pdf_has_travel_column_only_when_any_job_has_values(): void
    {
        $html = $this->collectiveHtml([$this->withTravel, $this->without]);
        $this->assertStringContainsString($this->expected(), $html);
        $this->assertStringContainsString(__('job.detail_travel'), $html);

        $this->assertStringNotContainsString(__('job.detail_travel'), $this->collectiveHtml([$this->without]));
    }

    public function test_mail_shows_travel(): void
    {
        $html = (new JobCompletedMail($this->withTravel->fresh(), false))->render();

        $this->assertStringContainsString($this->expected(), $html);
    }

    public function test_portal_job_page_shows_travel(): void
    {
        $this->actingAs($this->customer, 'customer')->get(route('portal.jobs.show', $this->withTravel))
            ->assertOk()->assertSee($this->expected());
    }

    public function test_admin_and_driver_job_pages_show_travel(): void
    {
        $admin = $this->user('o-admin@test.local', UserRole::Admin);
        $this->actingAs($admin)->get(route('admin.jobs.show', $this->withTravel))->assertOk()->assertSee($this->expected());
        $this->actingAs($this->driver)->get(route('driver.jobs.show', $this->withTravel))->assertOk()->assertSee($this->expected());
        $this->actingAs($admin)->get(route('admin.jobs.show', $this->without))->assertOk()->assertDontSee(__('job.detail_travel'));
    }

    public function test_csv_has_travel_columns(): void
    {
        Setting::set('csv_delimiter', ';');
        $csv = app(CsvExportService::class)->buildCsv('all', null, null);

        $this->assertStringContainsString(__('export.csv_col_travel_to'), $csv);
        $this->assertStringContainsString(__('export.csv_col_travel_from'), $csv);
        $this->assertMatchesRegularExpression('/;30;25;/', $csv);
        $this->assertMatchesRegularExpression('/;;;/', $csv);
    }

    public function test_zero_is_shown_but_null_is_not(): void
    {
        $this->without->update(['travel_to_minutes' => 0]);

        $this->assertStringContainsString(__('job.travel_to', ['minutes' => 0]), $this->jobPdfHtml($this->without));
    }
}
