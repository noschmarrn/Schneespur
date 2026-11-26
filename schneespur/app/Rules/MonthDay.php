<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Ein Tag im Jahr als „MM-TT" (Saisongrenzen). Geprüft gegen ein Schaltjahr,
 * damit der 29. Februar erlaubt bleibt. Ohne diese Prüfung lief „02-30" in
 * Carbon still auf den 2. März über.
 */
final class MonthDay implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^(\d{2})-(\d{2})$/', $value, $m) !== 1
            || ! checkdate((int) $m[1], (int) $m[2], 2024)) {
            $fail('validation.month_day')->translate();
        }
    }
}
