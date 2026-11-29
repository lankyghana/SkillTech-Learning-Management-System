<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use App\Models\User;
use App\Support\AdminInvitations;
use App\Support\AdminPassword;
use App\Support\AuditTrail;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('app:bootstrap-admin {--email=} {--name=} {--password=} {--force}', function () {
    $email = (string) ($this->option('email') ?: config('admin.bootstrap.email') ?: '');
    $name = (string) ($this->option('name') ?: config('admin.bootstrap.name') ?: 'Admin');
    $password = (string) ($this->option('password') ?: config('admin.bootstrap.password') ?: '');
    $force = (bool) $this->option('force');

    if ($email === '') {
        $this->error('Admin email is required. Pass --email=... or set DEFAULT_ADMIN_EMAIL in .env');
        return 1;
    }

    $user = User::query()->where('email', $email)->first();
    $isNew = ! $user;

    if ($isNew && $password === '') {
        $this->error('Admin password is required when creating a new admin. Pass --password=... or set DEFAULT_ADMIN_PASSWORD in .env');
        return 1;
    }

    if (! $isNew && ! $force) {
        $this->info('User already exists. Use --force to update role/status (and password if provided).');
        return 0;
    }

    // Anyone can register an email address, so promotion must replace whatever password the account has.
    $isPromotion = ! $isNew && $user->role !== 'admin';
    if ($isPromotion && $password === '') {
        $this->error('A new password is required to promote an existing non-admin account. Pass --password=... or set DEFAULT_ADMIN_PASSWORD in .env');
        return 1;
    }

    if ($password !== '' && ($problem = AdminPassword::problem($password, $email)) !== null) {
        $this->error($problem);
        return 1;
    }

    if ($isPromotion && Hash::check($password, (string) $user->password)) {
        $this->error('That password is already in use on this account. Choose a different one.');
        return 1;
    }

    // One transaction, so that no change is kept without its audit record.
    $user = DB::transaction(function () use ($user, $isNew, $isPromotion, $name, $email, $password) {
        $context = ['via' => 'app:bootstrap-admin'];
        $record = fn (string $event, User $subject) => AuditTrail::record($event, null, $subject, $context, 'console');

        if ($isNew) {
            $user = User::create([
                'name' => $name,
                'full_name' => $name,
                'email' => $email,
                'phone' => '',
                'password' => Hash::make($password),
                'role' => 'admin',
                'status' => 'active',
                'has_active_enrollment' => true,
            ]);
            $record('admin.created', $user);

            return $user;
        }

        $wasRestricted = $user->isAccountRestricted();

        $user->name = $name ?: (string) $user->name;
        $user->full_name = $name ?: (string) ($user->full_name ?? $user->name);
        $user->role = 'admin';
        $user->status = 'active';
        $user->has_active_enrollment = true;
        if ($password !== '') {
            $user->password = Hash::make($password);
        }
        $user->save();

        // Sessions opened before a promotion, a new password or a lifted restriction
        // must not carry over as admin sessions.
        if ($isPromotion || $password !== '' || $wasRestricted) {
            $user->tokens()->delete();
            Password::broker()->deleteToken($user);
        }

        AdminInvitations::revoke($user, null, 'console');

        if ($isPromotion) {
            $record('admin.promoted', $user);
        } elseif ($password !== '') {
            $record('admin.password_changed', $user);
        }

        if ($wasRestricted && ! $isPromotion) {
            $record('admin.reactivated', $user);
        }

        return $user;
    });

    $this->info('Admin bootstrapped: ' . $user->email);
    return 0;
})->purpose('Create/update an admin user (for first-time production setup)');
