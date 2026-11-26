<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TravelMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function migration(): Migration
    {
        return require base_path('database/migrations/2026_11_27_110000_add_travel_tracking.php');
    }

    private function columns(): array
    {
        return [
            Schema::hasColumn('customer_objects', 'track_travel'),
            Schema::hasColumn('service_jobs', 'travel_to_minutes'),
            Schema::hasColumn('service_jobs', 'travel_from_minutes'),
        ];
    }

    public function test_up_finishes_a_run_that_died_after_the_first_job_column(): void
    {
        $this->migration()->down();
        Schema::table('service_jobs', fn (Blueprint $t) => $t->unsignedSmallInteger('travel_to_minutes')->nullable());

        $this->migration()->up();

        $this->assertSame([true, true, true], $this->columns());
    }

    public function test_up_and_down_are_repeatable(): void
    {
        $this->migration()->up();
        $this->migration()->up();
        $this->assertSame([true, true, true], $this->columns());

        $this->migration()->down();
        $this->migration()->down();
        $this->assertSame([false, false, false], $this->columns());
    }

    public function test_down_after_partial_down(): void
    {
        Schema::table('service_jobs', fn (Blueprint $t) => $t->dropColumn('travel_from_minutes'));

        $this->migration()->down();

        $this->assertSame([false, false, false], $this->columns());
    }
}
