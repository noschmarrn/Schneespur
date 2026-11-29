<?php

namespace App\Services\Extension;

use App\Models\JobTypeDefinition;
use App\ValueObjects\JobTypeValue;

class JobTypeRegistry extends ExtensionRegistry
{
    private bool $synced = false;

    /** Tabelle job_types über die Boot-Einträge legen; Fehler → Enum-Stand bleibt. */
    public function refreshFromDatabase(): void
    {
        $this->synced = true;

        try {
            foreach (JobTypeDefinition::query()->ordered()->get() as $row) {
                // direkt schreiben: register() würde je Request warnen
                $this->items[$row->key] = [
                    'value' => $row->key,
                    'label_key' => 'job.type_' . $row->key,
                    'name' => $row->name,
                    'hidden' => (bool) $row->is_hidden,
                    'order' => (int) $row->sort_order,
                    'module' => null,
                ];
            }
        } catch (\Throwable) {
            // Tabelle fehlt (Update noch nicht migriert) → Enum-Werte bleiben
        }
    }

    private function ensureSynced(): void
    {
        if (! $this->synced) {
            $this->refreshFromDatabase();
        }
    }

    public function has(string $slug): bool
    {
        $this->ensureSynced();

        return parent::has($slug);
    }

    public function resolve(string $slug): mixed
    {
        $this->ensureSynced();

        return parent::resolve($slug);
    }

    public function all(): array
    {
        $this->ensureSynced();

        return parent::all();
    }

    public function isHidden(string $value): bool
    {
        $this->ensureSynced();

        return (bool) ($this->items[$value]['hidden'] ?? false);
    }

    /** @return JobTypeValue[] */
    public function selectableTypes(): array
    {
        $this->ensureSynced();

        return array_map(
            fn (array $e) => new JobTypeValue($e['value']),
            array_values(array_filter($this->ordered(), fn (array $e) => ! ($e['hidden'] ?? false)))
        );
    }

    public function registerType(string $value, string $labelKey, int $order = 100, ?string $module = null): void
    {
        $this->register($value, [
            'value' => $value,
            'label_key' => $labelKey,
            'name' => null,
            'hidden' => false,
            'order' => $order,
            'module' => $module,
        ]);
    }

    public function hasType(string $value): bool
    {
        $this->ensureSynced();

        return $this->has($value);
    }

    /** @return string[] */
    public function values(): array
    {
        $this->ensureSynced();

        return array_map(fn (array $e) => $e['value'], $this->ordered());
    }

    /** @return JobTypeValue[] */
    public function types(): array
    {
        $this->ensureSynced();

        return array_map(fn (array $e) => new JobTypeValue($e['value']), $this->ordered());
    }

    public function label(string $value): string
    {
        $this->ensureSynced();
        $entry = $this->items[$value] ?? null;

        if ($entry === null) {
            return $value;
        }

        if (($entry['name'] ?? null) !== null) {
            return $entry['name'];
        }

        return __($entry['label_key']);
    }

    /** @return array<int, array{value: string, label_key: string, name: string|null, hidden: bool, order: int, module: string|null}> */
    private function ordered(): array
    {
        $entries = array_values($this->items);
        usort($entries, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        return $entries;
    }
}
