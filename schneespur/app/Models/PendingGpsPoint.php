<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Verspäteter Standort, zu dem noch kein Einsatz bekannt ist. Schreiben nur über App\Services\PendingGpsPoints. */
class PendingGpsPoint extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'lat', 'lon', 'timestamp', 'altitude', 'battery', 'velocity', 'accuracy'];

    protected function casts(): array
    {
        return ['lat' => 'float', 'lon' => 'float', 'timestamp' => 'integer'];
    }
}
