<?php

namespace App\Models;

use Database\Factories\WorkShiftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkShift extends Model
{
    /** @use HasFactory<WorkShiftFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'started_at',
        'ended_at',
        'notes',
        'is_manual',
        'paid_break_max_minutes',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'is_manual' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(Job::class);
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(ShiftBreak::class)->orderBy('started_at');
    }

    public function breakChanges(): HasMany
    {
        return $this->hasMany(ShiftBreakChange::class)->orderBy('id');
    }
}
