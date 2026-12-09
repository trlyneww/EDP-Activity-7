<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class EnsureAdminUser extends Command
{
    protected $signature = 'rootstock:ensure-admin';

    protected $description = 'Create the initial admin account from environment variables if no users exist yet';

    public function handle(): int
    {
        if (User::count() > 0) {
            $this->info('Admin user already exists; skipping.');

            return self::SUCCESS;
        }

        $password = (string) (config('rootstock.admin.password') ?: env('ROOTSTOCK_ADMIN_PASSWORD', ''));
        if (trim($password) === '') {
            $this->info('ROOTSTOCK_ADMIN_PASSWORD is not set; skipping initial admin creation.');

            return self::SUCCESS;
        }

        $username = trim((string) (config('rootstock.admin.username') ?: env('ROOTSTOCK_ADMIN_USERNAME', 'admin'))) ?: 'admin';
        $name = trim((string) (config('rootstock.admin.name') ?: env('ROOTSTOCK_ADMIN_NAME', 'Admin'))) ?: 'Admin';
        $email = trim((string) (config('rootstock.admin.email') ?: env('ROOTSTOCK_ADMIN_EMAIL', 'admin@rootstock.local'))) ?: 'admin@rootstock.local';

        User::create([
            'username' => $username,
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'status' => 'active',
        ]);

        $this->info("Created initial active admin account '{$username}'.");

        return self::SUCCESS;
    }
}
