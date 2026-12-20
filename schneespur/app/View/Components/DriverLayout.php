<?php

namespace App\View\Components;

use Illuminate\View\Component;
use Illuminate\View\View;

class DriverLayout extends Component
{
    public function __construct(public ?string $shiftStatus = null)
    {
        // Seiten ohne Angabe zeigten sonst auch in laufender Schicht „Keine Schicht“.
        $this->shiftStatus ??= auth()->user()?->workShifts()->whereNull('ended_at')->exists() ? 'active' : 'inactive';
    }

    public function render(): View
    {
        return view('layouts.driver');
    }
}
