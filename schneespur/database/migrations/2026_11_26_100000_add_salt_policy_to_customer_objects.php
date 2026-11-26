<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Salz dreiwertig (1.3.0). Das alte Häkchen salt_enabled hatte die Vorgabe
 * false und konnte „nicht angegeben" nicht von „verboten" trennen. Übernommen
 * wird deshalb nur true → allowed; false wird „nicht angegeben" (NULL).
 *
 * Selbsttragend: keine App-Klassen (Updater-Falle aus 1.2.1). Jeder Schritt
 * hat seinen eigenen Wächter, damit ein Abbruch dazwischen wiederanlauffähig
 * bleibt.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customer_objects', 'salt_policy')) {
            Schema::table('customer_objects', function (Blueprint $table) {
                $table->string('salt_policy', 16)->nullable();
            });
        }

        if (Schema::hasColumn('customer_objects', 'salt_enabled')) {
            DB::table('customer_objects')
                ->where('salt_enabled', true)
                ->whereNull('salt_policy')
                ->update(['salt_policy' => 'allowed']);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('customer_objects', 'salt_policy')) {
            Schema::table('customer_objects', function (Blueprint $table) {
                $table->dropColumn('salt_policy');
            });
        }
    }
};
