<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kennung je Foto: ein wiederholter Upload aus der Offline-Warteschlange legt kein zweites an. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('job_photos', 'client_ref')) {
            Schema::table('job_photos', function (Blueprint $table) {
                $table->string('client_ref', 64)->nullable();
            });
        }
        // Eigene Prüfung: MySQL nimmt die Spalte bei einem Abbruch davor nicht zurück.
        if (! Schema::hasIndex('job_photos', ['job_id', 'client_ref'], 'unique')) {
            Schema::table('job_photos', function (Blueprint $table) {
                $table->unique(['job_id', 'client_ref']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('job_photos', ['job_id', 'client_ref'], 'unique')) {
            Schema::table('job_photos', function (Blueprint $table) {
                $table->dropUnique(['job_id', 'client_ref']);
            });
        }
        if (Schema::hasColumn('job_photos', 'client_ref')) {
            Schema::table('job_photos', function (Blueprint $table) {
                $table->dropColumn('client_ref');
            });
        }
    }
};
