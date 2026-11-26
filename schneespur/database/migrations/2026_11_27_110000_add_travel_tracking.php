<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anfahrt/Abfahrt (1.3.0): Schalter am Objekt, Minuten am Einsatz.
 * Je Spalte ein Wächter, in up() und down() — zwei Spalten in einem
 * Schema::table() sind zwei ALTER und nicht atomar (1.2.1 Phase 3).
 */
return new class extends Migration
{
    private const COLUMNS = [
        ['customer_objects', 'track_travel'],
        ['service_jobs', 'travel_to_minutes'],
        ['service_jobs', 'travel_from_minutes'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            if (Schema::hasColumn($table, $column)) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) use ($column) {
                $column === 'track_travel'
                    ? $t->boolean($column)->default(false)
                    : $t->unsignedSmallInteger($column)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
