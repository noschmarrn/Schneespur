<?php

namespace App\Enums;

/**
 * Salz am Objekt. „Nicht angegeben" ist kein Fall, sondern NULL am Objekt:
 * dann zeigt der Fahrer-Hinweis keine Salz-Zeile.
 */
enum SaltPolicy: string
{
    case Allowed = 'allowed';
    case Forbidden = 'forbidden';
}
