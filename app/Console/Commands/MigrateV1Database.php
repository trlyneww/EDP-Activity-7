<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

class MigrateV1Database extends Command
{
    protected $signature = 'rootstock:migrate-v1
        {--source= : Path to the v1 rootstock.db SQLite file}
        {--verify-only : Only run verification checks without writing to v2}';

    protected $description = 'Idempotently migrate and verify all sales, inventory, customer, personnel, and export data from v1 rootstock.db';

    public function handle(): int
    {
        $sourcePath = $this->option('source') ?: base_path('rootstock.db');

        if (! is_file($sourcePath)) {
            $this->error("Source v1 database not found at: {$sourcePath}");

            return self::FAILURE;
        }

        $v1 = new PDO('sqlite:'.$sourcePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);

        $integrity = $v1->query('PRAGMA integrity_check')->fetchColumn();
        if ($integrity !== 'ok') {
            $this->error("Source v1 database failed integrity check: {$integrity}");

            return self::FAILURE;
        }

        $this->info("Source v1 database: {$sourcePath} (integrity_check: ok)");

        if (! $this->option('verify-only')) {
            try {
                DB::transaction(function () use ($v1): void {
                    $now = now()->toDateTimeString();
                    $this->migrateUsers($v1, $now);
                    $this->migrateClassifications($v1, $now);
                    $this->migrateCustomers($v1, $now);
                    $this->migratePlants($v1, $now);
                    $this->migratePersonnel($v1, $now);
                    $this->migrateOrders($v1, $now);
                    $this->migrateOrderItems($v1, $now);
                    $this->migrateExportHistory($v1, $now);
                    $this->migratePasswordResetRequests($v1, $now);
                    $this->syncSqliteSequences();
                });
            } catch (Throwable $e) {
                $this->error('Migration failed and was rolled back: '.$e->getMessage());

                return self::FAILURE;
            }
        }

        return $this->verifyMigration($v1);
    }

    private function migrateUsers(PDO $v1, string $now): void
    {
        $rows = $v1->query('SELECT * FROM ADMIN_ACCOUNTS ORDER BY admin_ID')->fetchAll();
        foreach ($rows as $row) {
            $fullName = trim(((string) ($row['first_Name'] ?? '')).' '.((string) ($row['last_Name'] ?? '')));
            DB::table('users')->updateOrInsert(
                ['id' => (int) $row['admin_ID']],
                [
                    'username' => (string) $row['username'],
                    'name' => $fullName !== '' ? $fullName : (string) $row['username'],
                    'first_name' => $row['first_Name'],
                    'last_name' => $row['last_Name'],
                    'email' => (string) $row['email'],
                    'password' => (string) $row['password_hash'],
                    'status' => (string) ($row['status'] ?? 'active'),
                    'address' => $row['address'],
                    'phone_number' => $row['phone_number'],
                    'created_at' => $row['created_at'] ?? $now,
                    'updated_at' => $row['created_at'] ?? $now,
                ]
            );
        }
    }

    private function migrateClassifications(PDO $v1, string $now): void
    {
        $rows = $v1->query('SELECT * FROM CLASSIFICATION ORDER BY class_ID')->fetchAll();
        foreach ($rows as $row) {
            DB::table('classifications')->updateOrInsert(
                ['id' => (int) $row['class_ID']],
                [
                    'name' => (string) $row['class_Name'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    private function migrateCustomers(PDO $v1, string $now): void
    {
        $rows = $v1->query('SELECT * FROM CUSTOMER ORDER BY customer_ID')->fetchAll();
        foreach ($rows as $row) {
            $createdAt = $row['customer_created_at'] ?? $now;
            DB::table('customers')->updateOrInsert(
                ['id' => (int) $row['customer_ID']],
                [
                    'first_name' => $row['customer_Fname'],
                    'last_name' => $row['customer_Lname'],
                    'contact_no' => $row['customer_contactNo'],
                    'address' => $row['customer_address'],
                    'lead_status' => (string) ($row['customer_lead_status'] ?? 'new'),
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]
            );
        }
    }

    private function migratePlants(PDO $v1, string $now): void
    {
        $rows = $v1->query('SELECT * FROM PLANT ORDER BY plant_ID')->fetchAll();
        foreach ($rows as $row) {
            $restockedAt = $row['plant_last_restocked_at'] ?? $now;
            DB::table('plants')->updateOrInsert(
                ['id' => (int) $row['plant_ID']],
                [
                    'classification_id' => (int) $row['class_ID'],
                    'name' => (string) $row['plant_Name'],
                    'price' => $row['plant_Price'],
                    'cost_price' => $row['plant_CostPrice'],
                    'pickup_price' => $row['plant_PickupPrice'] ?? $row['plant_ResellerPrice'],
                    'discounted_price' => null,
                    'previous_cost_price' => $row['plant_PreviousCostPrice'],
                    'stock_quantity' => (int) ($row['plant_StockQuantity'] ?? 0),
                    'last_restocked_at' => $restockedAt,
                    'created_at' => $restockedAt,
                    'updated_at' => $restockedAt,
                ]
            );
        }
    }

    private function migratePersonnel(PDO $v1, string $now): void
    {
        $rows = $v1->query('SELECT * FROM PERSONNEL ORDER BY personnel_ID')->fetchAll();
        foreach ($rows as $row) {
            $createdAt = $row['created_at'] ?? $now;
            DB::table('personnel')->updateOrInsert(
                ['id' => (int) $row['personnel_ID']],
                [
                    'first_name' => (string) $row['first_Name'],
                    'last_name' => (string) $row['last_Name'],
                    'contact_no' => $row['contact_No'],
                    'email' => $row['email'],
                    'address' => $row['address'],
                    'status' => (string) ($row['status'] ?? 'active'),
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]
            );
        }
    }

    private function migrateOrders(PDO $v1, string $now): void
    {
        $rows = $v1->query('SELECT * FROM PLANT_ORDER ORDER BY order_ID')->fetchAll();
        foreach ($rows as $row) {
            $orderedAt = $row['date_Ordered'] ?? $now;
            DB::table('orders')->updateOrInsert(
                ['id' => (int) $row['order_ID']],
                [
                    'customer_id' => (int) $row['customer_ID'],
                    'personnel_id' => $row['personnel_ID'] !== null ? (int) $row['personnel_ID'] : null,
                    'ordered_at' => $orderedAt,
                    'status' => (string) ($row['order_status'] ?? 'will_order'),
                    'order_discount' => $row['order_discount'] ?? 0,
                    'price_type' => (string) ($row['price_type'] ?? 'retail'),
                    'commission_amount' => $row['commission_amount'] ?? 0,
                    'commission_rate' => $row['commission_rate'] ?? 0.10,
                    'created_at' => $orderedAt,
                    'updated_at' => $orderedAt,
                ]
            );
        }
    }

    private function migrateOrderItems(PDO $v1, string $now): void
    {
        $rows = $v1->query('SELECT * FROM ORDER_INCLUSION ORDER BY inclusion_ID')->fetchAll();
        foreach ($rows as $row) {
            DB::table('order_items')->updateOrInsert(
                ['id' => (int) $row['inclusion_ID']],
                [
                    'order_id' => (int) $row['order_ID'],
                    'plant_id' => (int) $row['plant_ID'],
                    'quantity' => (int) ($row['quantity'] ?? 1),
                    'unit_price' => $row['unit_price'],
                    'cost_price' => $row['cost_price'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    private function migrateExportHistory(PDO $v1, string $now): void
    {
        $v2Pdo = DB::connection()->getPdo();
        $stmt = $v2Pdo->prepare(
            'INSERT INTO export_history (id, file_name, report_type, file_data, exported_by_user_id, exported_at, created_at, updated_at)
             VALUES (:id, :file_name, :report_type, :file_data, :exported_by_user_id, :exported_at, :created_at, :updated_at)
             ON CONFLICT(id) DO UPDATE SET
               file_name = excluded.file_name,
               report_type = excluded.report_type,
               file_data = excluded.file_data,
               exported_by_user_id = excluded.exported_by_user_id,
               exported_at = excluded.exported_at,
               updated_at = excluded.updated_at'
        );

        $rows = $v1->query('SELECT * FROM EXPORT_HISTORY ORDER BY export_ID')->fetchAll();
        foreach ($rows as $row) {
            $exportedAt = $row['exported_at'] ?? $now;
            $stmt->bindValue(':id', (int) $row['export_ID'], PDO::PARAM_INT);
            $stmt->bindValue(':file_name', (string) $row['file_name'], PDO::PARAM_STR);
            $stmt->bindValue(':report_type', (string) $row['report_type'], PDO::PARAM_STR);
            $stmt->bindValue(':file_data', (string) $row['file_data'], PDO::PARAM_LOB);
            $stmt->bindValue(':exported_by_user_id', (int) $row['exported_by_admin_ID'], PDO::PARAM_INT);
            $stmt->bindValue(':exported_at', $exportedAt, PDO::PARAM_STR);
            $stmt->bindValue(':created_at', $exportedAt, PDO::PARAM_STR);
            $stmt->bindValue(':updated_at', $exportedAt, PDO::PARAM_STR);
            $stmt->execute();
        }
    }

    private function migratePasswordResetRequests(PDO $v1, string $now): void
    {
        $rows = $v1->query('SELECT * FROM PASSWORD_RESET_REQUESTS ORDER BY request_ID')->fetchAll();
        foreach ($rows as $row) {
            $requestedAt = $row['requested_at'] ?? $now;
            DB::table('password_reset_requests')->updateOrInsert(
                ['id' => (int) $row['request_ID']],
                [
                    'requested_user_id' => (int) $row['requested_user_ID'],
                    'requested_username' => (string) $row['requested_username'],
                    'requested_email' => (string) $row['requested_email'],
                    'requested_full_name' => (string) $row['requested_full_name'],
                    'status' => (string) ($row['status'] ?? 'pending'),
                    'requested_at' => $requestedAt,
                    'reviewed_at' => $row['reviewed_at'],
                    'reviewed_by_user_id' => $row['reviewed_by_user_ID'] !== null ? (int) $row['reviewed_by_user_ID'] : null,
                    'created_at' => $requestedAt,
                    'updated_at' => $row['reviewed_at'] ?? $requestedAt,
                ]
            );
        }
    }

    private function syncSqliteSequences(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        $hasSeqTable = DB::selectOne("SELECT name FROM sqlite_master WHERE type='table' AND name='sqlite_sequence'");
        if (! $hasSeqTable) {
            return;
        }

        $tables = [
            'users',
            'classifications',
            'customers',
            'plants',
            'personnel',
            'orders',
            'order_items',
            'export_history',
            'password_reset_requests',
        ];

        foreach ($tables as $table) {
            $maxId = (int) DB::table($table)->max('id');
            DB::delete('DELETE FROM sqlite_sequence WHERE name = ?', [$table]);
            if ($maxId > 0) {
                DB::insert('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', [$table, $maxId]);
            }
        }
    }

    private function verifyMigration(PDO $v1): int
    {
        $allPassed = true;
        $tableMap = [
            'ADMIN_ACCOUNTS' => 'users',
            'CLASSIFICATION' => 'classifications',
            'CUSTOMER' => 'customers',
            'PLANT' => 'plants',
            'PERSONNEL' => 'personnel',
            'PLANT_ORDER' => 'orders',
            'ORDER_INCLUSION' => 'order_items',
            'EXPORT_HISTORY' => 'export_history',
            'PASSWORD_RESET_REQUESTS' => 'password_reset_requests',
        ];

        $this->newLine();
        $this->info('=== Row Count Verification ===');
        foreach ($tableMap as $v1Table => $v2Table) {
            $v1Count = (int) $v1->query("SELECT COUNT(*) FROM \"{$v1Table}\"")->fetchColumn();
            $v2Count = DB::table($v2Table)->count();
            $ok = $v1Count === $v2Count;
            $status = $ok ? 'PASS' : 'FAIL';
            $this->line(sprintf('  [%s] %-26s -> %-24s v1=%d  v2=%d', $status, $v1Table, $v2Table, $v1Count, $v2Count));
            if (! $ok) {
                $allPassed = false;
            }
        }

        $this->newLine();
        $this->info('=== Financial & Inventory Sums Verification ===');
        $v1ItemsTotal = (float) $v1->query('SELECT COALESCE(SUM(quantity * COALESCE(unit_price, 0)), 0) FROM ORDER_INCLUSION')->fetchColumn();
        $v2ItemsTotal = (float) DB::table('order_items')->selectRaw('COALESCE(SUM(quantity * COALESCE(unit_price, 0)), 0) AS total')->value('total');

        $v1Discounts = (float) $v1->query('SELECT COALESCE(SUM(COALESCE(order_discount, 0)), 0) FROM PLANT_ORDER')->fetchColumn();
        $v2Discounts = (float) DB::table('orders')->selectRaw('COALESCE(SUM(COALESCE(order_discount, 0)), 0) AS total')->value('total');

        $v1Commissions = (float) $v1->query('SELECT COALESCE(SUM(COALESCE(commission_amount, 0)), 0) FROM PLANT_ORDER')->fetchColumn();
        $v2Commissions = (float) DB::table('orders')->selectRaw('COALESCE(SUM(COALESCE(commission_amount, 0)), 0) AS total')->value('total');

        $v1Stock = (int) $v1->query('SELECT COALESCE(SUM(plant_StockQuantity), 0) FROM PLANT')->fetchColumn();
        $v2Stock = (int) DB::table('plants')->selectRaw('COALESCE(SUM(stock_quantity), 0) AS total')->value('total');

        $checks = [
            ['order_items_total', $v1ItemsTotal, $v2ItemsTotal, 0.001],
            ['order_discounts_total', $v1Discounts, $v2Discounts, 0.001],
            ['order_commissions_total', $v1Commissions, $v2Commissions, 0.001],
            ['plant_stock_total', $v1Stock, $v2Stock, 0],
        ];

        foreach ($checks as [$label, $expected, $actual, $tol]) {
            $ok = abs($expected - $actual) <= $tol;
            $status = $ok ? 'PASS' : 'FAIL';
            $this->line(sprintf('  [%s] %-25s v1=%s  v2=%s', $status, $label, (string) $expected, (string) $actual));
            if (! $ok) {
                $allPassed = false;
            }
        }

        $this->newLine();
        $this->info('=== Export History BLOB Checksum Verification ===');
        $v1Exports = $v1->query('SELECT export_ID, file_name, file_data FROM EXPORT_HISTORY ORDER BY export_ID')->fetchAll();
        $v2Exports = DB::connection()->getPdo()
            ->query('SELECT id, file_name, file_data FROM export_history ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);

        $v2ById = [];
        foreach ($v2Exports as $row) {
            $v2ById[(int) $row['id']] = $row;
        }

        $blobFailures = 0;
        foreach ($v1Exports as $row) {
            $id = (int) $row['export_ID'];
            $v1Blob = (string) $row['file_data'];
            $v1Hash = hash('sha256', $v1Blob);
            $v1Len = strlen($v1Blob);

            if (! isset($v2ById[$id])) {
                $this->error("  [FAIL] Export #{$id} ({$row['file_name']}) missing in v2");
                $blobFailures++;
                continue;
            }

            $v2Blob = (string) $v2ById[$id]['file_data'];
            $v2Hash = hash('sha256', $v2Blob);
            $v2Len = strlen($v2Blob);

            if ($v1Len !== $v2Len || ! hash_equals($v1Hash, $v2Hash)) {
                $this->error("  [FAIL] Export #{$id} ({$row['file_name']}) mismatch: v1=({$v1Len}B, {$v1Hash}) vs v2=({$v2Len}B, {$v2Hash})");
                $blobFailures++;
            }
        }

        if ($blobFailures === 0) {
            $this->line(sprintf('  [PASS] All %d export_history BLOBs match exact byte length and SHA-256 checksum.', count($v1Exports)));
        } else {
            $allPassed = false;
        }

        $this->newLine();
        if (! $allPassed) {
            $this->error('VERIFICATION FAILED.');

            return self::FAILURE;
        }

        $this->info('ALL VERIFICATION CHECKS PASSED.');

        return self::SUCCESS;
    }
}
