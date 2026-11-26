<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesFormatFixtures;
use Tests\TestCase;

/**
 * Die Benachrichtigungs-E-Mail ist Pflicht, sobald die automatische
 * Benachrichtigung an ist — die Empfänger standen aber auf „Nur Kunde", und
 * dann ging an die Adresse nie etwas. Das Formular stellt jetzt sichtbar um;
 * der Bestand wird bewußt nicht still umgestellt, nur markiert.
 */
class NotifyRecipientsPresetTest extends TestCase
{
    use CreatesFormatFixtures;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormatFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownFormatFixtures();
        parent::tearDown();
    }

    private function admin(): User
    {
        $user = User::create(['name' => 'Admin', 'email' => 'preset-notify@test.local', 'password' => Hash::make('x')]);
        $user->assignRole('admin');
        $user->dsgvo_informed_at = now();
        $user->confirmed_version = 99;
        $user->save();

        return $user->fresh();
    }

    public function test_form_wires_the_auto_switch(): void
    {
        $customer = Customer::create(['name' => 'Kunde']);

        $html = $this->actingAs($this->admin())
            ->get(route('admin.customers.objects.create', $customer))
            ->assertOk()
            ->assertSee(__('customer_object.notification_email_hint'))
            ->assertSee(__('customer_object.notify_recipients_auto_switched'))
            ->getContent();

        $this->assertMatchesRegularExpression('/<select[^>]*name="notify_recipients"[^>]*x-model="recipients"|<select[^>]*x-model="recipients"[^>]*name="notify_recipients"/s', $html);
        $this->assertMatchesRegularExpression('/name="notification_email"[^>]*x-on:input=|x-on:input=[^>]*name="notification_email"/s', $html);
    }

    public function test_list_flags_unused_notification_email(): void
    {
        $customer = Customer::create(['name' => 'Kunde']);
        CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Ungenutzt', 'auto_notify_email' => true, 'notification_email' => 'n@x.test', 'notify_recipients' => 'customer']);
        CustomerObject::create(['customer_id' => $customer->id, 'name' => 'Genutzt', 'auto_notify_email' => true, 'notification_email' => 'm@x.test', 'notify_recipients' => 'both']);

        $html = $this->actingAs($this->admin())
            ->get(route('admin.customers.objects.index', $customer))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, __('customer_object.notification_email_unused')));
    }
}
