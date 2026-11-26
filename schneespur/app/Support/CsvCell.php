<?php

namespace App\Support;

/**
 * Schutz gegen Formel-Einschleusung in CSV-Exporten (CWE-1236).
 *
 * Maskiert wird mit einem vorangestellten Apostroph, wenn eine Zelle mit
 * = + - @ Tab oder CR beginnt. Ausgenommen sind Zellen, die nur eine Zahl
 * sind (auch negativ, mit Tausender- und Dezimaltrennern aller Regionen):
 * „-3,5" soll in der Tabellenkalkulation eine Zahl bleiben. Genau das kann
 * League\Csv\EscapeFormula nicht — es maskierte jede negative Zahl.
 */
final class CsvCell
{
    private const TRIGGERS = ['=', '+', '-', '@', "\t", "\r"];

    private const NUMBER = '/^[-+]?[\d\s.,\x{00A0}\x{202F}\']+$/u';

    public static function escape(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        if (! in_array($value[0], self::TRIGGERS, true)) {
            return $value;
        }

        if (preg_match(self::NUMBER, $value) === 1 && preg_match('/\d/', $value) === 1) {
            return $value;
        }

        return "'".$value;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public static function escapeRow(array $row): array
    {
        return array_map(self::escape(...), $row);
    }
}
