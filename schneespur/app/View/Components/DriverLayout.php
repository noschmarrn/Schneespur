<?php

namespace App\View\Components;

use Illuminate\View\Component;
use Illuminate\View\View;

class DriverLayout extends Component
{
    public function __construct(public ?string $shiftStatus = null)
    {
        // Seiten ohne Angabe zeigten sonst auch in laufender Schicht „Keine Schicht“.
        if ($this->shiftStatus === null) {
            $shift = auth()->user()?->workShifts()->whereNull('ended_at')->latest('started_at')->first();
            $this->shiftStatus = match (true) {
                $shift === null => 'inactive',
                $shift->breaks()->whereNull('ended_at')->exists() => 'on_break',
                default => 'active',
            };
        }
    }

    public function render(): View
    {
        return view('layouts.driver');
    }
}
