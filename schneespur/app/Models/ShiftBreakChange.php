<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftBreakChange extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'work_shift_id',
        'user_id',
        'action',
        'old_started_at',
        'old_ended_at',
        'new_started_at',
        'new_ended_at',
    ];

    protected function casts(): array
    {
        return [
            'old_started_at' => 'datetime',
            'old_ended_at' => 'datetime',
            'new_started_at' => 'datetime',
            'new_ended_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new \LogicException('ShiftBreakChange records are insert-only and cannot be updated.');
        }

        return parent::save($options);
    }

    public function workShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withAnonymized();
    }
}
