<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use PDO;
use Tests\TestCase;

class DeploymentReadinessTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rootstock_deploy_test_'.uniqid();
        mkdir($this->tempDir.DIRECTORY_SEPARATOR.'local', 0775, true);
        mkdir($this->tempDir.DIRECTORY_SEPARATOR.'external', 0775, true);
    }

    protected function tearDown(): void
    {
        putenv('ROOTSTOCK_ADMIN_PASSWORD');
        putenv('ROOTSTOCK_ADMIN_USERNAME');
        $this->removeDir($this->tempDir);
        parent::tearDown();
    }

    public function test_ensure_admin_command_creates_initial_admin_only_when_empty(): void
    {
        config([
            'rootstock.admin.username' => 'nursery_boss',
            'rootstock.admin.password' => 'StrongPass99!',
        ]);

        $this->artisan('rootstock:ensure-admin')->assertExitCode(0);

        $this->assertSame(1, User::count());
        $admin = User::where('username', 'nursery_boss')->firstOrFail();
        $this->assertSame('active', $admin->status);
        $this->assertTrue(Hash::check('StrongPass99!', $admin->password));

        // Second run must skip cleanly without duplicating or altering
        config(['rootstock.admin.password' => 'DifferentPass!']);
        $this->artisan('rootstock:ensure-admin')->assertExitCode(0);
        $this->assertSame(1, User::count());
        $this->assertTrue(Hash::check('StrongPass99!', $admin->fresh()->password));
    }

    public function test_backup_service_respects_cached_rootstock_config(): void
    {
        config([
            'rootstock.backup_dir' => $this->tempDir.DIRECTORY_SEPARATOR.'local',
            'rootstock.external_backup_dir' => '',
        ]);

        $service = new BackupService();

        $this->assertSame($this->tempDir.DIRECTORY_SEPARATOR.'local', $service->getLocalRoot());
        $this->assertSame('', $service->getExternalRoot());
    }

    public function test_upload_restore_validates_and_replaces_sqlite_database_safely(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $liveDbPath = $this->tempDir.DIRECTORY_SEPARATOR.'live.sqlite';
        file_put_contents($liveDbPath, '');
        $initPdo = new PDO('sqlite:'.$liveDbPath);
        $initPdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
        $initPdo->exec("INSERT INTO users (id, username) VALUES (1, 'old_admin')");
        unset($initPdo);

        $service = new BackupService(
            $this->tempDir.DIRECTORY_SEPARATOR.'local',
            $this->tempDir.DIRECTORY_SEPARATOR.'external',
            $liveDbPath,
        );
        $this->app->instance(BackupService::class, $service);

        // Reject invalid non-SQLite file cleanly
        $badFile = UploadedFile::fake()->createWithContent('corrupt.sqlite', str_repeat('not-sqlite-', 20));
        $this->actingAs($user)
            ->post('/backups/upload-restore', ['backup_file' => $badFile])
            ->assertSessionHas('error');

        // Build a valid RootStock v2 backup SQLite file
        $validBackupPath = $this->tempDir.DIRECTORY_SEPARATOR.'incoming.sqlite';
        $pdo = new PDO('sqlite:'.$validBackupPath);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
        $pdo->exec('CREATE TABLE plants (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY, first_name TEXT)');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT)');
        $pdo->exec("INSERT INTO users (id, username) VALUES (99, 'restored_boss')");
        $pdo->exec("INSERT INTO plants (id, name) VALUES (1, 'Guimaras Mango')");
        unset($pdo);

        $upload = new UploadedFile($validBackupPath, 'v2-railway-backup.sqlite', 'application/x-sqlite3', null, true);

        $this->actingAs($user)
            ->post('/backups/upload-restore', ['backup_file' => $upload])
            ->assertSessionHas('success');

        // Safety pre-restore snapshot created & live file replaced
        $snapshots = $service->listSnapshots();
        $this->assertNotEmpty($snapshots);
        $this->assertStringStartsWith('v2-pre-upload-restore-', $snapshots[0]['name']);

        $verifyPdo = new PDO('sqlite:'.$liveDbPath);
        $restoredPlant = $verifyPdo->query('SELECT name FROM plants WHERE id = 1')->fetchColumn();
        $restoredUser = $verifyPdo->query('SELECT username FROM users WHERE id = 99')->fetchColumn();
        unset($verifyPdo);

        $this->assertSame('Guimaras Mango', $restoredPlant);
        $this->assertSame('restored_boss', $restoredUser);
    }

    public function test_login_rate_limits_repeated_failed_attempts(): void
    {
        User::create([
            'username' => 'owner',
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => 'CorrectPass1!',
            'status' => 'active',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'login' => 'owner',
                'password' => 'WrongPass!',
            ])->assertSessionHasErrors('login');
        }

        // 6th attempt gets throttled
        $response = $this->post('/login', [
            'login' => 'owner',
            'password' => 'CorrectPass1!',
        ]);
        $response->assertSessionHasErrors('login');
        $this->assertGuest();

        $errors = session('errors')->getBag('default')->get('login');
        $this->assertStringContainsString('Too many login attempts', $errors[0]);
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
