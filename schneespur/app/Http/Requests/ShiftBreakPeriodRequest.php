<?php

namespace App\Http\Requests;

use App\Exceptions\ShiftBreakException;
use App\Models\ShiftBreak;
use App\Support\LocalDay;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Pausenzeitraum aus zwei datetime-local-Feldern in der Betriebszone.
 * Wem die Schicht gehört und wer was darf, prüfen die Controller.
 */
class ShiftBreakPeriodRequest extends FormRequest
{
    private const FORMAT = 'Y-m-d\TH:i';

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'started_at' => ['required', 'string', 'date_format:'.self::FORMAT],
            'ended_at' => ['required', 'string', 'date_format:'.self::FORMAT],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['started_at' => __('workshift.col_started_at'), 'ended_at' => __('workshift.col_ended_at')];
    }

    /** Wert für ein datetime-local-Feld. */
    public static function inputValue(CarbonInterface $moment): string
    {
        return $moment->copy()->setTimezone(LocalDay::zone())->format(self::FORMAT);
    }

    /**
     * In der doppelten Stunde am Ende der Sommerzeit hat eine Eingabe zwei
     * Lesarten. Es gilt die kürzeste, die der ShiftBreakEditor annimmt.
     *
     * @param  Closure(CarbonInterface, CarbonInterface): mixed  $edit
     */
    public function apply(Closure $edit, ?ShiftBreak $stored = null): void
    {
        $periods = [];
        foreach ($this->moments('started_at', $stored?->started_at) as $start) {
            foreach ($this->moments('ended_at', $stored?->ended_at) as $end) {
                $periods[] = [$start, $end];
            }
        }
        $length = fn (array $p) => $p[1] > $p[0] ? $p[1]->getTimestamp() - $p[0]->getTimestamp() : PHP_INT_MAX;
        usort($periods, fn ($a, $b) => $length($a) <=> $length($b));

        $refusal = null;
        foreach ($periods as [$start, $end]) {
            try {
                $edit($start, $end);

                return;
            } catch (ShiftBreakException $e) {
                $refusal ??= $e;
            }
        }

        throw ValidationException::withMessages(['ended_at' => $refusal->getMessage()]);
    }

    /** @return non-empty-list<CarbonInterface> */
    private function moments(string $field, ?CarbonInterface $stored): array
    {
        $local = $this->validated($field);

        // Unverändert gelassen: gespeicherter Zeitpunkt samt Sekunden, die das Feld nicht zeigt.
        if ($stored !== null && self::inputValue($stored) === $local) {
            return [$stored];
        }

        $wall = Carbon::createFromFormat('!'.self::FORMAT, $local, 'UTC');
        $moments = [];
        foreach ([$wall->copy()->subDay(), $wall->copy()->addDay()] as $near) {
            $moment = $wall->copy()->subSeconds($near->setTimezone(LocalDay::zone())->getOffset());
            if (self::inputValue($moment) === $local) {
                $moments[$moment->getTimestamp()] = $moment;
            }
        }
        if ($moments === []) {
            throw ValidationException::withMessages([$field => __('me.time_skipped')]);
        }
        ksort($moments);

        return array_values($moments);
    }
}
