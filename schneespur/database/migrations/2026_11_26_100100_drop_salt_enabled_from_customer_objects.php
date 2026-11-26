<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zweiter Schritt der Salz-Umstellung: die alte Spalte entfällt erst, wenn
 * die Daten in salt_policy stehen (vorige Migration). Eigene Datei, damit ein
 * Abbruch nie zwischen „Spalte weg" und „Daten übernommen" liegen kann.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('customer_objects', 'salt_enabled')) {
            Schema::table('customer_objects', function (Blueprint $table) {
                $table->dropColumn('salt_enabled');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('customer_objects', 'salt_enabled')) {
            Schema::table('customer_objects', function (Blueprint $table) {
                $table->boolean('salt_enabled')->default(false);
            });
        }

        if (Schema::hasColumn('customer_objects', 'salt_policy')) {
            DB::table('customer_objects')
                ->where('salt_policy', 'allowed')
                ->update(['salt_enabled' => true]);
        }
    }
};
