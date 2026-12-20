<?php

namespace Tests\Feature;

use App\Services\SchneespurUpdater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class UpdateChannelTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $statePath;

    private string $secretKey;

    private string $publicKeyB64;

    protected function setUp(): void
    {
        parent::setUp();

        $pair = sodium_crypto_sign_keypair();
        $this->secretKey    = sodium_crypto_sign_secretkey($pair);
        $this->publicKeyB64 = base64_encode(sodium_crypto_sign_publickey($pair));

        $this->statePath = sys_get_temp_dir().'/schneespur-channel-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($this->statePath, json_encode(['current_version' => '1.4.0', 'last_counter' => 24]));

        config([
            'schneespur_update.root_pubkey_b64' => $this->publicKeyB64,
            'schneespur_update.state_path'      => $this->statePath,
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->statePath);

        parent::tearDown();
    }

    private function signed(string $key, array $data): array
    {
        return [$key => $data, 'signature' => base64_encode(
            sodium_crypto_sign_detached(SchneespurUpdater::canonicalJson($data), $this->secretKey)
        )];
    }

    private function serve(string $version, int $counter, string $sha256 = 'aaa'): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*/api/signing/trust' => Http::response($this->signed('trust', [
                'trust_version' => 1,
                'expires_at'    => now()->addYear()->toIso8601String(),
                'valid_keys'    => [['key_id' => 'k1', 'pubkey_b64' => $this->publicKeyB64]],
                'revoked_keys'  => [],
            ])),
            '*/manifest*' => Http::response($this->signed('manifest', [
                'project'                 => 'schneespur',
                'manifest_schema_version' => 2,
                'key_id'                  => 'k1',
                'version'                 => $version,
                'counter'                 => $counter,
                'sha256'                  => $sha256,
            ])),
        ]);
    }

    private function assertManifestUrl(string $suffix): void
    {
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/projects/schneespur/manifest'.$suffix));
    }

    public function test_asks_for_the_stable_manifest_by_default(): void
    {
        $this->serve('1.5.0', 25);

        $this->assertSame('1.5.0', (new SchneespurUpdater)->checkForUpdate()['version']);
        $this->assertManifestUrl('');
    }

    public function test_asks_for_the_beta_manifest_when_configured(): void
    {
        config(['schneespur_update.channel' => 'beta']);
        $this->serve('1.5.0', 25);

        $this->assertSame('1.5.0', (new SchneespurUpdater)->checkForUpdate()['version']);
        $this->assertManifestUrl('?channel=beta');
    }

    public function test_released_beta_with_higher_counter_is_up_to_date(): void
    {
        $this->serve('1.4.0', 25);

        $this->assertNull((new SchneespurUpdater)->checkForUpdate());
    }

    private function installed(string $sha256): void
    {
        file_put_contents($this->statePath, json_encode([
            'current_version' => '1.4.0', 'last_counter' => 24, 'installed_sha256' => $sha256,
        ]));
    }

    public function test_beta_channel_offers_a_corrected_build_of_the_same_version(): void
    {
        config(['schneespur_update.channel' => 'beta']);
        $this->installed('old');
        $this->serve('1.4.0', 25, 'new');

        $this->assertSame('new', (new SchneespurUpdater)->checkForUpdate()['sha256'] ?? null);
    }

    public function test_beta_channel_is_up_to_date_when_the_tested_build_is_released(): void
    {
        config(['schneespur_update.channel' => 'beta']);
        $this->installed('same');
        $this->serve('1.4.0', 25, 'same');

        $this->assertNull((new SchneespurUpdater)->checkForUpdate());
    }

    public function test_beta_channel_does_not_reoffer_a_version_of_unknown_build(): void
    {
        config(['schneespur_update.channel' => 'beta']);
        $this->serve('1.4.0', 25, 'new');

        $this->assertNull((new SchneespurUpdater)->checkForUpdate());
    }

    public function test_stable_channel_ignores_a_different_build_of_the_same_version(): void
    {
        $this->installed('old');
        $this->serve('1.4.0', 25, 'new');

        $this->assertNull((new SchneespurUpdater)->checkForUpdate());
    }

    public function test_older_version_with_higher_counter_is_not_offered(): void
    {
        $this->serve('1.3.2', 25);

        $this->assertNull((new SchneespurUpdater)->checkForUpdate());
        $this->assertFalse((new SchneespurUpdater)->getState()['last_check']['has_update']);
    }

    public function test_version_is_compared_numerically(): void
    {
        $this->serve('1.10.0', 25);

        $this->assertSame('1.10.0', (new SchneespurUpdater)->checkForUpdate()['version']);
    }

    public function test_lower_counter_is_still_reported_as_rollback(): void
    {
        $this->serve('1.3.1', 23);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rollback-Versuch');

        (new SchneespurUpdater)->checkForUpdate();
    }

    private function committed(string $version, string $sha256 = ''): array
    {
        config(['app.version' => $version]);
        (new SchneespurUpdater)->commitState(['version' => $version, 'counter' => 25, 'sha256' => $sha256]);

        return (new SchneespurUpdater)->getState()['last_check'];
    }

    public function test_installed_update_is_no_longer_reported_before_the_next_check(): void
    {
        config(['app.version' => '1.4.0']);
        $this->serve('1.5.0', 25);
        (new SchneespurUpdater)->checkForUpdate();
        $this->assertTrue((new SchneespurUpdater)->getState()['last_check']['has_update']);

        $this->assertFalse($this->committed('1.5.0', 'aaa')['has_update']);
        $this->assertFalse($this->committed('1.5.0')['has_update'], 'per FTP eingespielt');
    }

    public function test_check_stored_by_an_older_version_is_not_reported_after_the_install(): void
    {
        file_put_contents($this->statePath, json_encode([
            'current_version' => '1.4.0', 'last_counter' => 24, 'installed_sha256' => 'aaa',
            'last_check'      => ['checked_at' => now()->toIso8601String(), 'has_update' => true, 'latest_version' => '1.4.0'],
        ]));
        config(['app.version' => '1.4.0']);

        $this->view('admin.dashboard.widgets.update-check', [
            'widget' => ['data' => ['updateState' => (new SchneespurUpdater)->getState()]],
        ])->assertSee(__('update.dashboard_up_to_date'))->assertDontSee(__('update.dashboard_update_available'));
    }

    public function test_corrected_beta_stays_reported_until_it_is_installed(): void
    {
        config(['schneespur_update.channel' => 'beta', 'app.version' => '1.4.0']);
        $this->installed('old');
        $this->serve('1.4.0', 25, 'new');
        (new SchneespurUpdater)->checkForUpdate();

        $this->assertTrue((new SchneespurUpdater)->getState()['last_check']['has_update']);
        $this->assertFalse($this->committed('1.4.0', 'new')['has_update']);
    }
}
