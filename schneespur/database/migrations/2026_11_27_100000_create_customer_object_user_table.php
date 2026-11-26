<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zuordnung Objekt ↔ Fahrer (1.3.0). Wirkt nur, wenn der Betrieb die
 * Einschränkung einschaltet (Setting driver_object_restriction).
 *
 * Wiederanlauf: auf MySQL sind Unique-Index und Fremdschlüssel eigene
 * ALTER-Statements nach dem CREATE — ein Abbruch dazwischen hinterläßt eine
 * Tabelle ohne sie. Deshalb je eigener Wächter, nicht nur hasTable()
 * (dritte Migrationsfalle aus 1.2.1 Phase 4).
 */
return new class extends Migration
{
    private const TABLE = 'customer_object_user';

    private const UNIQUE = 'customer_object_user_unique';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->id();
                $table->foreignId('customer_object_id')->constrained('customer_objects')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['customer_object_id', 'user_id'], self::UNIQUE);
            });

            return;
        }

        if (! Schema::hasIndex(self::TABLE, self::UNIQUE, 'unique')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['customer_object_id', 'user_id'], self::UNIQUE);
            });
        }

        // SQLite kann Fremdschlüssel nicht nachträglich anlegen; dort entsteht
        // die Tabelle ohnehin in einem einzigen CREATE.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $existing = collect(Schema::getForeignKeys(self::TABLE))->flatMap(fn ($fk) => $fk['columns'])->all();

        foreach (['customer_object_id' => 'customer_objects', 'user_id' => 'users'] as $column => $foreign) {
            if (! in_array($column, $existing, true)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($column, $foreign) {
                    $table->foreign($column)->references('id')->on($foreign)->cascadeOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
