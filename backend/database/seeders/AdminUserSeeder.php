<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\AdminPassword;
use App\Support\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminUserSeeder extends Seeder
{
    /**
     * Creates the configured administrator only when no account has that address. Anyone can
     * register an address, so an existing account is never promoted or overwritten here: use
     * `php artisan app:bootstrap-admin --force`, which also ends the account's sessions.
     */
    public function run(): void
    {
        $email = config('admin.bootstrap.email');
        $password = config('admin.bootstrap.password');
        $name = config('admin.bootstrap.name') ?: 'Admin';

        if (! $email || ! $password) {
            $this->command?->warn('DEFAULT_ADMIN_EMAIL / DEFAULT_ADMIN_PASSWORD not set; skipping admin user seed.');

            return;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->command?->warn("An account for {$email} already exists and was left unchanged. To manage it, use: php artisan app:bootstrap-admin --force");

            return;
        }

        // Thrown rather than warned, so that seeding is not reported as successful.
        $problem = AdminPassword::problem((string) $password, (string) $email);
        if ($problem !== null) {
            throw new RuntimeException("{$problem} No administrator was created.");
        }

        DB::transaction(function () use ($email, $name, $password) {
            $user = User::create([
                'email' => $email,
                'name' => $name,
                'password' => Hash::make($password),
                'role' => 'admin',
            ]);

            AuditTrail::record('admin.created', null, $user, ['via' => 'db:seed'], 'seeder');
        });

        $this->command?->info("Admin user created for {$email}");
    }
}
