<?php

namespace App\Support;

/**
 * Erkennt nach einem manuellen Datei-Upload (FTP), ob Migrationen offen sind.
 * Der Marker hält die Version fest, für die zuletzt "nichts offen" festgestellt
 * wurde; so kostet der Normalfall nur das Lesen einer kleinen Datei.
 */
class PendingSchemaUpdate
{
    public function needsUpdate(): bool
    {
        if ($this->marker() === $this->version()) {
            return false;
        }

        if ($this->migrationsPending()) {
            return true;
        }

        $this->markChecked();

        return false;
    }

    public function migrationsPending(): bool
    {
        $migrator = app('migrator');

        if (! $migrator->repositoryExists()) {
            return false;
        }

        // Kernmigrationen plus die Pfade, die Module per loadMigrationsFrom melden.
        $files = $migrator->getMigrationFiles(
            array_merge([database_path('migrations')], $migrator->paths())
        );

        return array_diff(array_keys($files), $migrator->getRepository()->getRan()) !== [];
    }

    public function markChecked(): void
    {
        @file_put_contents(config('schneespur_update.schema_marker_path'), $this->version());
    }

    private function marker(): ?string
    {
        $path = config('schneespur_update.schema_marker_path');

        return is_file($path) ? trim((string) file_get_contents($path)) : null;
    }

    private function version(): string
    {
        return trim((string) @file_get_contents(base_path('VERSION')));
    }
}
