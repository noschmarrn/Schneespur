<?php

namespace Tests\Feature;

use App\Models\JobTypeDefinition;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class JobTypeTableMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_migration_seeds_the_four_builtin_types_in_order(): void
    {
        $rows = JobTypeDefinition::ordered()->get();

        $this->assertSame(['raumen', 'streuen', 'kontrolle', 'raumen_streuen'], $rows->pluck('key')->all());
        $this->assertSame([10, 20, 30, 40], $rows->pluck('sort_order')->all());
        foreach ($rows as $row) {
            $this->assertTrue($row->is_builtin);
            $this->assertFalse($row->is_hidden);
            $this->assertNull($row->name);
        }
    }

    public function test_migration_is_rerunnable(): void
    {
        (require database_path('migrations/2026_11_29_100000_create_job_types_table.php'))->up();

        $this->assertSame(4, JobTypeDefinition::count());
    }
}
