<?php

namespace App\Events\Shift;

use App\Models\ShiftBreak;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ShiftBreakStarted
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public ShiftBreak $break,
        public User $user,
    ) {}
}
