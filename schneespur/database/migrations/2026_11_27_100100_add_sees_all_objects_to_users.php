<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Häkchen „sieht alle Objekte" am Fahrer (Vorarbeiter, Vertretung).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'sees_all_objects')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('sees_all_objects')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'sees_all_objects')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('sees_all_objects');
            });
        }
    }
};
