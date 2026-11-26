<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Die Datenbank startet unter LazilyRefreshDatabase voll migriert: ein Test,
 * der nur up() ruft, prüfte nichts. Jeder Teilzustand wird daher von Hand
 * hergestellt (Lehre aus 1.2.1 Phase 3).
 */
class SaltPolicyMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function add(): Migration
    {
        return require base_path('database/migrations/2026_11_26_100000_add_salt_policy_to_customer_objects.php');
    }

    private function drop(): Migration
    {
        return require base_path('database/migrations/2026_11_26_100100_drop_salt_enabled_from_customer_objects.php');
    }

    /** Zustand vor 1.3.0: nur salt_enabled, zwei Objekte. */
    private function legacyState(): array
    {
        $this->drop()->down();
        $this->add()->down();

        $customer = Customer::create(['name' => 'Kunde']);
        $base = ['customer_id' => $customer->id, 'notify_recipients' => 'customer', 'created_at' => now(), 'updated_at' => now()];
        $with = DB::table('customer_objects')->insertGetId($base + ['name' => 'Mit Salz', 'salt_enabled' => true]);
        $without = DB::table('customer_objects')->insertGetId($base + ['name' => 'Ohne', 'salt_enabled' => false]);

        return [$with, $without];
    }

    private function policy(int $id): ?string
    {
        return DB::table('customer_objects')->where('id', $id)->value('salt_policy');
    }

    public function test_true_becomes_allowed_false_becomes_null(): void
    {
        [$with, $without] = $this->legacyState();

        $this->add()->up();
        $this->drop()->up();

        $this->assertSame('allowed', $this->policy($with));
        $this->assertNull($this->policy($without));
        $this->assertFalse(Schema::hasColumn('customer_objects', 'salt_enabled'));
    }

    public function test_rerun_after_partial_first_migration(): void
    {
        [$with, $without] = $this->legacyState();

        // Abbruch nach dem ALTER, vor dem UPDATE.
        Schema::table('customer_objects', fn (Blueprint $t) => $t->string('salt_policy', 16)->nullable());

        $this->add()->up();
        $this->drop()->up();

        $this->assertSame('allowed', $this->policy($with));
        $this->assertNull($this->policy($without));
    }

    public function test_rerun_is_idempotent(): void
    {
        [$with] = $this->legacyState();

        $this->add()->up();
        $this->drop()->up();
        $this->add()->up();
        $this->drop()->up();

        $this->assertSame('allowed', $this->policy($with));
    }

    public function test_down_restores_boolean(): void
    {
        [$with, $without] = $this->legacyState();
        $this->add()->up();
        $this->drop()->up();
        DB::table('customer_objects')->where('id', $without)->update(['salt_policy' => 'forbidden']);

        $this->drop()->down();
        $this->add()->down();

        $this->assertFalse(Schema::hasColumn('customer_objects', 'salt_policy'));
        $this->assertTrue((bool) DB::table('customer_objects')->where('id', $with)->value('salt_enabled'));
        $this->assertFalse((bool) DB::table('customer_objects')->where('id', $without)->value('salt_enabled'));
    }

    public function test_down_after_partial_down_still_completes(): void
    {
        [$with] = $this->legacyState();
        $this->add()->up();
        $this->drop()->up();

        // Abbruch im down() der zweiten Migration nach dem Anlegen der Spalte.
        Schema::table('customer_objects', fn (Blueprint $t) => $t->boolean('salt_enabled')->default(false));

        $this->drop()->down();
        $this->add()->down();

        $this->assertTrue((bool) DB::table('customer_objects')->where('id', $with)->value('salt_enabled'));
    }
}
