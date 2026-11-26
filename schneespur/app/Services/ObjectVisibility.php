<?php

namespace App\Services;

use App\Models\CustomerObject;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Wer welches Objekt sieht — die einzige Stelle, die diese Regel kennt.
 *
 * Aus (Vorgabe): jeder Fahrer sieht alles, wie vor 1.3.0. An: ein Fahrer
 * sieht nur ihm zugewiesene Objekte; Admins und Fahrer mit „sieht alle
 * Objekte" sehen weiter alles. Listen, Startwege und Module fragen nur
 * diesen Dienst, nie die Tabelle customer_object_user direkt
 * (Moduldoku 28-OBJECT-VISIBILITY.md).
 */
class ObjectVisibility
{
    public const SETTING = 'driver_object_restriction';

    public function isEnabled(): bool
    {
        return (bool) Setting::get(self::SETTING, false);
    }

    public function seesAll(User $driver): bool
    {
        return ! $this->isEnabled() || $driver->isAdmin() || (bool) $driver->sees_all_objects;
    }

    public function canSee(User $driver, CustomerObject $object): bool
    {
        return $this->seesAll($driver)
            || $driver->assignedObjects()->whereKey($object->getKey())->exists();
    }

    /**
     * @return int[]|null null = alle
     */
    public function visibleObjectIds(User $driver): ?array
    {
        if ($this->seesAll($driver)) {
            return null;
        }

        return $driver->assignedObjects()->orderBy('customer_objects.id')->pluck('customer_objects.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Nimmt auch eine Relation an ($customer->objects(), Eager-Load-Closure).
     */
    public function scopeObjects(Builder|Relation $customerObjects, User $driver): Builder|Relation
    {
        $ids = $this->visibleObjectIds($driver);

        return $ids === null ? $customerObjects : $customerObjects->whereIn('customer_objects.id', $ids);
    }

    public function scopeCustomers(Builder $customers, User $driver): Builder
    {
        $ids = $this->visibleObjectIds($driver);

        return $ids === null ? $customers : $customers->whereHas('objects', fn (Builder $q) => $q->whereIn('customer_objects.id', $ids));
    }

    public function assign(User $driver, CustomerObject $object): void
    {
        $object->drivers()->syncWithoutDetaching([$driver->getKey()]);
    }

    public function unassign(User $driver, CustomerObject $object): void
    {
        $object->drivers()->detach($driver->getKey());
    }

    /**
     * @param  int[]  $driverIds
     */
    public function syncDrivers(CustomerObject $object, array $driverIds): void
    {
        $object->drivers()->sync(array_values(array_unique(array_map('intval', $driverIds))));
    }
}
