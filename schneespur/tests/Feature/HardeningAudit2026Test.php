<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\User;
use App\Services\Installer\EnvFileWriter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Härtungspunkte aus dem Security-Audit 2026-11 (Plan 9). */
class HardeningAudit2026Test extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        @mkdir(storage_path('app'), 0755, true);
        file_put_contents(storage_path('app/installed.lock'), 'test');
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/installed.lock'));

        parent::tearDown();
    }

    public function test_portal_email_change_requires_the_current_password(): void
    {
        Mail::fake();
        $customer = Customer::create(['name' => 'C', 'email' => 'c@test.local', 'password' => 'old-pass-123', 'portal_enabled' => true]);

        $this->actingAs($customer, 'customer')
            ->patch(route('portal.profile.update'), ['email' => 'evil@test.local', 'locale' => 'de'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame('c@test.local', $customer->fresh()->email);

        $this->actingAs($customer, 'customer')
            ->patch(route('portal.profile.update'), ['email' => 'new@test.local', 'locale' => 'de', 'current_password' => 'old-pass-123'])
            ->assertSessionHasNoErrors();
        $this->assertSame('new@test.local', $customer->fresh()->email);
    }

    public function test_portal_locale_change_alone_needs_no_password(): void
    {
        $customer = Customer::create(['name' => 'C', 'email' => 'c@test.local', 'password' => 'old-pass-123', 'portal_enabled' => true]);

        $this->actingAs($customer, 'customer')
            ->patch(route('portal.profile.update'), ['email' => 'c@test.local', 'locale' => 'en'])
            ->assertSessionHasNoErrors();
    }

    public function test_owntracks_blocks_after_repeated_wrong_passwords(): void
    {
        $user = User::create(['name' => 'd', 'email' => 'd@test.local', 'password' => Hash::make('x')]);
        $user->forceFill(['owntracks_username' => 'driver-1-abcd', 'owntracks_password_hash' => Hash::make('right-pass')])->save();

        $payload = ['_type' => 'location', 'lat' => 48.1, 'lon' => 11.5, 'tst' => time()];
        for ($i = 0; $i < 10; $i++) {
            $this->withHeaders(['Authorization' => 'Basic '.base64_encode('driver-1-abcd:wrong')])
                ->postJson('/api/owntracks', $payload)->assertStatus(401);
        }

        $this->withHeaders(['Authorization' => 'Basic '.base64_encode('driver-1-abcd:right-pass')])
            ->postJson('/api/owntracks', $payload)->assertStatus(429);
    }

    public function test_owntracks_correct_credentials_are_not_throttled_by_volume(): void
    {
        $user = User::create(['name' => 'd', 'email' => 'd@test.local', 'password' => Hash::make('x')]);
        $user->forceFill(['owntracks_username' => 'driver-1-abcd', 'owntracks_password_hash' => Hash::make('right-pass')])->save();

        $payload = ['_type' => 'location', 'lat' => 48.1, 'lon' => 11.5, 'tst' => time()];
        for ($i = 0; $i < 30; $i++) {
            $this->withHeaders(['Authorization' => 'Basic '.base64_encode('driver-1-abcd:right-pass')])
                ->postJson('/api/owntracks', $payload)->assertOk();
        }
    }

    public function test_env_writer_keeps_dollar_sequences_literally(): void
    {
        $env = base_path('.env');
        $backup = is_file($env) ? file_get_contents($env) : null;
        try {
            file_put_contents($env, "MAIL_PASSWORD=old\n");
            (new EnvFileWriter)->set('MAIL_PASSWORD', 'ab$1cd$0ef');
            $this->assertStringContainsString('MAIL_PASSWORD=ab$1cd$0ef', file_get_contents($env));
        } finally {
            $backup === null ? @unlink($env) : file_put_contents($env, $backup);
        }
    }

    public function test_customer_report_mail_rejects_an_object_of_another_customer(): void
    {
        Mail::fake();
        $admin = User::create(['name' => 'a', 'email' => 'a@test.local', 'password' => Hash::make('x')]);
        $admin->assignRole('admin');
        $a = Customer::create(['name' => 'A', 'email' => 'a-c@test.local']);
        $b = Customer::create(['name' => 'B', 'email' => 'b-c@test.local']);
        $objB = CustomerObject::create(['customer_id' => $b->id, 'name' => 'B-Obj']);

        $this->actingAs($admin)
            ->post(route('admin.overview.customer-report.email'), [
                'customer_id' => $a->id,
                'customer_object_id' => $objB->id,
                'from' => '2026-01-01',
                'to' => '2026-01-31',
            ])
            ->assertSessionHasErrors('customer_object_id');
    }

    public function test_storage_fallback_does_not_serve_private_files_without_a_registered_prefix(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('modulefiles/secret.txt', 'PRIVATE');

        $response = $this->get('/storage/modulefiles/secret.txt');

        $this->assertStringNotContainsString('PRIVATE', $response->getContent());
    }
}
