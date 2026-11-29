<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Einsatzart (eingebaut oder vom Admin angelegt); Tabelle job_types. */
class JobTypeDefinition extends Model
{
    protected $table = 'job_types';

    protected $fillable = ['key', 'name', 'is_builtin', 'is_hidden', 'sort_order'];

    protected $casts = [
        'is_builtin' => 'boolean',
        'is_hidden' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
