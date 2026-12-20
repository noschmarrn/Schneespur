<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Verspätete Standorte ohne bekannten Einsatz, höchstens 24 Stunden (App\Services\PendingGpsPoints).
 * Bewußt ohne Fremdschlüssel: seine Prüfung sperrte beim Einsatzende den Nutzer nach der Schicht,
 * ein Nachtrag sperrt umgekehrt. Beim Löschen des Nutzers räumt App\Models\User auf.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pending_gps_points')) {
            return;
        }

        Schema::create('pending_gps_points', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->decimal('lat', 10, 7);
            $table->decimal('lon', 10, 7);
            $table->unsignedInteger('timestamp')->index();
            $table->decimal('altitude', 8, 2)->nullable();
            $table->unsignedTinyInteger('battery')->nullable();
            $table->unsignedInteger('velocity')->nullable();
            $table->unsignedInteger('accuracy')->nullable();
            $table->unique(['user_id', 'timestamp']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_gps_points');
    }
};
