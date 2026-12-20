<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pausen der Fahrer und das Änderungsprotokoll dazu (nur anhängen).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shift_breaks')) {
            Schema::create('shift_breaks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('work_shift_id')->constrained('work_shifts')->cascadeOnDelete();
                $table->timestamp('started_at')->useCurrent();
                $table->timestamp('ended_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('shift_break_changes')) {
            Schema::create('shift_break_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('work_shift_id')->constrained('work_shifts')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 32);
                $table->timestamp('old_started_at')->nullable();
                $table->timestamp('old_ended_at')->nullable();
                $table->timestamp('new_started_at')->nullable();
                $table->timestamp('new_ended_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_break_changes');
        Schema::dropIfExists('shift_breaks');
    }
};
