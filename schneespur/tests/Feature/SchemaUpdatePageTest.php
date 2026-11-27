<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SchneespurUpdater;
use App\Support\PendingSchemaUpdate;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class SchemaUpdatePageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $lock = storage_path('app/installed.lock');
        if (! file_exists($lock)) {
            @mkdir(dirname($lock), 0755, true);
            file_put_contents($lock, 'test');
        }
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/installed.lock'));

        parent::tearDown();
    }

    private function pending(bool $needs, bool $expectMark = false): MockInterface
    {
        return $this->mock(PendingSchemaUpdate::class, function (MockInterface $m) use ($needs, $expectMark) {
            $m->shouldReceive('needsUpdate')->andReturn($needs);
            $expectMark ? $m->shouldReceive('markChecked')->once() : $m->shouldReceive('markChecked')->never();
        });
    }

    private function user(string $role): User
    {
        $user = User::create([
            'name' => $role,
            'email' => $role.'@test.local',
            'password' => Hash::make('password'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    public function test_pending_redirects_web_request_to_schema_update(): void
    {
        $this->pending(true);

        $this->get('/login')->assertRedirect('/schema-update');
    }

    public function test_pending_returns_503_for_owntracks(): void
    {
        $this->pending(true);

        $this->postJson('/api/owntracks', [])->assertStatus(503);
    }

    public function test_not_installed_passes_through(): void
    {
        @unlink(storage_path('app/installed.lock'));
        $this->pending(true);

        $this->get('/')->assertRedirect('/install');
    }

    public function test_check_failure_passes_through(): void
    {
        $this->mock(PendingSchemaUpdate::class)
            ->shouldReceive('needsUpdate')->andThrow(new RuntimeException('db down'));

        $this->get('/login')->assertOk();
    }

    public function test_no_pending_passes_through(): void
    {
        $this->pending(false);

        $this->get('/login')->assertOk();
    }

    public function test_guest_sees_login_form(): void
    {
        $this->pending(true);

        $this->get('/schema-update')->assertOk()->assertSee(__('update.schema_login'));
    }

    public function test_logged_in_admin_sees_button(): void
    {
        $this->pending(true);

        $this->actingAs($this->user('admin'))->get('/schema-update')
            ->assertOk()->assertSee(__('update.schema_button'));
    }

    public function test_driver_login_rejected_and_logged_out(): void
    {
        $this->pending(true);
        $this->user('driver');

        $this->post('/schema-update/login', ['email' => 'driver@test.local', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => __('update.schema_not_admin')]);
        $this->assertGuest();
    }

    public function test_admin_login_then_run_migrates(): void
    {
        $this->pending(true, expectMark: true);
        $this->mock(SchneespurUpdater::class)
            ->shouldReceive('completeManualUpdate')->once()->andReturn('1.3.0');
        $this->user('admin');

        $this->post('/schema-update/login', ['email' => 'admin@test.local', 'password' => 'password'])
            ->assertRedirect('/schema-update');
        $this->assertAuthenticated();

        $this->post('/schema-update')
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('success', __('update.schema_done', ['version' => '1.3.0']));
    }

    public function test_run_requires_admin(): void
    {
        $this->pending(true);
        $this->mock(SchneespurUpdater::class)->shouldReceive('completeManualUpdate')->never();

        $this->post('/schema-update')->assertForbidden();
        $this->actingAs($this->user('driver'))->post('/schema-update')->assertForbidden();
    }

    public function test_failed_run_shows_error_and_keeps_pending(): void
    {
        $this->pending(true);
        $this->mock(SchneespurUpdater::class)
            ->shouldReceive('completeManualUpdate')->once()->andThrow(new RuntimeException('kaputt'));

        $this->actingAs($this->user('admin'))->post('/schema-update')
            ->assertRedirect('/schema-update')
            ->assertSessionHas('error', __('update.schema_failed', ['error' => 'kaputt']));
    }

    public function test_show_without_pending_redirects_to_dashboard(): void
    {
        $this->pending(false);

        $this->get('/schema-update')->assertRedirect(route('dashboard'));
    }
}
