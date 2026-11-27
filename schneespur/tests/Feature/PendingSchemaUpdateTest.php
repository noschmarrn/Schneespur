<?php

namespace Tests\Feature;

use App\Support\PendingSchemaUpdate;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PendingSchemaUpdateTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $marker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marker = sys_get_temp_dir().'/schema_marker_'.uniqid();
        config(['schneespur_update.schema_marker_path' => $this->marker]);
    }

    protected function tearDown(): void
    {
        @unlink($this->marker);
        parent::tearDown();
    }

    private function version(): string
    {
        return trim(file_get_contents(base_path('VERSION')));
    }

    public function test_marker_equal_to_version_skips_migrator(): void
    {
        file_put_contents($this->marker, $this->version());
        $this->app->instance('migrator', new class {
            public function __call($n, $a)
            {
                throw new \RuntimeException('Migrator darf nicht angefasst werden');
            }
        });

        $this->assertFalse(app(PendingSchemaUpdate::class)->needsUpdate());
    }

    public function test_no_pending_migrations_writes_marker(): void
    {
        $this->assertFalse(app(PendingSchemaUpdate::class)->needsUpdate());
        $this->assertSame($this->version(), file_get_contents($this->marker));
    }

    public function test_unrun_migration_is_pending(): void
    {
        $last = DB::table('migrations')->orderByDesc('id')->value('migration');
        DB::table('migrations')->where('migration', $last)->delete();

        $check = app(PendingSchemaUpdate::class);
        $this->assertTrue($check->migrationsPending());
        $this->assertTrue($check->needsUpdate());
        $this->assertFileDoesNotExist($this->marker);
    }
}
