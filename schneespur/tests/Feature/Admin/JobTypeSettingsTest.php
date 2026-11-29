<?php

namespace Tests\Feature\Admin;

use App\Models\JobTypeDefinition;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class JobTypeSettingsTest extends TestCase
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

    private function user(string $role): User
    {
        $u = User::create(['name' => $role, 'email' => $role . '@test.local', 'password' => Hash::make('password')]);
        $u->assignRole($role);

        return $u->fresh();
    }

    private function admin(): static
    {
        return $this->actingAs(User::where('email', 'admin@test.local')->first() ?? $this->user('admin'));
    }

    private function custom(string $name): JobTypeDefinition
    {
        $this->admin()->post(route('admin.settings.job-types.store'), ['name' => $name]);

        return JobTypeDefinition::where('name', $name)->firstOrFail();
    }

    public function test_admin_creates_custom_type(): void
    {
        $max = JobTypeDefinition::max('sort_order');
        $this->admin()->post(route('admin.settings.job-types.store'), ['name' => 'Gehweg schaufeln'])
            ->assertRedirect(route('admin.settings.job-types'));

        $row = JobTypeDefinition::where('name', 'Gehweg schaufeln')->firstOrFail();
        $this->assertSame('custom_' . $row->id, $row->key);
        $this->assertFalse($row->is_builtin);
        $this->assertSame($max + 10, $row->sort_order);
    }

    public function test_name_required_max_100_and_unique_case_insensitive_among_custom(): void
    {
        $this->custom('Gehweg schaufeln');

        $this->admin()->post(route('admin.settings.job-types.store'), ['name' => ''])->assertSessionHasErrors('name');
        $this->admin()->post(route('admin.settings.job-types.store'), ['name' => str_repeat('a', 101)])->assertSessionHasErrors('name');
        $this->admin()->post(route('admin.settings.job-types.store'), ['name' => 'gehweg SCHAUFELN'])
            ->assertSessionHasErrors(['name' => __('job.types_name_taken')]);
        $this->assertSame(1, JobTypeDefinition::where('is_builtin', false)->count());
    }

    public function test_name_must_not_equal_builtin_label(): void
    {
        $this->admin()->post(route('admin.settings.job-types.store'), ['name' => 'räumen'])
            ->assertSessionHasErrors(['name' => __('job.types_name_taken')]);
        $this->assertSame(0, JobTypeDefinition::where('is_builtin', false)->count());
    }

    public function test_admin_renames_custom_type_key_unchanged(): void
    {
        $row = $this->custom('Alt');
        $this->admin()->patch(route('admin.settings.job-types.update', $row), ['name' => 'Neu'])->assertRedirect();

        $this->assertSame('Neu', $row->fresh()->name);
        $this->assertSame($row->key, $row->fresh()->key);
    }

    public function test_builtin_cannot_be_renamed(): void
    {
        $row = JobTypeDefinition::where('key', 'raumen')->firstOrFail();
        $this->admin()->patch(route('admin.settings.job-types.update', $row), ['name' => 'X'])->assertForbidden();

        $this->assertNull($row->fresh()->name);
    }

    public function test_toggle_hides_and_shows(): void
    {
        $row = JobTypeDefinition::where('key', 'streuen')->firstOrFail();
        $this->admin()->post(route('admin.settings.job-types.toggle', $row));
        $this->assertTrue($row->fresh()->is_hidden);
        $this->admin()->post(route('admin.settings.job-types.toggle', $row));
        $this->assertFalse($row->fresh()->is_hidden);
    }

    public function test_last_visible_type_cannot_be_hidden(): void
    {
        JobTypeDefinition::where('key', '!=', 'raumen')->update(['is_hidden' => true]);
        $row = JobTypeDefinition::where('key', 'raumen')->firstOrFail();

        $this->admin()->post(route('admin.settings.job-types.toggle', $row))
            ->assertSessionHasErrors(['types_last_visible' => __('job.types_last_visible')]);
        $this->assertFalse($row->fresh()->is_hidden);
    }

    public function test_move_swaps_sort_order_with_neighbour(): void
    {
        $a = JobTypeDefinition::where('key', 'raumen')->firstOrFail();
        $b = JobTypeDefinition::where('key', 'streuen')->firstOrFail();
        $this->admin()->post(route('admin.settings.job-types.move', $b), ['direction' => 'up']);

        $this->assertLessThan($a->fresh()->sort_order, $b->fresh()->sort_order);
        // oberstes nach oben: keine Änderung, kein Fehler
        $this->admin()->post(route('admin.settings.job-types.move', $b), ['direction' => 'up'])->assertRedirect();
    }

    public function test_non_admin_forbidden(): void
    {
        $this->actingAs($this->user('driver'))->get(route('admin.settings.job-types'))->assertRedirect();
    }

    public function test_page_lists_builtin_with_translated_label_and_custom_with_name(): void
    {
        $this->custom('Gehweg schaufeln');
        $this->admin()->get(route('admin.settings.job-types'))
            ->assertOk()
            ->assertSee(__('job.type_raumen'))
            ->assertSee('Gehweg schaufeln');
    }

    public function test_page_shows_price_hint(): void
    {
        $this->admin()->get(route('admin.settings.job-types'))->assertOk()->assertSee(__('job.types_price_hint'));
    }
}
