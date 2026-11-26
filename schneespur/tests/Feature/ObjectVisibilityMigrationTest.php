<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Wiederanlauf auf Shared Hosting ohne CLI: jeder Teilschritt bekommt einen
 * eigenen Wächter. Die DB startet voll migriert, Teilzustände werden von Hand
 * hergestellt.
 */
class ObjectVisibilityMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function pivot(): Migration
    {
        return require base_path('database/migrations/2026_11_27_100000_create_customer_object_user_table.php');
    }

    private function flag(): Migration
    {
        return require base_path('database/migrations/2026_11_27_100100_add_sees_all_objects_to_users.php');
    }

    private function hasUnique(): bool
    {
        return Schema::hasIndex('customer_object_user', 'customer_object_user_unique', 'unique');
    }

    public function test_pivot_up_completes_a_table_without_unique_index(): void
    {
        $this->pivot()->down();
        // Abbruch nach dem CREATE, vor dem Unique-Index.
        Schema::create('customer_object_user', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_object_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
        });

        $this->pivot()->up();

        $this->assertTrue($this->hasUnique());
    }

    public function test_pivot_up_and_down_are_repeatable(): void
    {
        $this->pivot()->up();
        $this->pivot()->up();
        $this->assertTrue($this->hasUnique());

        $this->pivot()->down();
        $this->pivot()->down();
        $this->assertFalse(Schema::hasTable('customer_object_user'));
    }

    public function test_flag_up_and_down_are_repeatable(): void
    {
        $this->flag()->down();
        $this->flag()->down();
        $this->assertFalse(Schema::hasColumn('users', 'sees_all_objects'));

        $this->flag()->up();
        $this->flag()->up();
        $this->assertTrue(Schema::hasColumn('users', 'sees_all_objects'));
    }
}
