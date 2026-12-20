<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdmin;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\Format\Formatter;
use App\Services\Pdf\DomPdfRenderer;
use App\Services\Pdf\PdfRendererRegistry;
use App\Services\ShiftExportService;
use App\Support\LocalDay;
use App\Support\WorkTime;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use League\Csv\Reader;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/** Liefert das HTML statt des PDFs, damit der Inhalt prüfbar ist. */
class ShiftReportHtmlRenderer extends DomPdfRenderer
{
    public static array $options = [];

    public function render(string $view, array $data, array $options = []): string
    {
        self::$options = $options;

        return view($view, $data)->render();
    }
}

class ShiftReportStubRenderer extends DomPdfRenderer
{
    public function render(string $view, array $data, array $options = []): string
    {
        return '%PDF-stub';
    }
}

class ShiftExportTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        config(['app.display_timezone' => 'Europe/Berlin']);
        // Mittwoch
        Carbon::setTestNow('2026-12-23 12:00:00');
        $this->driver = $this->user('Max Muster', 'driver');
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function user(string $name, string ...$roles): User
    {
        $user = User::create(['name' => $name, 'email' => md5($name).'@test.local', 'password' => Hash::make('password')]);
        $user->forceFill(['dsgvo_informed_at' => now(), 'confirmed_version' => 1])->save();
        foreach ($roles as $role) {
            $user->assignRole($role);
        }

        return $user->fresh();
    }

    /** @param list<array{0:string, 1:?string}> $breaks */
    private function shift(string $start, ?string $end, array $breaks = [], ?User $user = null, array $extra = []): WorkShift
    {
        $shift = WorkShift::create(['user_id' => ($user ?? $this->driver)->id, 'started_at' => $start, 'ended_at' => $end] + $extra);
        foreach ($breaks as [$from, $to]) {
            ShiftBreak::create(['work_shift_id' => $shift->id, 'started_at' => $from, 'ended_at' => $to]);
        }

        return $shift;
    }

    private function settings(array $settings): void
    {
        foreach ($settings as $key => $value) {
            Setting::set($key, $value);
        }
        $this->app->forgetInstance(Formatter::class);
    }

    /** @return list<array<string, string>> */
    private function rows(string $csv, string $delimiter = ';'): array
    {
        $reader = Reader::createFromString($csv);
        $reader->setDelimiter($delimiter);
        $reader->setHeaderOffset(0);

        return array_values(iterator_to_array($reader->getRecords()));
    }

    private function csv(?string $from = null, ?string $to = null, ?User ...$drivers): string
    {
        return app(ShiftExportService::class)->csv(array_column($drivers ?: [$this->driver], 'id'), $from, $to);
    }

    private function html(?string $from = null, ?string $to = null): string
    {
        app(PdfRendererRegistry::class)->register('dompdf', ShiftReportHtmlRenderer::class);

        return app(ShiftExportService::class)->pdf($this->driver, $from, $to);
    }

    /** Sichtbarer Text mit einfachen Leerzeichen. */
    private function text(string $html): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags(preg_replace('/<style>.*?<\/style>/s', '', $html)))));
    }

    public function test_csv_row_of_a_shift_with_two_breaks(): void
    {
        $this->shift('2026-12-21 06:00:00', '2026-12-21 15:15:00', [
            ['2026-12-21 11:00:00', '2026-12-21 11:30:00'],
            ['2026-12-21 13:00:00', '2026-12-21 13:15:00'],
        ], extra: ['paid_break_max_minutes' => 15]);

        $csv = $this->csv();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Datum;Fahrer;Beginn;Ende;Pausenzeiten;Pausenminuten;"davon abgezogen";"Arbeitszeit (h:mm)";"Arbeitszeit dezimal";Hinweis', $csv);
        $this->assertSame([[
            'Datum' => '21.12.2026',
            'Fahrer' => 'Max Muster',
            'Beginn' => '07:00',
            'Ende' => '16:15',
            'Pausenzeiten' => '12:00-12:30, 14:00-14:15 (bezahlt)',
            'Pausenminuten' => '45',
            'davon abgezogen' => '30',
            'Arbeitszeit (h:mm)' => '08:45',
            'Arbeitszeit dezimal' => '8,75',
            'Hinweis' => '',
        ]], $this->rows($csv));
    }

    public function test_decimal_and_clock_column_describe_the_same_rounded_minutes(): void
    {
        // 8:29:40 -> 08:30 und 8,50, nicht 8,49
        $this->shift('2026-12-21 06:00:00', '2026-12-21 14:29:40');
        $row = $this->rows($this->csv())[0];
        $this->assertSame(['08:30', '8,50'], [$row['Arbeitszeit (h:mm)'], $row['Arbeitszeit dezimal']]);

        $this->settings(['number_format' => 'comma_dot', 'csv_delimiter' => ',', 'date_format' => 'mdy_slash', 'time_format' => '12h']);
        app()->setLocale('en');
        $row = $this->rows($this->csv(), ',')[0];
        $this->assertSame([
            'Date' => '12/21/2026', 'Driver' => 'Max Muster', 'Start' => '7:00 AM', 'End' => '3:29 PM',
            'Break times' => '', 'Break minutes' => '0', 'of which deducted' => '0',
            'Hours worked (h:mm)' => '08:30', 'Hours worked (decimal)' => '8.50', 'Note' => '',
        ], $row);
    }

    public function test_a_formula_in_the_driver_name_is_masked(): void
    {
        $this->driver->update(['name' => '=HYPERLINK("x")']);
        $this->shift('2026-12-21 06:00:00', '2026-12-21 07:00:00');

        $this->assertSame("'=HYPERLINK(\"x\")", $this->rows($this->csv())[0]['Fahrer']);
    }

    public function test_a_contained_manual_job_shows_zero_with_a_hint_and_rows_add_up_to_totals(): void
    {
        $this->shift('2026-12-21 06:00:00', '2026-12-21 14:00:00', [['2026-12-21 09:00:00', '2026-12-21 09:30:00']]);
        $this->shift('2026-12-21 08:00:00', '2026-12-21 10:00:00', extra: ['is_manual' => true]);
        $this->shift('2026-12-21 13:00:00', '2026-12-21 15:00:00', extra: ['is_manual' => true]);

        $csv = $this->rows($this->csv());
        $this->assertSame(['07:30', '00:00', '01:00'], array_column($csv, 'Arbeitszeit (h:mm)'));
        $this->assertSame(['', 'nachgetragener Einsatz, in Schicht enthalten', 'nachgetragener Einsatz'], array_column($csv, 'Hinweis'));

        $rows = WorkTime::forDriver($this->driver->id, null, null);
        $totals = WorkTime::totals($rows);
        $this->assertSame($totals['work_seconds'], array_sum(array_column($rows, 'workSeconds')));
        $this->assertSame($totals['work_seconds'] / 3600, array_sum(array_map(fn ($v) => (float) str_replace(',', '.', $v), array_column($csv, 'Arbeitszeit dezimal'))));
        $this->assertSame($totals['break_seconds'] / 60, array_sum(array_column($csv, 'Pausenminuten')));
        $this->assertStringContainsString('Summe 30 min 8:30', $this->text($this->html()));
    }

    public function test_a_running_shift_is_marked_and_not_counted(): void
    {
        $this->shift('2026-12-23 06:00:00', null, [['2026-12-23 08:00:00', '2026-12-23 08:30:00'], ['2026-12-23 11:30:00', null]]);

        $row = $this->rows($this->csv())[0];
        $this->assertSame('läuft', $row['Ende']);
        $this->assertSame('09:00-09:30, 12:30-läuft', $row['Pausenzeiten']);
        $this->assertSame(['', '', '', ''], [$row['Pausenminuten'], $row['davon abgezogen'], $row['Arbeitszeit (h:mm)'], $row['Arbeitszeit dezimal']]);

        $text = $this->text($this->html());
        $this->assertStringContainsString('07:00 läuft', $text);
        $this->assertStringContainsString('Summe 0 min 0:00', $text);
    }

    public function test_breaks_and_ends_on_the_next_day_carry_their_date(): void
    {
        $this->shift('2026-12-21 21:00:00', '2026-12-22 05:00:00', [
            ['2026-12-21 22:50:00', '2026-12-21 23:10:00'],
            ['2026-12-22 01:00:00', '2026-12-22 01:30:00'],
        ]);

        $row = $this->rows($this->csv())[0];
        $this->assertSame(['21.12.2026', '22:00', '22.12.2026 06:00'], [$row['Datum'], $row['Beginn'], $row['Ende']]);
        $this->assertSame('23:50-22.12.2026 00:10, 22.12.2026 02:00-02:30', $row['Pausenzeiten']);
        $this->assertStringContainsString('23:50–22.12.2026 00:10, 22.12.2026 02:00–02:30', $this->text($this->html()));
    }

    public function test_period_uses_local_days_and_ignores_invalid_dates(): void
    {
        $this->shift('2026-12-20 22:59:00', '2026-12-20 23:30:00');
        $this->shift('2026-12-20 23:00:00', '2026-12-21 00:30:00');

        $this->assertSame(['21.12.2026'], array_column($this->rows($this->csv('2026-12-21', '2026-12-21')), 'Datum'));
        $this->assertCount(2, $this->rows($this->csv('2026-13-99', 'quatsch')));
        $this->assertStringContainsString('Gesamter Zeitraum', $this->text($this->html('2026-13-99', '')));
        $this->assertStringContainsString('21.12.2026 – 22.12.2026', $this->text($this->html('2026-12-21', '2026-12-22')));
    }

    public function test_pdf_shows_company_breaks_notes_and_totals_in_landscape(): void
    {
        $this->settings(['company_name' => 'Winterdienst Huber']);
        $boss = $this->user('Chefin', 'admin');
        $shift = $this->shift('2026-12-21 06:00:00', '2026-12-21 15:00:00', [
            ['2026-12-21 11:00:00', '2026-12-21 11:30:00'],
            ['2026-12-21 13:00:00', '2026-12-21 13:10:00'],
        ], extra: ['paid_break_max_minutes' => 15]);
        ShiftBreakChange::create([
            'work_shift_id' => $shift->id, 'user_id' => $boss->id, 'action' => 'shorten',
            'old_started_at' => '2026-12-21 11:00:00', 'old_ended_at' => '2026-12-21 11:45:00',
            'new_started_at' => '2026-12-21 11:00:00', 'new_ended_at' => '2026-12-21 11:30:00',
        ]);

        $text = $this->text($this->html());
        $this->assertSame('landscape', ShiftReportHtmlRenderer::$options['orientation']);
        foreach (['Winterdienst Huber', 'Max Muster', '12:00–12:30, 14:00–14:10 (bezahlt)', '40 min, davon abgezogen 30 min', '8:30',
            '23.12.2026 13:00 – Chefin hat Pause 12:00–12:45 auf 12:00–12:30 gekürzt'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringContainsString('gekürzt 8:30 Pausen nachträglich geändert', $text);
        $this->assertSame('Pausen nachträglich geändert', $this->rows($this->csv())[0]['Hinweis']);
    }

    public function test_long_reports_keep_every_shift_and_note_and_one_total(): void
    {
        for ($day = 0; $day < 51; $day++) {
            $start = Carbon::parse('2026-10-01 06:00:00')->addDays($day);
            $shift = $this->shift($start, $start->copy()->addHour());
        }
        for ($i = 0; $i < 12; $i++) {
            ShiftBreakChange::create(['work_shift_id' => $shift->id, 'user_id' => $this->driver->id, 'action' => 'delete',
                'old_started_at' => $start->copy()->addMinutes($i), 'old_ended_at' => $start->copy()->addMinutes($i + 1)]);
        }

        $text = $this->text($this->html());
        $this->assertSame(51, substr_count($text, ' 1:00'));
        $this->assertSame(12, substr_count($text, 'gelöscht'));
        $this->assertSame(1, substr_count($text, 'Summe 0 min 51:00'));
    }

    public function test_pdf_stops_above_500_shifts_and_both_pages_say_why(): void
    {
        app(PdfRendererRegistry::class)->register('dompdf', ShiftReportStubRenderer::class);
        WorkShift::insert(array_map(fn ($i) => [
            'user_id' => $this->driver->id,
            'started_at' => Carbon::parse('2025-01-01 06:00:00')->addDays($i),
            'ended_at' => Carbon::parse('2025-01-01 07:00:00')->addDays($i),
        ], range(0, 499)));
        // Gleich viele Schichten eines anderen zählen nicht mit.
        $this->shift('2025-01-01 06:00:00', '2025-01-01 07:00:00', user: $this->user('Andere', 'driver'));
        $driverUrl = route('driver.me.export', ['format' => 'pdf', 'from' => '', 'to' => '']);
        $adminUrl = route('admin.workshifts.export', ['format' => 'pdf', 'user_id' => $this->driver->id, 'started_before' => '2026-12-31']);
        $admin = $this->admin();

        $this->actingAs($this->driver)->get($driverUrl)->assertOk();
        $this->actingAs($admin)->get($adminUrl)->assertOk();

        $this->shift('2026-12-21 06:00:00', '2026-12-21 07:00:00');
        $message = 'Das PDF fasst höchstens 500 Schichten';

        $this->actingAs($this->driver)->get($driverUrl)->assertRedirect(route('driver.me', ['from' => '', 'to' => '']));
        $this->get(route('driver.me', ['from' => '', 'to' => '']))->assertOk()->assertSee($message);
        $this->actingAs($admin)->get($adminUrl)
            ->assertRedirect(route('admin.workshifts.index', ['user_id' => $this->driver->id, 'started_before' => '2026-12-31']));
        $this->get(route('admin.workshifts.index'))->assertOk()->assertSee($message);

        // Kürzerer Zeitraum und CSV gehen weiter.
        $this->get($adminUrl.'&started_after=2026-01-01')->assertOk();
        $this->get(str_replace('format=pdf', 'format=csv', $adminUrl))->assertOk();
    }

    public function test_no_customer_name_in_either_format(): void
    {
        $shift = $this->shift('2026-12-21 06:00:00', '2026-12-21 07:00:00');
        $customer = Customer::create(['name' => 'Geheimkunde']);
        $object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Geheimhof']);
        Job::create(['work_shift_id' => $shift->id, 'user_id' => $this->driver->id, 'customer_id' => $customer->id, 'customer_object_id' => $object->id,
            'type' => 'raumen', 'started_at' => '2026-12-21 06:00:00', 'ended_at' => '2026-12-21 07:00:00']);

        $this->assertStringNotContainsString('Geheim', $this->csv().$this->html());
    }

    public function test_driver_downloads_only_own_shifts(): void
    {
        $other = $this->user('Fremde Fahrerin', 'driver');
        $this->shift('2026-12-21 06:00:00', '2026-12-21 07:00:00');
        $this->shift('2026-12-21 08:00:00', '2026-12-21 09:00:00', user: $other);
        $query = ['user' => $other->id, 'user_id' => $other->id, 'from' => '2026-12-21', 'to' => '2026-12-21'];

        $response = $this->actingAs($this->driver)->get(route('driver.me.export', ['format' => 'csv'] + $query))->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="schichten-2026-12-21-2026-12-21-max-muster.csv"');
        $this->assertSame(['Max Muster'], array_column($this->rows($response->getContent()), 'Fahrer'));

        $pdf = $this->get(route('driver.me.export', ['format' => 'pdf'] + $query))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="schichten-2026-12-21-2026-12-21-max-muster.pdf"');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->get(route('driver.me.export', ['format' => 'exe']))->assertNotFound();
        $this->get(route('driver.me.export'))->assertNotFound();
    }

    public function test_driver_export_covers_the_period_of_the_page(): void
    {
        $this->shift('2026-12-18 06:00:00', '2026-12-18 07:00:00');
        $this->shift('2026-12-21 06:00:00', '2026-12-21 07:00:00');
        $dates = fn (array $query) => array_column($this->rows($this->actingAs($this->driver)
            ->get(route('driver.me.export', ['format' => 'csv'] + $query))->assertOk()->getContent()), 'Datum');

        // Ohne Angabe die laufende Woche, geleerte oder ungültige Felder wie auf der Seite: alles.
        $this->assertSame(['21.12.2026'], $dates([]));
        $this->assertCount(2, $dates(['from' => '', 'to' => '']));
        $this->assertCount(2, $dates(['from' => 'quatsch', 'to' => ['x']]));

        $this->get(route('driver.me'))->assertOk()
            ->assertSee(route('driver.me.export', ['format' => 'pdf', 'from' => '2026-12-21', 'to' => '2026-12-23']))
            ->assertSee(route('driver.me.export', ['format' => 'csv', 'from' => '2026-12-21', 'to' => '2026-12-23']));
    }

    public function test_admin_exports_all_drivers_of_the_filter_including_anonymized(): void
    {
        $gone = $this->user('Verflossener Fahrer', 'driver');
        $late = $this->user('Zu Spät', 'driver');
        $this->shift('2026-12-21 06:00:00', '2026-12-21 07:00:00');
        $this->shift('2026-12-21 08:00:00', '2026-12-21 09:00:00', user: $gone);
        $this->shift('2026-12-22 08:00:00', '2026-12-22 09:00:00', user: $late);
        $gone->forceFill(['anonymized_at' => now()])->save();
        $filter = ['started_after' => '2026-12-21', 'started_before' => '2026-12-21'];

        $this->actingAs($this->admin());
        $response = $this->get(route('admin.workshifts.export', ['format' => 'csv'] + $filter))->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="schichten-2026-12-21-2026-12-21.csv"');
        $this->assertSame(['Max Muster', $gone->displayName()], array_column($this->rows($response->getContent()), 'Fahrer'));
        $this->assertStringNotContainsString('Verflossen', $response->getContent());

        $one = $this->get(route('admin.workshifts.export', ['format' => 'csv', 'user_id' => $late->id]))->assertOk();
        $this->assertSame(['Zu Spät'], array_column($this->rows($one->getContent()), 'Fahrer'));

        $this->get(route('admin.workshifts.export', ['format' => 'pdf', 'user_id' => $gone->id]))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->get(route('admin.workshifts.index', $filter))->assertOk()
            ->assertSee(route('admin.workshifts.export', ['format' => 'pdf'] + $filter))
            ->assertSee(route('admin.workshifts.export', ['format' => 'csv'] + $filter));
    }

    public function test_admin_pdf_without_a_driver_returns_to_the_list_with_a_message(): void
    {
        $this->actingAs($this->admin());

        foreach ([[], ['user_id' => ''], ['user_id' => '99999'], ['user_id' => ['1']]] as $query) {
            $this->get(route('admin.workshifts.export', ['format' => 'pdf', 'started_after' => '2026-12-01'] + $query))
                ->assertRedirectContains('/admin/workshifts?')->assertRedirectContains('started_after=2026-12-01')
                ->assertSessionHas('error', __('export.shift_pdf_needs_driver'));
        }
        $this->get(route('admin.workshifts.export', ['format' => 'exe']))->assertNotFound();
    }

    public function test_admin_export_needs_the_shift_permission(): void
    {
        $role = Role::create(['slug' => 'office', 'name' => 'Büro']);
        $office = $this->user('Büro', 'office');
        // EnsureAdmin läßt heute nur Administratoren durch; die Berechtigung muß auch ohne diese Tür halten.
        $this->withoutMiddleware(EnsureAdmin::class);
        $this->actingAs($office)->get('/admin/workshifts/export?format=csv')->assertForbidden();

        $role->permissions()->attach(Permission::create(['slug' => 'workshifts.view', 'name' => 'Schichten anzeigen', 'group' => 'workshifts']));
        $this->actingAs($office->fresh())->get('/admin/workshifts/export?format=csv')->assertOk();
    }

    public function test_the_service_worker_does_not_store_downloads(): void
    {
        $this->assertStringContainsString('"/driver/me/export"', file_get_contents(public_path('sw.js')));
    }
}
