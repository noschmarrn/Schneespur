<?php

namespace App\Support;

use App\Models\ShiftBreak;
use App\Models\WorkShift;

/**
 * Arbeitszeit einer Schicht in Sekunden, nur der Anteil, den keine andere
 * Schicht des Fahrers schon abdeckt. Entsteht ausschließlich in WorkTime.
 */
final readonly class ShiftWorkTime
{
    /** @param array<int, true> $paidBreakIds */
    public function __construct(
        public WorkShift $shift,
        public int $shiftSeconds,
        public int $breakSeconds,
        public int $deductedSeconds,
        public int $workSeconds,
        public bool $contained,
        public bool $running,
        private array $paidBreakIds,
    ) {}

    public function isPaidBreak(ShiftBreak $b): bool
    {
        return isset($this->paidBreakIds[$b->id]);
    }
}
