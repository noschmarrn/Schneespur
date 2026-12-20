<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Zeitpunkt einer offline erfaßten Fahreraktion.
 *
 * Die Offline-Warteschlange schickt mit, wann der Fahrer wirklich gedrückt
 * hat (Millisekunden seit Epoch, Geräteuhr). Ohne diesen Wert stempelte der
 * Server die Zeit, zu der das Handy wieder Netz hatte — beim Stundenpreis
 * wurde die Zeit ohne Empfang mit abgerechnet (1.2.1, bekannte Einschränkung).
 *
 * Die Geräteuhr ist nicht vertrauenswürdig. Regeln, in dieser Reihenfolge:
 * fehlt/unbrauchbar → jetzt; in der Zukunft → jetzt; älter als 24 h → jetzt
 * (mit Log); vor der Untergrenze → Untergrenze. Damit kippt die Reihenfolge
 * Schicht → Einsatz → Ende nie.
 */
final class ClientMoment
{
    public const MAX_AGE_HOURS = 24;

    public static function resolve(mixed $clientMs, ?CarbonInterface $notBefore = null, ?CarbonInterface $now = null, bool $acceptOlderThanMaxAge = false): Carbon
    {
        $now = Carbon::instance($now ?? Carbon::now());

        $moment = self::raw($clientMs, $now);

        if ($moment === null || $moment->equalTo($now)) {
            return $now;
        }

        // Einsatzende (Michael, 2026-11-26): mit Untergrenze ist auch ein alter
        // Wert plausibler als „jetzt" — sonst dauerte der Einsatz über einen Tag.
        if (self::isTooOld($moment, $now) && ! ($acceptOlderThanMaxAge && $notBefore !== null)) {
            Log::info('client_moment_too_old', ['client_ms' => (int) $clientMs, 'now' => $now->toIso8601String()]);

            return $now;
        }

        if ($notBefore !== null && $moment->lessThan($notBefore)) {
            return Carbon::instance($notBefore);
        }

        return $moment;
    }

    /**
     * Der gemeldete Zeitpunkt ohne Untergrenze und Altersgrenze: damit findet
     * der Dienst die gemeinte Schicht und erkennt Wiederholungen.
     * Unbrauchbar → null, in der Zukunft → jetzt.
     */
    public static function raw(mixed $clientMs, ?CarbonInterface $now = null): ?Carbon
    {
        if (! is_numeric($clientMs) || (int) $clientMs <= 0) {
            return null;
        }

        $now = Carbon::instance($now ?? Carbon::now());
        $moment = Carbon::createFromTimestampMs((int) $clientMs)->setTimezone($now->getTimezone());

        return $moment->greaterThan($now) ? $now : $moment;
    }

    public static function isTooOld(CarbonInterface $moment, ?CarbonInterface $now = null): bool
    {
        return $moment->lessThan(Carbon::instance($now ?? Carbon::now())->subHours(self::MAX_AGE_HOURS));
    }
}
