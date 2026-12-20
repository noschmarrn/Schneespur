<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\JobPhoto;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\PhotoAnnotationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/** Fotos, die ohne Netz entstanden und später nachgereicht werden (1.4.0). */
class QueuedPhotoTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Storage::fake('local');
        Storage::fake('public');
        $this->freezeSecond();
        $this->driver = $this->driver('photo@test.local');
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function driver(string $email): User
    {
        $user = User::create(['name' => 'Fahrer', 'email' => $email, 'password' => Hash::make('x')]);
        $user->role = UserRole::Driver;
        $user->dsgvo_informed_at = now();
        $user->confirmed_version = 99;
        $user->save();

        return $user->fresh();
    }

    private function job(User $driver, ?Carbon $endedAt = null, ?string $ref = null): Job
    {
        $customer = Customer::create(['name' => 'Kunde']);
        $object = CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Objekt']);
        $start = ($endedAt ?? now())->copy()->subHour();
        $shift = WorkShift::create(['user_id' => $driver->id, 'started_at' => $start]);

        return Job::create([
            'work_shift_id' => $shift->id, 'user_id' => $driver->id, 'customer_id' => $customer->id,
            'customer_object_id' => $object->id, 'type' => 'raumen', 'started_at' => $start, 'ended_at' => $endedAt, 'client_ref' => $ref,
        ]);
    }

    private function send(array $data): TestResponse
    {
        return $this->actingAs($this->driver)->post(route('driver.job.photo.store'),
            ['photo' => UploadedFile::fake()->image('foto.jpg', 40, 30), ...$data], ['Accept' => 'application/json']);
    }

    public function test_a_late_photo_goes_to_the_named_job_and_not_to_the_running_one(): void
    {
        $ended = $this->job($this->driver, now()->subHours(2), 'ref-a');
        $running = $this->job($this->driver);
        $taken = now()->subHours(2)->subMinutes(10);

        $this->send(['client_ref' => 'ref-a', 'photo_ref' => 'p1', 'client_occurred_at' => $taken->getTimestampMs()])->assertCreated();
        $this->send(['job_id' => $ended->id, 'photo_ref' => 'p2', 'client_occurred_at' => now()->getTimestampMs()])->assertCreated();

        $this->assertSame(0, $running->jobPhotos()->count());
        [$first, $second] = $ended->jobPhotos()->orderBy('id')->get()->all();
        $this->assertEquals($taken, $first->taken_at);
        // Nie außerhalb des Einsatzes, auch wenn die Geräteuhr falsch geht.
        $this->assertEquals($ended->ended_at, $second->taken_at);
    }

    public function test_a_repeated_upload_creates_no_second_photo_even_at_the_limit(): void
    {
        $job = $this->job($this->driver);
        $id = null;
        foreach (range(1, 5) as $i) {
            $id = $this->send(['job_id' => $job->id, 'photo_ref' => "p$i"])->assertCreated()->json('id');
        }

        $this->send(['job_id' => $job->id, 'photo_ref' => 'p5'])->assertSuccessful()->assertJson(['id' => $id, 'photos_remaining' => 0]);
        $this->send(['job_id' => $job->id, 'photo_ref' => 'p6'])->assertStatus(422)
            ->assertJson(['message' => __('job.photo_limit_reached', ['max' => 5])]);
        $this->assertSame(5, JobPhoto::count());
    }

    /** Führt $meanwhile aus, während eine Anfrage noch ihr Bild verarbeitet, also nach deren erster Prüfung. */
    private function whileProcessing(\Closure $meanwhile): void
    {
        $this->mock(PhotoAnnotationService::class)->shouldReceive('annotate')->andReturnUsing(function () use ($meanwhile) {
            $meanwhile();

            return 'bild';
        });
    }

    private function assertNoPhotoFiles(): void
    {
        $this->assertSame([], Storage::disk('local')->allFiles('photos'));
        $this->assertSame([], Storage::disk('public')->allFiles('photos'));
    }

    public function test_a_simultaneous_repeat_leaves_one_photo_and_no_orphaned_files(): void
    {
        $job = $this->job($this->driver);
        $this->whileProcessing(fn () => JobPhoto::create(['job_id' => $job->id, 'client_ref' => 'p1', 'file_path' => 'photos/winner.jpg', 'thumbnail_path' => 'photos/thumbs/winner.jpg']));

        $this->send(['job_id' => $job->id, 'photo_ref' => 'p1'])->assertSuccessful()->assertJson(['id' => JobPhoto::sole()->id]);

        $this->assertNoPhotoFiles();
    }

    public function test_a_repeat_of_the_fifth_photo_is_not_refused_when_the_first_try_lands_between_the_checks(): void
    {
        $job = $this->job($this->driver);
        foreach (range(1, 4) as $i) {
            JobPhoto::create(['job_id' => $job->id, 'client_ref' => "p$i", 'file_path' => "photos/$i.jpg", 'thumbnail_path' => "photos/thumbs/$i.jpg"]);
        }
        $landed = false;
        DB::listen(function ($query) use ($job, &$landed) {
            if (! $landed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'job_photos') && in_array('p5', $query->bindings, true)) {
                $landed = true;
                JobPhoto::create(['job_id' => $job->id, 'client_ref' => 'p5', 'file_path' => 'photos/5.jpg', 'thumbnail_path' => 'photos/thumbs/5.jpg']);
            }
        });

        $this->send(['job_id' => $job->id, 'photo_ref' => 'p5'])->assertSuccessful();

        $this->assertTrue($landed);
        $this->assertSame(5, JobPhoto::count());
    }

    public function test_simultaneous_uploads_cannot_exceed_the_limit(): void
    {
        $job = $this->job($this->driver);
        $add = fn () => JobPhoto::create(['job_id' => $job->id, 'file_path' => 'photos/x.jpg', 'thumbnail_path' => 'photos/thumbs/x.jpg']);
        foreach (range(1, 4) as $i) {
            $add();
        }
        $this->whileProcessing($add);

        $this->send(['job_id' => $job->id, 'photo_ref' => 'p1'])->assertStatus(422)
            ->assertJson(['message' => __('job.photo_limit_reached', ['max' => 5])]);

        $this->assertSame(5, JobPhoto::count());
        $this->assertNoPhotoFiles();
    }

    public function test_jobs_of_others_unknown_jobs_and_jobs_ended_over_24_hours_ago_are_refused_with_a_message(): void
    {
        $foreign = $this->job($this->driver('other@test.local'), null, 'ref-x');
        $old = $this->job($this->driver, now()->subHours(25));
        $this->job($this->driver);

        $this->send(['job_id' => $foreign->id, 'photo_ref' => 'p1'])->assertStatus(422)->assertJson(['message' => __('driver.photo_job_not_found')]);
        $this->send(['client_ref' => 'ref-x', 'photo_ref' => 'p1'])->assertStatus(422)->assertJson(['message' => __('driver.photo_job_not_found')]);
        $this->send(['job_id' => $old->id, 'photo_ref' => 'p1'])->assertStatus(422)->assertJson(['message' => __('driver.photo_too_late')]);
        $this->assertSame(0, JobPhoto::count());
    }

    public function test_a_page_from_before_the_update_still_uploads_to_the_running_job(): void
    {
        $job = $this->job($this->driver);

        $this->send([])->assertCreated()->assertJson(['photos_remaining' => 4]);

        $this->assertSame(1, $job->jobPhotos()->count());
    }

    /** So erkennt die Fahreransicht, welche wartenden Fotos schon angekommen sind. */
    public function test_the_active_job_names_the_reference_of_each_photo(): void
    {
        $job = $this->job($this->driver);
        $this->send(['job_id' => $job->id, 'photo_ref' => 'p1'])->assertCreated();

        $this->actingAs($this->driver)->getJson(route('driver.job.active'))->assertJsonPath('job.photos.0.client_ref', 'p1');
    }
}
