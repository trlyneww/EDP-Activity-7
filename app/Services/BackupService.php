<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PDO;
use RuntimeException;

class BackupService
{
    private const CORE_TABLES = [
        'users',
        'classifications',
        'customers',
        'plants',
        'inventory_stock_lots',
        'suppliers',
        'supplier_plant_prices',
        'supplier_catalog_items',
        'restocks',
        'restock_items',
        'plant_losses',
        'plant_loss_items',
        'plant_loss_lot_allocations',
        'personnel',
        'personnel_payouts',
        'deliveries',
        'delivery_sourcing_items',
        'delivery_order_items',
        'orders',
        'order_items',
        'order_item_lot_allocations',
        'export_history',
        'password_reset_requests',
    ];

    private string $localRoot;

    private string $externalRoot;

    private string $databasePath;

    public function __construct(
        ?string $localRoot = null,
        ?string $externalRoot = null,
        ?string $databasePath = null,
    ) {
        $this->localRoot = rtrim($localRoot ?? (string) config('rootstock.backup_dir', base_path('backups')), '\\/');
        $defaultExternal = PHP_OS_FAMILY === 'Windows' ? 'C:\\Users\\crljs\\Backups\\RootStock' : '';
        $this->externalRoot = rtrim(
            $externalRoot ?? (string) config('rootstock.external_backup_dir', $defaultExternal),
            '\\/'
        );
        $configuredDb = (string) config('database.connections.sqlite.database', database_path('database.sqlite'));
        $this->databasePath = $databasePath
            ?? ($configuredDb !== '' && $configuredDb !== ':memory:' ? $configuredDb : database_path('database.sqlite'));
    }

    public function getLocalRoot(): string
    {
        return $this->localRoot;
    }

    public function getExternalRoot(): string
    {
        return $this->externalRoot;
    }

    public function createSnapshot(string $label = 'manual'): array
    {
        $cleanLabel = preg_replace('/[^a-z0-9_-]+/i', '-', strtolower(trim($label))) ?: 'manual';
        $timestamp = now()->format('Ymd-His');
        $folderName = "v2-{$cleanLabel}-{$timestamp}";

        $localDir = $this->localRoot.DIRECTORY_SEPARATOR.$folderName;
        if (is_dir($localDir)) {
            $folderName .= '-'.substr(uniqid('', true), -4);
            $localDir = $this->localRoot.DIRECTORY_SEPARATOR.$folderName;
        }

        if (! mkdir($localDir, 0775, true) && ! is_dir($localDir)) {
            throw new RuntimeException("Unable to create backup directory: {$localDir}");
        }

        $sqliteDest = $localDir.DIRECTORY_SEPARATOR.'rootstock.sqlite';
        $this->dumpSqliteFile($sqliteDest);

        $integrity = $this->checkSqliteIntegrity($sqliteDest);
        if ($integrity !== 'ok') {
            throw new RuntimeException("Backup SQLite integrity_check failed: {$integrity}");
        }

        [$rowCounts, $sums, $exportPayload] = $this->exportDataSummary();

        $jsonDest = $localDir.DIRECTORY_SEPARATOR.'rootstock_export.json';
        file_put_contents(
            $jsonDest,
            json_encode([
                'snapshot' => $folderName,
                'created_at' => now()->toIso8601String(),
                'tables' => $exportPayload,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );

        $files = [];
        foreach (['rootstock.sqlite', 'rootstock_export.json'] as $fileName) {
            $path = $localDir.DIRECTORY_SEPARATOR.$fileName;
            $files[$fileName] = [
                'bytes' => filesize($path),
                'sha256' => hash_file('sha256', $path),
            ];
        }

        $manifest = [
            'snapshot' => $folderName,
            'label' => $cleanLabel,
            'created_at' => now()->toIso8601String(),
            'integrity_check' => $integrity,
            'row_counts' => $rowCounts,
            'sums' => $sums,
            'files' => $files,
        ];

        $manifestDest = $localDir.DIRECTORY_SEPARATOR.'manifest.json';
        file_put_contents(
            $manifestDest,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );

        $mirrored = $this->mirrorToExternal($localDir, $folderName);

        return [
            ...$manifest,
            'local_dir' => $localDir,
            'external_dir' => $mirrored ? $this->externalRoot.DIRECTORY_SEPARATOR.$folderName : null,
            'mirrored' => $mirrored,
        ];
    }

    public function listSnapshots(): array
    {
        if (! is_dir($this->localRoot)) {
            return [];
        }

        $entries = scandir($this->localRoot, SCANDIR_SORT_DESCENDING) ?: [];
        $snapshots = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $dir = $this->localRoot.DIRECTORY_SEPARATOR.$entry;
            if (! is_dir($dir)) {
                continue;
            }

            $manifestPath = $dir.DIRECTORY_SEPARATOR.'manifest.json';
            $manifest = is_file($manifestPath)
                ? json_decode((string) file_get_contents($manifestPath), true)
                : null;

            $sqliteFile = $this->findSqliteFile($dir);
            $jsonFile = $this->findJsonFile($dir);
            $externalDir = $this->externalRoot.DIRECTORY_SEPARATOR.$entry;

            $snapshots[] = [
                'name' => $entry,
                'label' => $manifest['label'] ?? (str_starts_with($entry, 'v1-') ? 'v1-archive' : 'snapshot'),
                'created_at' => $manifest['created_at'] ?? date('c', filemtime($dir) ?: time()),
                'integrity_check' => $manifest['integrity_check'] ?? 'ok',
                'row_counts' => $manifest['row_counts'] ?? [],
                'sums' => $manifest['sums'] ?? [],
                'has_sqlite' => $sqliteFile !== null,
                'has_json' => $jsonFile !== null,
                'sqlite_bytes' => $sqliteFile ? filesize($sqliteFile) : null,
                'mirrored' => is_dir($externalDir),
                'restorable' => $sqliteFile !== null && ! str_starts_with($entry, 'v1-'),
            ];
        }

        return $snapshots;
    }

    public function resolveDownloadPath(string $snapshot, string $format): string
    {
        $dir = $this->resolveSnapshotDir($snapshot);

        $file = match ($format) {
            'sqlite' => $this->findSqliteFile($dir),
            'json' => $this->findJsonFile($dir),
            'manifest' => is_file($dir.DIRECTORY_SEPARATOR.'manifest.json') ? $dir.DIRECTORY_SEPARATOR.'manifest.json' : null,
            default => throw new InvalidArgumentException("Unsupported backup format: {$format}"),
        };

        if (! $file || ! is_file($file)) {
            throw new RuntimeException("Backup file ({$format}) not found in snapshot {$snapshot}.");
        }

        return $file;
    }

    public function restoreSnapshot(string $snapshot): array
    {
        $dir = $this->resolveSnapshotDir($snapshot);
        if (str_starts_with($snapshot, 'v1-')) {
            throw new RuntimeException('v1 archive snapshots cannot be directly restored over v2; use php artisan rootstock:migrate-v1 instead.');
        }

        $sourceSqlite = $this->findSqliteFile($dir);
        if (! $sourceSqlite) {
            throw new RuntimeException("No SQLite file found in snapshot {$snapshot}.");
        }

        if ($this->checkSqliteIntegrity($sourceSqlite) !== 'ok') {
            throw new RuntimeException("Snapshot {$snapshot} failed integrity check and cannot be restored.");
        }

        $safety = $this->createSnapshot('pre-restore');

        $isDefaultActiveFile = config('database.connections.sqlite.database') === $this->databasePath;

        if ($isDefaultActiveFile) {
            DB::disconnect();
            gc_collect_cycles();
        }

        foreach (['-wal', '-shm'] as $suffix) {
            $sidecar = $this->databasePath.$suffix;
            if (is_file($sidecar)) {
                @unlink($sidecar);
            }
        }

        if (! copy($sourceSqlite, $this->databasePath)) {
            throw new RuntimeException("Failed to copy snapshot {$snapshot} to {$this->databasePath}.");
        }

        if ($isDefaultActiveFile) {
            $pdo = DB::reconnect()->getPdo();
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA foreign_keys = ON;');
        }

        return [
            'restored' => $snapshot,
            'safety_snapshot' => $safety['snapshot'],
        ];
    }

    public function restoreFromUploadedSqlite(string $uploadedPath, string $originalName = 'uploaded.sqlite'): array
    {
        if (! is_file($uploadedPath) || filesize($uploadedPath) < 100) {
            throw new RuntimeException('The uploaded file is empty or unreadable.');
        }

        $header = @file_get_contents($uploadedPath, false, null, 0, 16);
        if ($header !== "SQLite format 3\0") {
            throw new RuntimeException('The uploaded file is not a valid SQLite backup file.');
        }

        if ($this->checkSqliteIntegrity($uploadedPath) !== 'ok') {
            throw new RuntimeException('Uploaded backup failed integrity check and cannot be restored.');
        }

        $readPdo = new PDO('sqlite:'.$uploadedPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
        $tables = $readPdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        unset($readPdo);

        foreach (['users', 'plants', 'customers', 'orders'] as $requiredTable) {
            if (! in_array($requiredTable, $tables, true)) {
                throw new RuntimeException("Uploaded file is not a valid Leni's Nursery database (missing required tables).");
            }
        }

        $safety = $this->createSnapshot('pre-upload-restore');

        $dbDir = dirname($this->databasePath);
        if (! is_dir($dbDir)) {
            mkdir($dbDir, 0775, true);
        }

        $isDefaultActiveFile = config('database.connections.sqlite.database') === $this->databasePath;

        if ($isDefaultActiveFile) {
            DB::disconnect();
            gc_collect_cycles();
        }

        foreach (['-wal', '-shm'] as $suffix) {
            $sidecar = $this->databasePath.$suffix;
            if (is_file($sidecar)) {
                @unlink($sidecar);
            }
        }

        if (! copy($uploadedPath, $this->databasePath)) {
            throw new RuntimeException('Failed to write uploaded backup over live database.');
        }

        if ($isDefaultActiveFile) {
            $pdo = DB::reconnect()->getPdo();
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA foreign_keys = ON;');
            Artisan::call('migrate', ['--force' => true]);
        }

        return [
            'restored' => $originalName,
            'safety_snapshot' => $safety['snapshot'],
        ];
    }

    private function dumpSqliteFile(string $destPath): void
    {
        $pdo = DB::connection()->getPdo();
        $normalized = str_replace('\\', '/', $destPath);

        if (is_file($destPath)) {
            @unlink($destPath);
        }

        if (! $pdo->inTransaction()) {
            $pdo->exec('VACUUM INTO '.$pdo->quote($normalized));

            return;
        }

        // SQLite forbids VACUUM INTO inside an active transaction (e.g. RefreshDatabase tests).
        $destPdo = new PDO('sqlite:'.$destPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $tables = $pdo->query(
            "SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY rowid"
        )->fetchAll(PDO::FETCH_ASSOC);

        $destPdo->exec('PRAGMA foreign_keys = OFF;');
        foreach ($tables as $table) {
            $destPdo->exec($table['sql'].';');
            $rows = $pdo->query('SELECT * FROM "'.$table['name'].'"')->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                continue;
            }
            $cols = array_keys($rows[0]);
            $colSql = implode(', ', array_map(fn ($c) => '"'.$c.'"', $cols));
            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $insert = $destPdo->prepare("INSERT INTO \"{$table['name']}\" ({$colSql}) VALUES ({$placeholders})");
            foreach ($rows as $row) {
                $insert->execute(array_values($row));
            }
        }
        $destPdo->exec('PRAGMA foreign_keys = ON;');
    }

    private function checkSqliteIntegrity(string $sqlitePath): string
    {
        $pdo = new PDO('sqlite:'.$sqlitePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);

        return (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
    }

    private function exportDataSummary(): array
    {
        $rowCounts = [];
        $tablesPayload = [];

        foreach (self::CORE_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $rows = DB::table($table)->get()->map(function ($row) use ($table) {
                $arr = (array) $row;
                if ($table === 'export_history' && isset($arr['file_data'])) {
                    $raw = (string) $arr['file_data'];
                    $arr['file_data'] = [
                        'encoding' => 'base64',
                        'byte_length' => strlen($raw),
                        'sha256' => hash('sha256', $raw),
                        'data' => base64_encode($raw),
                    ];
                }

                return $arr;
            })->all();

            $rowCounts[$table] = count($rows);
            $tablesPayload[$table] = $rows;
        }

        $sums = [
            'order_items_total' => Schema::hasTable('order_items')
                ? (float) DB::table('order_items')->selectRaw('COALESCE(SUM(quantity * COALESCE(unit_price, 0)), 0) as total')->value('total')
                : 0.0,
            'order_discounts_total' => Schema::hasTable('orders')
                ? (float) DB::table('orders')->selectRaw('COALESCE(SUM(COALESCE(order_discount, 0)), 0) as total')->value('total')
                : 0.0,
            'order_commissions_total' => Schema::hasTable('orders')
                ? (float) DB::table('orders')
                    ->selectRaw(
                        Schema::hasColumn('orders', 'secondary_commission_amount')
                            ? 'COALESCE(SUM(COALESCE(commission_amount, 0) + COALESCE(secondary_commission_amount, 0)), 0) as total'
                            : 'COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as total'
                    )
                    ->value('total')
                : 0.0,
            'plant_stock_total' => Schema::hasTable('plants')
                ? (int) DB::table('plants')->selectRaw('COALESCE(SUM(stock_quantity), 0) as total')->value('total')
                : 0,
        ];

        return [$rowCounts, $sums, $tablesPayload];
    }

    private function mirrorToExternal(string $localDir, string $folderName): bool
    {
        if ($this->externalRoot === '') {
            return false;
        }

        $extDir = $this->externalRoot.DIRECTORY_SEPARATOR.$folderName;
        if (! is_dir($extDir) && ! @mkdir($extDir, 0775, true) && ! is_dir($extDir)) {
            return false;
        }

        foreach (scandir($localDir) ?: [] as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $src = $localDir.DIRECTORY_SEPARATOR.$file;
            $dst = $extDir.DIRECTORY_SEPARATOR.$file;
            if (! is_file($src)) {
                continue;
            }
            if (! @copy($src, $dst)) {
                return false;
            }
            if (hash_file('sha256', $src) !== hash_file('sha256', $dst)) {
                return false;
            }
        }

        return true;
    }

    private function resolveSnapshotDir(string $snapshot): string
    {
        if (! preg_match('/^[A-Za-z0-9._-]+$/', $snapshot)) {
            throw new InvalidArgumentException('Invalid snapshot name.');
        }

        $dir = $this->localRoot.DIRECTORY_SEPARATOR.$snapshot;
        if (! is_dir($dir)) {
            throw new RuntimeException("Snapshot not found: {$snapshot}");
        }

        return $dir;
    }

    private function findSqliteFile(string $dir): ?string
    {
        foreach (['rootstock.sqlite', 'rootstock.db'] as $name) {
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private function findJsonFile(string $dir): ?string
    {
        $path = $dir.DIRECTORY_SEPARATOR.'rootstock_export.json';

        return is_file($path) ? $path : null;
    }
}
