<?php

namespace Tests\Feature;

use App\Services\SchneespurUpdater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ManualUpdateCompletionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/schneespur-manual-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir.'/target');
        file_put_contents($this->dir.'/target/VERSION', "9.9.9\n");
        file_put_contents($this->dir.'/state.json', json_encode(['current_version' => '1.2.1', 'last_counter' => 4]));

        config([
            'schneespur_update.install_dir'   => $this->dir.'/target',
            'schneespur_update.state_path'    => $this->dir.'/state.json',
            'schneespur_update.build_caches'  => false,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_complete_manual_update_migrates_and_commits_version(): void
    {
        $name = DB::table('migrations')->orderByDesc('id')->value('migration');
        DB::table('migrations')->where('migration', $name)->delete();

        $this->assertSame('9.9.9', app(SchneespurUpdater::class)->completeManualUpdate());

        $state = json_decode(file_get_contents($this->dir.'/state.json'), true);
        $this->assertSame('9.9.9', $state['current_version']);
        $this->assertSame(4, $state['last_counter']);
        $this->assertTrue(DB::table('migrations')->where('migration', $name)->exists());
    }
}
