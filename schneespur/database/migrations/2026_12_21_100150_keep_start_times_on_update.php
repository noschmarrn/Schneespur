<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mit explicit_defaults_for_timestamp=OFF (Vorgabe in MySQL 5.7 und MariaDB vor
 * 10.10) bekam die erste NOT-NULL-TIMESTAMP-Spalte einer Tabelle stillschweigend
 * ON UPDATE CURRENT_TIMESTAMP: das Beenden überschrieb den Beginn. Eine
 * ausdrückliche Vorgabe nimmt das weg. Gespeicherte Werte bleiben, wie sie sind.
 * Läuft vor mark_manual_shifts, die work_shifts ändert.
 */
return new class extends Migration
{
    public const COLUMNS = [
        'work_shifts' => 'started_at',
        'service_jobs' => 'started_at',
        'scheduled_task_runs' => 'ran_at',
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::COLUMNS as $name => $column) {
            if (Schema::hasColumn($name, $column)) {
                Schema::table($name, fn (Blueprint $table) => $table->timestamp($column)->useCurrent()->change());
            }
        }
    }

    public function down(): void
    {
        // Das Überschreiben kommt nicht zurück.
    }
};
