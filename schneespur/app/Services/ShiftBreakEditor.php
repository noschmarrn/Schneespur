<?php

namespace App\Services;

use App\Exceptions\ShiftBreakException;
use App\Models\Job;
use App\Models\ShiftBreak;
use App\Models\ShiftBreakChange;
use App\Models\User;
use App\Models\WorkShift;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Pausen beendeter Schichten nachträglich ändern, immer mit Protokollzeile.
 * Wer was darf, prüfen die Controller; hier gelten Richtung, Zeitraum und Überschneidungen.
 */
class ShiftBreakEditor
{
    public function add(WorkShift $shift, User $actor, CarbonInterface $start, CarbonInterface $end): ShiftBreak
    {
        return DB::transaction(function () use ($shift, $actor, $start, $end) {
            $shift = $this->finishedShift($shift->id);
            [$start, $end] = $this->range($shift, $start, $end);
            $this->assertFree($shift, null, $start, $end);

            $break = ShiftBreak::create(['work_shift_id' => $shift->id, 'started_at' => $start, 'ended_at' => $end]);
            $this->log($shift, $actor, 'add', null, $break);

            return $break;
        });
    }

    public function extend(ShiftBreak $break, User $actor, CarbonInterface $start, CarbonInterface $end): ShiftBreak
    {
        return $this->change($break, $actor, 'extend', $start, $end, function (ShiftBreak $b, Carbon $s, Carbon $e) {
            if ($s->gt($b->started_at) || $e->lt($b->ended_at) || ($s->eq($b->started_at) && $e->eq($b->ended_at))) {
                throw ShiftBreakException::notExtending();
            }
        });
    }

    public function shorten(ShiftBreak $break, User $actor, CarbonInterface $start, CarbonInterface $end): ShiftBreak
    {
        return $this->change($break, $actor, 'shorten', $start, $end, function (ShiftBreak $b, Carbon $s, Carbon $e) {
            if ($s->lt($b->started_at) || $e->gt($b->ended_at) || ($s->eq($b->started_at) && $e->eq($b->ended_at))) {
                throw ShiftBreakException::notShortening();
            }
        });
    }

    public function delete(ShiftBreak $break, User $actor): void
    {
        DB::transaction(function () use ($break, $actor) {
            $shift = $this->finishedShift($break->work_shift_id);
            $break = ShiftBreak::whereKey($break->id)->lockForUpdate()->firstOrFail();
            $this->log($shift, $actor, 'delete', $break, null);
            $break->delete();
        });
    }

    private function change(ShiftBreak $break, User $actor, string $action, CarbonInterface $start, CarbonInterface $end, \Closure $direction): ShiftBreak
    {
        return DB::transaction(function () use ($break, $actor, $action, $start, $end, $direction) {
            $shift = $this->finishedShift($break->work_shift_id);
            // Das übergebene Modell kann veraltet sein: erst nach der Sperre lesen.
            $break = ShiftBreak::whereKey($break->id)->lockForUpdate()->firstOrFail();
            if ($break->ended_at === null) {
                throw ShiftBreakException::breakOpen();
            }
            [$start, $end] = $this->range($shift, $start, $end);
            $direction($break, $start, $end);
            $this->assertFree($shift, $break, $start, $end);

            $old = $break->replicate();
            $break->update(['started_at' => $start, 'ended_at' => $end]);
            $this->log($shift, $actor, $action, $old, $break);

            return $break;
        });
    }

    private function finishedShift(int $id): WorkShift
    {
        // Wie startShift: erst der Fahrer, dann die Schicht, sonst sperren zwei Nachträge verschiedene Zeilen.
        User::whereKey(WorkShift::findOrFail($id)->user_id)->lockForUpdate()->first();
        $shift = WorkShift::whereKey($id)->lockForUpdate()->firstOrFail();

        if ($shift->ended_at === null) {
            throw ShiftBreakException::shiftRunning();
        }

        return $shift;
    }

    /** Die Datenbank kennt nur ganze Sekunden; Vergleiche mit gespeicherten Zeiten müssen das auch. */
    private function range(WorkShift $shift, CarbonInterface $start, CarbonInterface $end): array
    {
        // Laravel speichert die Wanduhr: erst nach UTC, dann auf ganze Sekunden.
        $start = Carbon::instance($start)->utc()->startOfSecond();
        $end = Carbon::instance($end)->utc()->startOfSecond();

        if ($end->lte($start)) {
            throw ShiftBreakException::endNotAfterStart();
        }

        if ($start->lt($shift->started_at) || $end->gt($shift->ended_at)) {
            throw ShiftBreakException::outsideShift();
        }

        return [$start, $end];
    }

    /** Halboffene Zeiträume gegen Einsätze und andere Pausen aller Schichten des Fahrers (Nachträge eingeschlossen). */
    private function assertFree(WorkShift $shift, ?ShiftBreak $own, Carbon $start, Carbon $end): void
    {
        $job = Job::where('user_id', $shift->user_id)
            ->where('started_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $start))
            ->orderBy('started_at')->lockForUpdate()->first();

        if ($job) {
            throw ShiftBreakException::overlapsJob($job->started_at, $job->ended_at);
        }

        $other = ShiftBreak::whereRelation('workShift', 'user_id', $shift->user_id)
            ->when($own, fn ($q) => $q->whereKeyNot($own->id))
            ->where('started_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('ended_at')
                ->orWhere(fn ($q) => $q->where('ended_at', '>', $start)->whereColumn('ended_at', '>', 'started_at')))
            ->orderBy('started_at')->lockForUpdate()->first();

        if ($other) {
            throw ShiftBreakException::overlapsBreak($other->started_at, $other->ended_at);
        }
    }

    private function log(WorkShift $shift, User $actor, string $action, ?ShiftBreak $old, ?ShiftBreak $new): void
    {
        ShiftBreakChange::create([
            'work_shift_id' => $shift->id,
            'user_id' => $actor->id,
            'action' => $action,
            'old_started_at' => $old?->started_at,
            'old_ended_at' => $old?->ended_at,
            'new_started_at' => $new?->started_at,
            'new_ended_at' => $new?->ended_at,
        ]);
    }
}
