<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rootstock_backup_test_'.uniqid();
        mkdir($this->tempDir.DIRECTORY_SEPARATOR.'local', 0775, true);
        mkdir($this->tempDir.DIRECTORY_SEPARATOR.'external', 0775, true);

        $service = new BackupService(
            $this->tempDir.DIRECTORY_SEPARATOR.'local',
            $this->tempDir.DIRECTORY_SEPARATOR.'external',
            $this->tempDir.DIRECTORY_SEPARATOR.'test.sqlite',
        );
        $this->app->instance(BackupService::class, $service);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
        parent::tearDown();
    }

    public function test_authenticated_user_can_create_list_and_download_backup(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->post('/backups', ['label' => 'test'])
            ->assertSessionHas('success');

        $backups = app(BackupService::class)->listSnapshots();
        $this->assertCount(1, $backups);
        $snap = $backups[0];
        $this->assertTrue($snap['mirrored']);
        $this->assertSame('ok', $snap['integrity_check']);
        $this->assertSame(1, $snap['row_counts']['users']);

        $this->actingAs($user)
            ->get('/backups')
            ->assertStatus(200);

        $this->actingAs($user)
            ->get("/backups/{$snap['name']}/download/sqlite")
            ->assertStatus(200);

        $this->actingAs($user)
            ->get("/backups/{$snap['name']}/download/json")
            ->assertStatus(200);
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
