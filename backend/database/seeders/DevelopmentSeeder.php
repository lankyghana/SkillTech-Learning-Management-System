<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DevelopmentSeeder extends Seeder
{
    private const EMAIL = 'test@example.com';

    /**
     * Test data for local development. There is no default password: it comes from
     * SEED_TEST_USER_PASSWORD, or is generated and shown once.
     */
    public function run(): void
    {
        // Also guards `db:seed --class=DevelopmentSeeder`.
        if (! app()->environment('local', 'testing')) {
            $this->command?->warn('Development accounts are only created in the local and testing environments.');

            return;
        }

        if (User::query()->where('email', self::EMAIL)->exists()) {
            return;
        }

        $configured = (string) config('seeding.test_user_password');
        $password = $configured !== '' ? $configured : Str::password(20, symbols: false);

        User::create([
            'name' => 'Test User',
            'email' => self::EMAIL,
            'password' => Hash::make($password),
            'role' => 'student',
        ]);

        $this->command?->info('Test student ' . self::EMAIL . ' created with '
            . ($configured !== '' ? 'the password from SEED_TEST_USER_PASSWORD.' : "the password: {$password}"));
    }
}
