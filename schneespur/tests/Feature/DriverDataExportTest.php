<?php

namespace Tests\Feature;

use App\Models\GpsPoint;
use App\Models\Job;
use App\Models\JobPhoto;
use App\Models\PendingGpsPoint;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\User;
use App\Services\DriverAnonymizationService;
use App\Services\DriverExportService;
use App\Services\Storage\LocalStorageBackend;
use App\Services\Storage\StorageBackendRegistry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;
use ZipArchive;

/** Speicher, der beim Lesen ausfällt. */
class BrokenExportBackend extends LocalStorageBackend
{
    public function retrieve(string $relativePath): ?string
    {
        throw new RuntimeException('Speicher nicht erreichbar');
    }
}

class DriverDataExportTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $max;

    private User $eva;

    private Job $maxJob;

    private Job $evaJob;

    /** @var list<string> */
    private array $tempBefore;

    /** @var list<string> */
    private array $zips = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Storage::fake('local');
        Storage::fake('public');
        Carbon::setTestNow('2026-12-23 12:00:00');
        $this->tempBefore = $this->tempFiles();

        $this->max = $this->driver('Max Muster');
        $this->eva = $this->driver('Eva Fremd');
        $this->maxJob = $this->job($this->max);
        $this->evaJob = $this->job($this->eva);
    }

    protected function tearDown(): void
    {
        array_map(fn ($path) => @unlink($path), $this->zips);
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function driver(string $name): User
    {
        $user = User::create(['name' => $name, 'email' => md5($name).'@test.local', 'password' => Hash::make('password')]);
        $user->assignRole('driver');

        return $user->fresh();
    }

    /** @return list<string> */
    private function tempFiles(): array
    {
        return glob(sys_get_temp_dir().'/schneespur-export-*');
    }

    /** @return array<string, string> Inhalt je Datei im ZIP */
    private function unzip(string $path): array
    {
        $this->zips[] = $path;
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();

        return $files;
    }

    private function single(?User $driver = null): array
    {
        return $this->unzip(app(DriverExportService::class)->exportSingle($driver ?? $this->max));
    }

    /** @return list<list<string>> */
    private function rows(string $csv): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function photo(Job $job, string $path, ?string $contents): JobPhoto
    {
        if ($contents !== null) {
            Storage::disk('local')->put($path, $contents);
        }

        return JobPhoto::create(['job_id' => $job->id, 'file_path' => $path]);
    }

    private function point(Job $job, float $lat, float $lon, string $time): GpsPoint
    {
        return GpsPoint::create([
            'user_id' => $job->user_id, 'job_id' => $job->id,
            'lat' => $lat, 'lon' => $lon, 'timestamp' => Carbon::parse($time)->timestamp,
        ]);
    }

    public function test_jobs_and_shifts_contain_only_this_driver_and_no_internal_notes(): void
    {
        $this->maxJob->update(['notes' => "=1+1, \"Tor\"\noffen", 'internal_notes' => 'GEHEIM']);
        $this->evaJob->update(['notes' => 'Fremde Notiz']);
        $open = $this->job($this->max);
        $open->update(['ended_at' => null]);
        $open->workShift->update(['ended_at' => null]);

        $files = $this->single();

        $this->assertSame([
            ['id', 'start', 'end', 'customer', 'notes'],
            [(string) $this->maxJob->id, '2026-08-06T08:00:00+00:00', '2026-08-06T10:00:00+00:00', 'Test Customer', "'=1+1, \"Tor\"\noffen"],
            [(string) $open->id, '2026-08-06T08:00:00+00:00', '', 'Test Customer', ''],
        ], $this->rows($files['jobs.csv']));
        $this->assertSame([
            ['id', 'start', 'end', 'driver'],
            [(string) $this->maxJob->work_shift_id, '2026-08-06T08:00:00+00:00', '2026-08-06T10:00:00+00:00', 'Max Muster'],
            [(string) $open->work_shift_id, '2026-08-06T08:00:00+00:00', '', 'Max Muster'],
        ], $this->rows($files['workshifts.csv']));
        $this->assertStringNotContainsString('GEHEIM', implode('', $files));
        $this->assertStringNotContainsString('Fremd', implode('', $files));
        $this->assertArrayNotHasKey('HINWEIS.txt', $files);
    }

    public function test_locations_are_the_points_of_the_drivers_jobs(): void
    {
        $point = $this->point($this->maxJob, 48.1234567, -0.00005, '2026-08-06 08:30:00');
        $this->point($this->evaJob, 50.5, 9.5, '2026-08-06 08:30:00');

        $this->assertSame([
            ['id', 'lat', 'lon', 'timestamp'],
            [(string) $point->id, '48.1234567', '-0.0000500', '2026-08-06T08:30:00+00:00'],
        ], $this->rows($this->single()['locations.csv']));
    }

    public function test_locations_are_complete_across_block_borders(): void
    {
        $base = ['user_id' => $this->max->id, 'job_id' => $this->maxJob->id, 'lat' => 48, 'lon' => 11];
        foreach (array_chunk(range(1, 2001), 200) as $chunk) {
            GpsPoint::insert(array_map(fn ($i) => $base + ['timestamp' => 1785974400 + $i], $chunk));
        }

        $rows = array_slice($this->rows($this->single()['locations.csv']), 1);

        $this->assertSame(GpsPoint::pluck('id')->map(strval(...))->all(), array_column($rows, 0));
        $this->assertCount(2001, $rows);
    }

    public function test_buffered_late_points_are_exported_until_they_expire(): void
    {
        foreach ([[$this->max, now()->subHour()], [$this->max, now()->subHours(25)], [$this->eva, now()->subHour()]] as [$driver, $at]) {
            PendingGpsPoint::create(['user_id' => $driver->id, 'lat' => 48.1, 'lon' => 11.5, 'timestamp' => $at->timestamp]);
        }

        $this->assertSame(
            [['lat', 'lon', 'timestamp'], ['48.1000000', '11.5000000', '2026-12-23T11:00:00+00:00']],
            $this->rows($this->single()['pending_locations.csv']),
        );
    }

    public function test_breaks_and_their_changes_are_exported(): void
    {
        $admin = $this->admin();
        $shiftId = $this->maxJob->work_shift_id;
        $break = ShiftBreak::create(['work_shift_id' => $shiftId, 'started_at' => '2026-08-06 09:00:00', 'ended_at' => null]);
        ShiftBreak::create(['work_shift_id' => $this->evaJob->work_shift_id, 'started_at' => '2026-08-06 09:10:00']);
        $change = ['work_shift_id' => $shiftId, 'action' => 'shortened', 'old_started_at' => '2026-08-06 09:00:00',
            'old_ended_at' => '2026-08-06 09:30:00', 'new_started_at' => '2026-08-06 09:00:00', 'new_ended_at' => '2026-08-06 09:15:00'];
        $byAdmin = ShiftBreakChange::create($change + ['user_id' => $admin->id]);
        $byEva = ShiftBreakChange::create(['work_shift_id' => $shiftId, 'action' => 'deleted', 'user_id' => $this->eva->id]);
        $byDeleted = ShiftBreakChange::create(['work_shift_id' => $shiftId, 'action' => 'added']);
        ShiftBreakChange::create(['work_shift_id' => $this->evaJob->work_shift_id] + $change);
        app(DriverAnonymizationService::class)->anonymize($this->eva, 'Test');

        $files = $this->single();

        $this->assertSame([
            ['id', 'workshift_id', 'start', 'end'],
            [(string) $break->id, (string) $shiftId, '2026-08-06T09:00:00+00:00', ''],
        ], $this->rows($files['breaks.csv']));
        $now = '2026-12-23T12:00:00+00:00';
        $this->assertSame([
            ['id', 'workshift_id', 'changed_at', 'changed_by', 'action', 'old_start', 'old_end', 'new_start', 'new_end'],
            [(string) $byAdmin->id, (string) $shiftId, $now, 'Admin', 'shortened', '2026-08-06T09:00:00+00:00',
                '2026-08-06T09:30:00+00:00', '2026-08-06T09:00:00+00:00', '2026-08-06T09:15:00+00:00'],
            [(string) $byEva->id, (string) $shiftId, $now, $this->eva->displayName(), 'deleted', '', '', '', ''],
            [(string) $byDeleted->id, (string) $shiftId, $now, __('workshift.log_deleted_user'), 'added', '', '', '', ''],
        ], $this->rows($files['break_changes.csv']));
        $this->assertStringNotContainsString($admin->email, implode('', $files));
    }

    public function test_single_export_contains_original_photos_under_safe_unique_names(): void
    {
        $a = $this->photo($this->maxJob, 'photos/a/bild.JPG', 'ORIGINAL-A');
        $b = $this->photo($this->maxJob, 'photos/b/bild.JPG', 'ORIGINAL-B');
        $odd = $this->photo($this->maxJob, 'photos/x.p\\..\\n', 'ORIGINAL-C');
        $this->photo($this->evaJob, 'photos/eva.jpg', 'FREMDES-FOTO');

        $files = $this->single();
        $photos = array_filter($files, fn ($name) => str_starts_with($name, 'photos/') && $name !== 'photos/', ARRAY_FILTER_USE_KEY);

        $job = $this->maxJob->id;
        $this->assertSame([
            "photos/{$job}-{$a->id}.jpg" => 'ORIGINAL-A',
            "photos/{$job}-{$b->id}.jpg" => 'ORIGINAL-B',
            "photos/{$job}-{$odd->id}.n" => 'ORIGINAL-C',
        ], $photos);
        $this->assertArrayNotHasKey('HINWEIS.txt', $files);
    }

    public function test_missing_photo_is_named_in_the_note(): void
    {
        $there = $this->photo($this->maxJob, 'photos/da.jpg', 'DA');
        $gone = $this->photo($this->maxJob, 'photos/weg.png', null);
        $traversal = $this->photo($this->maxJob, '../../../.env', null);
        $job = $this->maxJob->id;

        foreach (['de' => 'Fotos fehlen', 'en' => 'photos are missing'] as $locale => $text) {
            app()->setLocale($locale);
            $files = $this->single();

            $this->assertSame('DA', $files["photos/{$job}-{$there->id}.jpg"]);
            $this->assertArrayNotHasKey("photos/{$job}-{$gone->id}.png", $files);
            $this->assertStringContainsString($text, $files['HINWEIS.txt']);
            $this->assertStringContainsString("{$job}-{$gone->id}.png\n", $files['HINWEIS.txt']);
            $this->assertStringContainsString("{$job}-{$traversal->id}.env\n", $files['HINWEIS.txt']);
            $this->assertStringNotContainsString("{$job}-{$there->id}.jpg", $files['HINWEIS.txt']);
        }
    }

    public function test_unreachable_storage_does_not_break_the_export(): void
    {
        $photo = $this->photo($this->maxJob, 'photos/da.jpg', 'DA');
        app(StorageBackendRegistry::class)->register('local', BrokenExportBackend::class);

        $files = $this->single();

        $this->assertStringContainsString("{$this->maxJob->id}-{$photo->id}.jpg", $files['HINWEIS.txt']);
        $this->assertCount(2, $this->rows($files['jobs.csv']));
    }

    public function test_export_all_has_every_driver_without_photos_and_says_so(): void
    {
        $this->photo($this->maxJob, 'photos/da.jpg', 'DA');

        foreach (['de' => 'ohne Fotos', 'en' => 'no photos'] as $locale => $text) {
            app()->setLocale($locale);
            $files = $this->unzip(app(DriverExportService::class)->exportAll());

            $this->assertStringContainsString($text, $files['HINWEIS.txt']);
            $this->assertSame([], preg_grep('#photos/#', array_keys($files)));
            foreach ([$this->maxJob, $this->evaJob] as $job) {
                $rows = $this->rows($files["fahrer-{$job->user_id}/jobs.csv"]);
                $this->assertSame([(string) $job->id], array_column(array_slice($rows, 1), 0));
            }
        }
    }

    public function test_anonymized_driver_can_be_exported(): void
    {
        app(DriverAnonymizationService::class)->anonymize($this->max, 'Test');
        $driver = User::withAnonymized()->find($this->max->id);

        $files = $this->single($driver);

        $this->assertCount(2, $this->rows($files['jobs.csv']));
        $this->assertSame($driver->displayName(), $this->rows($files['workshifts.csv'])[1][3]);
        $this->assertStringNotContainsString('Max Muster', implode('', $files));
    }

    public function test_only_the_zip_remains_and_goes_after_the_download(): void
    {
        $this->photo($this->maxJob, 'photos/da.jpg', 'DA');

        foreach ([route('admin.drivers.export', $this->max), route('admin.drivers.export-all')] as $i => $url) {
            $response = $this->actingAs($i ? User::where('email', 'admin@test.local')->first() : $this->admin())->get($url)->assertOk();
            $zip = $response->baseResponse->getFile()->getPathname();
            $this->assertSame([$zip], array_values(array_diff($this->tempFiles(), $this->tempBefore)));

            $response->streamedContent();
            $this->assertSame($this->tempBefore, $this->tempFiles());
        }
    }

    /** Bei der ersten Abfrage stehen im ZIP noch keine Temp-Dateien: dann schriebe es sich beim Freigeben neu. */
    #[TestWith(['dsgvo_confirmations'])]
    #[TestWith(['job_photos'])]
    public function test_no_temp_file_survives_an_exception(string $table): void
    {
        DB::listen(fn ($query) => str_contains($query->sql, $table) ? throw new RuntimeException('Abbruch') : null);
        $message = null;

        try {
            app(DriverExportService::class)->exportSingle($this->max);
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            unset($e);
        }
        gc_collect_cycles();

        $this->assertSame('Abbruch', $message);
        $this->assertSame($this->tempBefore, $this->tempFiles());
    }
}
