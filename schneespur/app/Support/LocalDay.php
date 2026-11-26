<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Lokale Kalendertage des Betriebs (display_timezone) als halboffene
 * UTC-Intervalle [start, endExclusive). Gespeichert wird in UTC; ohne diese
 * Umrechnung schnitten Auswertungen, PDFs, CSV und Saison die Tage an
 * UTC-Mitternacht — in Chicago landete ein Einsatz um 20:00 im Folgetag.
 * Halboffen statt endOfDay(): stimmt auch am 23-Stunden-Tag der Zeitumstellung.
 */
final class LocalDay
{
    public static function zone(): string
    {
        return (string) config('app.display_timezone', 'UTC');
    }

    public static function startUtc(string|CarbonInterface $localDate): Carbon
    {
        return self::localMidnight($localDate)->utc();
    }

    public static function endExclusiveUtc(string|CarbonInterface $localDate): Carbon
    {
        return self::localMidnight($localDate)->addDay()->utc();
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon} [Beginn, exklusives Ende], leere/ungültige Eingaben → null
     */
    public static function range(?string $from, ?string $to): array
    {
        return [
            self::isDate($from) ? self::startUtc($from) : null,
            self::isDate($to) ? self::endExclusiveUtc($to) : null,
        ];
    }

    /**
     * Heutiges lokales Datum als schlichtes Datum (00:00 in der App-Zone) —
     * nicht in lokaler Zone: sonst verglich SeasonService/PeriodRevenue es als
     * Zeitpunkt mit UTC-Daten und zählte z. B. im April die Saisonpauschale.
     */
    public static function today(): Carbon
    {
        return Carbon::parse(Carbon::now(self::zone())->format('Y-m-d'));
    }

    public static function localDate(CarbonInterface $moment): string
    {
        return $moment->copy()->setTimezone(self::zone())->format('Y-m-d');
    }

    private static function localMidnight(string|CarbonInterface $localDate): Carbon
    {
        $date = $localDate instanceof CarbonInterface ? $localDate->format('Y-m-d') : $localDate;

        if (! self::isDate($date)) {
            throw new \InvalidArgumentException("Kein Datum (Y-m-d): {$date}");
        }

        return Carbon::createFromFormat('!Y-m-d', $date, self::zone());
    }

    private static function isDate(?string $value): bool
    {
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
