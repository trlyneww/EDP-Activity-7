<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

class BackupDatabase extends Command
{
    protected $signature = 'rootstock:backup {--label=scheduled : Label prefix for the snapshot folder}';

    protected $description = 'Create a verified dual-location snapshot (SQLite + JSON + SHA-256 manifest) of the v2 database';

    public function handle(BackupService $backups): int
    {
        try {
            $result = $backups->createSnapshot((string) $this->option('label'));
        } catch (Throwable $e) {
            $this->error('Backup failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Snapshot created: {$result['snapshot']}");
        $this->line("Integrity check: {$result['integrity_check']}");
        $this->line("Local path: {$result['local_dir']}");
        $this->line('External mirror: '.($result['mirrored'] ? $result['external_dir'] : 'not mirrored'));

        foreach ($result['row_counts'] as $table => $count) {
            $this->line(sprintf('  %-26s %d rows', $table, $count));
        }

        return self::SUCCESS;
    }
}
