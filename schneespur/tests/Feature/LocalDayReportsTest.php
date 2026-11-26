<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\CsvExportService;
use App\Services\Pricing\PeriodRevenue;
use App\Support\Timezones;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Chicago: ein Einsatz am 31.01. um 20:00 lokal ist in UTC schon der 01.02.
 * Er gehört in den Januar — in Bericht, Übersicht, CSV und Umsatz.
 */
class LocalDayReportsTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $admin;

    private Customer $customer;

    private Job $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Setting::set('display_timezone', 'America/Chicago');
        Timezones::apply();

        $this->admin = User::create(['name' => 'Admin', 'email' => 'rep-admin@test.local', 'password' => Hash::make('x')]);
        $this->admin->role = UserRole::Admin;
        $this->admin->role = UserRole::Driver;
        $this->admin->assignRole('admin');
        $this->admin->dsgvo_informed_at = now();
        $this->admin->confirmed_version = 99;
        $this->admin->save();
        $this->admin = $this->admin->fresh();

        $this->customer = Customer::create(['name' => 'Zebra Hausverwaltung']);
        $o = CustomerObject::create(['customer_id' => $this->customer->id, 'name' => 'Objekt', 'notify_recipients' => 'customer']);
        $shift = WorkShift::create(['user_id' => $this->admin->id, 'started_at' => '2026-02-01 02:00:00', 'ended_at' => '2026-02-01 02:30:00']);
        $this->job = Job::create(['work_shift_id' => $shift->id, 'user_id' => $this->admin->id, 'customer_id' => $this->customer->id,
            'customer_object_id' => $o->id, 'type' => 'raumen', 'started_at' => '2026-02-01 02:00:00', 'ended_at' => '2026-02-01 02:30:00']);
        // Preis setzt sonst nur freezePrice() (nicht fillable).
        \Illuminate\Support\Facades\DB::table('service_jobs')->where('id', $this->job->id)->update(['price_amount_cents' => 4200, 'price_unit' => 'per_job']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function get200(string $route, array $q)
    {
        return $this->actingAs($this->admin)->get(route($route, $q))->assertOk();
    }

    public function test_customer_report_counts_it_in_january(): void
    {
        $jan = $this->get200('admin.overview.customer-report', ['customer' => $this->customer->id, 'from' => '2026-01-01', 'to' => '2026-01-31']);
        $this->assertSame(1, $jan->viewData('totalJobs'));

        $feb = $this->get200('admin.overview.customer-report', ['customer' => $this->customer->id, 'from' => '2026-02-01', 'to' => '2026-02-28']);
        $this->assertSame(0, $feb->viewData('totalJobs'));
    }

    public function test_driver_report_counts_it_in_january(): void
    {
        $jan = $this->get200('admin.overview.driver-report', ['driver' => $this->admin->id, 'from' => '2026-01-01', 'to' => '2026-01-31']);
        $this->assertSame(1, $jan->viewData('totalJobs'));
    }

    public function test_overview_day_and_month_use_local_day(): void
    {
        $this->assertSame(1, $this->get200('admin.overview.daily', ['date' => '2026-01-31'])->viewData('totalJobs'));
        $this->assertSame(0, $this->get200('admin.overview.daily', ['date' => '2026-02-01'])->viewData('totalJobs'));

        $month = $this->get200('admin.overview.monthly', ['month' => '2026-01']);
        $this->assertSame(1, $month->viewData('monthTotal'));
        $this->assertTrue($month->viewData('dailyCounts')->has('2026-01-31'));
    }

    public function test_csv_uses_local_days(): void
    {
        $csv = app(CsvExportService::class);
        $this->assertStringContainsString('Zebra Hausverwaltung', $csv->buildCsv('all', '2026-01-01', '2026-01-31'));
        $this->assertStringNotContainsString('Zebra Hausverwaltung', $csv->buildCsv('all', '2026-02-01', '2026-02-28'));
    }

    public function test_revenue_counts_it_in_january(): void
    {
        $jan = app(PeriodRevenue::class)->forCustomer($this->customer, Carbon::parse('2026-01-01'), Carbon::parse('2026-01-31'));
        $this->assertSame(1, $jan->pricedJobCount);
        $this->assertSame(4200, $jan->jobTotalCents);
    }

    public function test_report_defaults_use_the_local_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-02-01 03:00:00', 'UTC')); // Chicago: noch 31.01.

        $r = $this->get200('admin.overview.customer-report', []);
        $this->assertSame('2026-01-31', $r->viewData('to')->format('Y-m-d'));
        $this->assertSame('2026-01-01', $r->viewData('from')->format('Y-m-d'));
    }
}
