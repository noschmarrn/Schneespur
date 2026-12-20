<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kennzeichen für Nachtragsschichten, bezahlte Pausenzeit je Schicht,
 * Client-Kennung für die Offline-Warteschlange und „Passwort vom Admin gesetzt".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('work_shifts', 'is_manual')) {
            Schema::table('work_shifts', function (Blueprint $table) {
                $table->boolean('is_manual')->default(false);
            });
        }
        if (! Schema::hasColumn('work_shifts', 'paid_break_max_minutes')) {
            Schema::table('work_shifts', function (Blueprint $table) {
                $table->unsignedInteger('paid_break_max_minutes')->default(0);
            });
        }
        if (! Schema::hasColumn('service_jobs', 'client_ref')) {
            Schema::table('service_jobs', function (Blueprint $table) {
                $table->string('client_ref', 64)->nullable();
            });
        }
        // Eigene Prüfung: MySQL nimmt die Spalte bei einem Abbruch davor nicht zurück.
        if (! Schema::hasIndex('service_jobs', ['user_id', 'client_ref'], 'unique')) {
            Schema::table('service_jobs', function (Blueprint $table) {
                $table->unique(['user_id', 'client_ref']);
            });
        }
        if (! Schema::hasColumn('users', 'password_set_by_admin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('password_set_by_admin')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('service_jobs', ['user_id', 'client_ref'], 'unique')) {
            Schema::table('service_jobs', function (Blueprint $table) {
                $table->dropUnique(['user_id', 'client_ref']);
            });
        }
        if (Schema::hasColumn('service_jobs', 'client_ref')) {
            Schema::table('service_jobs', function (Blueprint $table) {
                $table->dropColumn('client_ref');
            });
        }
        foreach (['work_shifts' => ['is_manual', 'paid_break_max_minutes'], 'users' => ['password_set_by_admin']] as $t => $cols) {
            foreach ($cols as $col) {
                if (Schema::hasColumn($t, $col)) {
                    Schema::table($t, fn (Blueprint $table) => $table->dropColumn($col));
                }
            }
        }
    }
};
