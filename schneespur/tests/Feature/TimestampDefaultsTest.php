<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Mit explicit_defaults_for_timestamp=OFF (MySQL 5.7, MariaDB vor 10.10) wird
 * die erste NOT-NULL-TIMESTAMP-Spalte ohne Vorgabe zu ON UPDATE
 * CURRENT_TIMESTAMP: jede Änderung der Zeile überschreibt sie. SQLite zeigt das
 * nicht, verrät aber die fehlende Vorgabe.
 */
class TimestampDefaultsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_21_100150_keep_start_times_on_update.php';

    public function test_every_required_timestamp_has_a_default(): void
    {
        $missing = [];
        foreach (Schema::getTables() as $table) {
            foreach (Schema::getColumns($table['name']) as $column) {
                if ($column['type_name'] === 'datetime' && ! $column['nullable'] && $column['default'] === null) {
                    $missing[$table['name']][] = $column['name'];
                }
            }
        }

        // Die veröffentlichten Fälle behebt eine eigene Migration (nur MySQL/MariaDB).
        $repaired = array_map(fn ($column) => [$column], (require database_path(self::MIGRATION))::COLUMNS);

        ksort($missing);
        ksort($repaired);
        $this->assertSame($repaired, $missing, 'Neue Spalte: ->nullable() oder ->useCurrent() ergänzen.');
    }
}
