<?php

use App\Enums\JobType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Einsatzarten als Tabelle: die vier eingebauten plus eigene des Admins.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('job_types')) {
            Schema::create('job_types', function (Blueprint $table) {
                $table->id();
                $table->string('key', 64)->unique();
                $table->string('name', 100)->nullable();
                $table->boolean('is_builtin')->default(false);
                $table->boolean('is_hidden')->default(false);
                $table->unsignedInteger('sort_order')->default(100);
                $table->timestamps();
            });
        }

        // Nur fehlende eingebaute Schlüssel nachtragen (wiederholbar).
        $vorhanden = DB::table('job_types')->pluck('key')->all();
        foreach (JobType::cases() as $i => $case) {
            if (! in_array($case->value, $vorhanden, true)) {
                DB::table('job_types')->insert([
                    'key' => $case->value,
                    'is_builtin' => true,
                    'is_hidden' => false,
                    'sort_order' => ($i + 1) * 10,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('job_types');
    }
};
