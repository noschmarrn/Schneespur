<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exceptions\JobLifecycleException;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\JobLifecycleService;
use App\Services\ObjectVisibility;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Ausblenden allein reicht nicht: jeder Weg, auf dem ein Fahrer ein Objekt
 * sieht oder bebucht, fragt ObjectVisibility — auch der Service, den das
 * Tour-Modul direkt aufruft, und der Admin-Nachtrag (Michael, 2026-11-26).
 */
class ObjectVisibilityEnforcementTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    private User $driver;

    private CustomerObject $mine;

    private CustomerObject $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
        Carbon::setTestNow('2026-11-26 10:00:00');

        $this->driver = $this->user('f1@test.local', UserRole::Driver);
        $mineCustomer = Customer::create(['name' => 'Aldi Süd']);
        $foreignCustomer = Customer::create(['name' => 'Fremdkunde GmbH']);
        $this->mine = CustomerObject::create(['customer_id' => $mineCustomer->id, 'name' => 'Filiale Innstadt', 'notify_recipients' => 'customer']);
        $this->foreign = CustomerObject::create(['customer_id' => $foreignCustomer->id, 'name' => 'Fremdobjekt', 'notify_recipients' => 'customer', 'access_notes' => 'Torcode 9911']);

        Setting::set(ObjectVisibility::SETTING, '1');
        app(ObjectVisibility::class)->assign($this->driver, $this->mine);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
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

    private function shift(): WorkShift
    {
        return WorkShift::create(['user_id' => $this->driver->id, 'started_at' => '2026-11-26 08:00:00']);
    }

    public function test_dashboard_lists_only_visible_customers_and_objects(): void
    {
        $this->shift();

        $this->actingAs($this->driver)->get(route('driver.home'))->assertOk()
            ->assertSee('Aldi Süd')
            ->assertSee('Filiale Innstadt')
            ->assertDontSee('Fremdkunde GmbH')
            ->assertDontSee('Fremdobjekt')
            ->assertDontSee('Torcode 9911');
    }

    public function test_objects_endpoint_hides_foreign_customer(): void
    {
        $this->actingAs($this->driver)->get(route('driver.customer.objects', $this->foreign->customer_id))
            ->assertJsonCount(0);

        $this->actingAs($this->driver)->get(route('driver.customer.objects', $this->mine->customer_id))
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $this->mine->id);
    }

    public function test_start_job_on_foreign_object_is_rejected(): void
    {
        $this->shift();

        $this->actingAs($this->driver)->post(route('driver.job.start'), ['customer_object_id' => $this->foreign->id, 'type' => 'raumen'])
            ->assertSessionHas('error', __('job.object_not_visible'));

        $this->assertSame(0, Job::count());
    }

    public function test_service_start_job_rejects_foreign_object(): void
    {
        $this->shift();

        $this->expectException(JobLifecycleException::class);
        app(JobLifecycleService::class)->startJob($this->driver, $this->foreign, 'raumen');
    }

    public function test_driver_manual_job_rejects_foreign_object_and_form_hides_it(): void
    {
        $this->actingAs($this->driver)->get(route('driver.job.manual.create'))->assertOk()
            ->assertSee('Filiale Innstadt')
            ->assertDontSee('Fremdobjekt');

        $this->actingAs($this->driver)->post(route('driver.job.manual.store'), [
            'customer_object_id' => $this->foreign->id, 'type' => 'raumen',
            'started_at' => '2026-11-26T08:00', 'ended_at' => '2026-11-26T09:00',
        ])->assertSessionHas('error', __('job.object_not_visible'));

        $this->assertSame(0, Job::count());
    }

    public function test_admin_manual_job_rejects_unassigned_object_for_driver(): void
    {
        $admin = $this->user('admin@test.local', UserRole::Admin);
        $payload = fn (CustomerObject $o) => [
            'user_id' => $this->driver->id, 'customer_object_id' => $o->id, 'type' => 'raumen',
            'started_at' => '2026-11-26T08:00', 'ended_at' => '2026-11-26T09:00',
        ];

        $this->actingAs($admin)->post(route('admin.jobs.manual.store'), $payload($this->foreign))
            ->assertSessionHas('error', __('job.object_not_visible'));
        $this->assertSame(0, Job::count());

        $this->actingAs($admin)->post(route('admin.jobs.manual.store'), $payload($this->mine))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Job::count());
    }

    public function test_admin_manual_form_knows_visible_objects_per_driver(): void
    {
        $admin = $this->user('admin@test.local', UserRole::Admin);

        $this->actingAs($admin)->get(route('admin.jobs.manual.create'))->assertOk()
            ->assertSee('visibleByDriver', false)
            // Im x-data-Attribut HTML-maskiert: assertSee maskiert die Erwartung ebenso.
            ->assertSee('"'.$this->driver->id.'":['.$this->mine->id.']');
    }

    public function test_running_job_can_end_after_unassign(): void
    {
        $shift = $this->shift();
        $job = Job::create([
            'work_shift_id' => $shift->id, 'user_id' => $this->driver->id, 'customer_id' => $this->mine->customer_id,
            'customer_object_id' => $this->mine->id, 'type' => 'raumen', 'started_at' => '2026-11-26 09:00:00',
        ]);
        app(ObjectVisibility::class)->unassign($this->driver, $this->mine);

        $this->actingAs($this->driver)->post(route('driver.job.end'))->assertSessionHas('success');

        $this->assertNotNull($job->fresh()->ended_at);
    }

    public function test_admin_with_driver_role_sees_everything_on_driver_dashboard(): void
    {
        $adminDriver = $this->user('ad@test.local', UserRole::Admin);
        $adminDriver->role = UserRole::Driver;
        $adminDriver->save();
        WorkShift::create(['user_id' => $adminDriver->id, 'started_at' => '2026-11-26 08:00:00']);

        $this->actingAs($adminDriver->fresh())->get(route('driver.home'))->assertOk()
            ->assertSee('Fremdobjekt');
    }

    public function test_disabled_restriction_changes_nothing(): void
    {
        Setting::set(ObjectVisibility::SETTING, '0');
        $this->shift();

        $this->actingAs($this->driver)->get(route('driver.home'))->assertSee('Fremdobjekt');
        $this->actingAs($this->driver)->post(route('driver.job.start'), ['customer_object_id' => $this->foreign->id, 'type' => 'raumen'])
            ->assertSessionHas('success');
    }

    public function test_empty_state_message_when_nothing_assigned(): void
    {
        app(ObjectVisibility::class)->unassign($this->driver, $this->mine);
        $this->shift();

        $this->actingAs($this->driver)->get(route('driver.home'))->assertOk()
            ->assertSee(__('driver.no_objects_assigned'));
    }

    public function test_role_less_dashboard_still_empty(): void
    {
        $nobody = User::create(['name' => 'Niemand', 'email' => 'n@test.local', 'password' => Hash::make('x')]);
        $nobody->dsgvo_informed_at = now();
        $nobody->confirmed_version = 99;
        $nobody->save();

        $this->actingAs($nobody->fresh())->get(route('dashboard'))->assertOk()
            ->assertDontSee('Filiale Innstadt')
            ->assertDontSee('Fremdobjekt');
    }
}
