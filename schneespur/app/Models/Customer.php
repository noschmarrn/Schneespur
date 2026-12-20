<?php

namespace App\Models;

use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

class Customer extends Authenticatable
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'contact_name',
        'email',
        'phone',
        'street',
        'zip',
        'city',
        'state',
        'auto_notify_email',
        'notification_email',
        'locale',
        'password',
        'portal_enabled',
        'portal_show_gps',
        'portal_show_photos',
        'portal_show_driver_name',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Wer sich mit dieser Adresse am Portal anmeldet. customers.email ist nicht
     * eindeutig; Anmeldung und „Passwort vergessen“ müssen denselben Kunden meinen:
     * den ersten mit aktivem Zugang.
     *
     * @return array<string, mixed>
     */
    public static function portalCredentials(string $email): array
    {
        return [
            'email' => $email,
            'order' => fn ($query) => $query->orderByDesc('portal_enabled')->orderBy('id'),
        ];
    }

    /** Anrede in Mails: Ansprechpartner des Objekts, sonst des Kunden, sonst der Kunde – nie der Objektname. */
    public function greetingName(?CustomerObject $object = null): string
    {
        return $object?->contact_name ?: $this->contact_name ?: $this->name;
    }

    protected static function booted(): void
    {
        // Wer das Passwort ändert, will den noch offenen „Passwort vergessen“-Link nicht weiter gelten lassen.
        static::updated(function (Customer $customer) {
            if ($customer->wasChanged('password')) {
                DB::table(config('auth.passwords.customers.table'))->where('email', $customer->getOriginal('email'))->delete();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'auto_notify_email' => 'boolean',
            'password' => 'hashed',
            'portal_enabled' => 'boolean',
            'portal_show_gps' => 'boolean',
            'portal_show_photos' => 'boolean',
            'portal_show_driver_name' => 'boolean',
        ];
    }

    private const ADDRESS_FIELDS = ['street', 'zip', 'city', 'state'];

    public function hasOwnAddress(): bool
    {
        foreach (self::ADDRESS_FIELDS as $field) {
            if (filled($this->{$field})) {
                return true;
            }
        }

        return false;
    }

    /**
     * Was ein Dokument als Adresse dieses Kunden druckt.
     *
     * Die eigene Adresse, wenn eine eingetragen ist. Sonst die des Objekts,
     * aber nur, wenn es genau eines gibt — dann ist sie mit hoher
     * Wahrscheinlichkeit auch die des Kunden. Bei mehreren Objekten lieber
     * keine Adresse als die irgendeiner Wohnanlage.
     */
    public function documentAddressSource(): self|CustomerObject|null
    {
        if ($this->hasOwnAddress()) {
            return $this;
        }

        $objects = $this->relationLoaded('objects')
            ? $this->objects
            : $this->objects()->limit(2)->get();

        return $objects->count() === 1 ? $objects->first() : null;
    }

    public function objects(): HasMany
    {
        return $this->hasMany(CustomerObject::class);
    }

    public function serviceJobs(): HasMany
    {
        return $this->hasMany(Job::class);
    }

    public function notificationLogs(): MorphMany
    {
        return $this->morphMany(NotificationLog::class, 'notifiable');
    }
}
