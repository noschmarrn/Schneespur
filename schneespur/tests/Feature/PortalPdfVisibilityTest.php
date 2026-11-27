<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\GpsPoint;
use App\Models\Job;
use App\Models\JobPhoto;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\Pdf\PdfRendererInterface;
use App\Services\Pdf\PdfRendererRegistry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;

class PortalPdfCapturingRenderer implements PdfRendererInterface
{
    public static array $html = [];
    public function slug(): string { return 'capture'; }
    public function label(): string { return 'Capture'; }
    public function render(string $view, array $data, array $options = []): string
    {
        self::$html[] = view($view, $data)->render();
        return '%PDF-probe';
    }
    public function renderFooter(string $html, string $l, string $r): string { return $html; }
}

/** Audit 2026-11: Portal-PDFs folgen den Sichtbarkeits-Schaltern des Kunden. */
class PortalPdfVisibilityTest extends \Tests\TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        @mkdir(storage_path('app'), 0777, true);
        file_put_contents(storage_path('app/installed.lock'), 'x');
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/installed.lock'));

        parent::tearDown();
    }

    public function test_hidden_driver_gps_and_photos_stay_out_of_portal_pdfs(): void
    {
        foreach ($this->renderPortalPdfs(false) as $html) {
            $this->assertStringNotContainsString('Fahrerzzname', $html);
            $this->assertStringNotContainsString('PHOTOCAPTIONMARK', $html);
            $this->assertStringNotContainsString(__('job.detail_gps_track'), $html);
        }
    }

    public function test_visible_flags_keep_driver_gps_and_photos_in_portal_pdfs(): void
    {
        $htmls = $this->renderPortalPdfs(true);
        $this->assertCount(2, $htmls);
        foreach ($htmls as $html) {
            $this->assertStringContainsString('Fahrerzzname', $html);
            $this->assertStringContainsString('PHOTOCAPTIONMARK', $html);
            $this->assertStringContainsString(__('job.detail_gps_track'), $html);
        }
    }

    private function renderPortalPdfs(bool $show): array
    {
        $this->app->make(PdfRendererRegistry::class)->register('capture', PortalPdfCapturingRenderer::class);
        Setting::set('pdf_renderer', 'capture');

        $driver = User::create(['name' => 'Dummy Fahrerzzname', 'email' => 'd@test.local', 'password' => Hash::make('x')]);
        $driver->role = UserRole::Driver; $driver->save();
        $customer = Customer::create(['name' => 'C', 'email' => 'c@test.local', 'password' => Hash::make('x'), 'portal_enabled' => true]);
        $customer->forceFill(['portal_show_gps' => $show, 'portal_show_photos' => $show, 'portal_show_driver_name' => $show])->save();
        $o = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Obj', 'notify_recipients' => 'customer']);
        $shift = WorkShift::create(['user_id' => $driver->id, 'started_at' => '2026-01-15 08:00:00', 'ended_at' => '2026-01-15 12:00:00']);
        $job = Job::create(['work_shift_id' => $shift->id, 'user_id' => $driver->id, 'customer_id' => $customer->id,
            'customer_object_id' => $o->id, 'type' => 'raumen', 'started_at' => '2026-01-15 08:10:00', 'ended_at' => '2026-01-15 08:20:00']);
        GpsPoint::create(['user_id' => $driver->id, 'job_id' => $job->id, 'lat' => 48.1111, 'lon' => 11.5111, 'timestamp' => '2026-01-15 08:11:00']);
        GpsPoint::create(['user_id' => $driver->id, 'job_id' => $job->id, 'lat' => 48.1222, 'lon' => 11.5222, 'timestamp' => '2026-01-15 08:12:00']);
        JobPhoto::create(['job_id' => $job->id, 'file_path' => 'photos/none.jpg', 'caption' => 'PHOTOCAPTIONMARK', 'sort_order' => 0]);

        $customer = $customer->fresh();
        PortalPdfCapturingRenderer::$html = [];
        $this->actingAs($customer, 'customer')->get(route('portal.jobs.pdf', $job))->assertOk();
        $this->actingAs($customer, 'customer')->post(route('portal.reports.generate'), ['from' => '2026-01-01', 'to' => '2026-01-31'])->assertOk();

        return PortalPdfCapturingRenderer::$html;
    }
}
