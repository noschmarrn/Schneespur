<?php

namespace App\Services\Notification;

use App\Models\Customer;
use App\Models\CustomerObject;

/**
 * Die eine Stelle, die entscheidet, an wen eine Kunden-Mail zu einem Objekt
 * geht. Vorher stand diese Regel dreimal im Code (Nachweis-Mail, Bericht-Mail,
 * deren Vorprüfung im Controller) — und alle drei übersahen die
 * Benachrichtigungs-E-Mail am Objekt.
 *
 * `?:` statt `??`: ein leer gespeicherter Text gilt als „nicht angegeben".
 */
final class NotificationRecipients
{
    /**
     * @return string[]
     */
    public static function forObject(?CustomerObject $object, Customer $customer): array
    {
        $customerEmail = ($customer->notification_email ?: null) ?? ($customer->email ?: null);

        if ($object === null) {
            return $customerEmail ? [$customerEmail] : [];
        }

        $mode = $object->notify_recipients ?? 'customer';
        $objectEmail = ($object->notification_email ?: null) ?? ($object->contact_email ?: null);

        $recipients = [];

        if (in_array($mode, ['customer', 'both'], true) && $customerEmail) {
            $recipients[] = $customerEmail;
        }

        if (in_array($mode, ['object', 'both'], true) && $objectEmail) {
            $recipients[] = $objectEmail;
        }

        return $recipients;
    }
}
