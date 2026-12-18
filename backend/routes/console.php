<?php

use App\Models\User;
use App\Services\AnnouncementDelivery;
use App\Services\InstallmentOverdue;
use App\Services\PaymentReminders;
use App\Services\QuizAttempts;
use App\Services\RestrictionRelease;
use App\Support\AdminInvitations;
use App\Support\AdminPassword;
use App\Support\AuditTrail;
use App\Support\LessonFiles;
use App\Support\ResourceFiles;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('resources:secure-files {--apply : Move the files. Without this option nothing is changed.}', function () {
    $apply = (bool) $this->option('apply');

    // Files used by course resources, and older uploads referenced by protected course material
    // (lessons, assignments and session recordings).
    $paths = DB::table('resources')->get(['url', 'storage_path'])
        ->flatMap(fn (object $resource) => ResourceFiles::referencedPaths($resource))
        ->merge(LessonFiles::olderUploadsInUse())
        ->unique()
        ->values();

    $movable = 0;
    $leftPublic = 0;
    $alreadyPrivate = 0;
    $missing = 0;

    foreach ($paths as $path) {
        if (! ResourceFiles::isOnPublicDisk($path)) {
            if (ResourceFiles::isOnPrivateDisk($path)) {
                $alreadyPrivate++;
            } else {
                $this->warn("Missing, referenced but not on either disk: {$path}");
                $missing++;
            }
        } elseif (ResourceFiles::isPubliclyReferenced($path) || LessonFiles::hasUnhandledReference($path)) {
            $this->warn("Skipped, also used by a public page, profile or a link that cannot be rewritten: {$path}");
            $leftPublic++;
        } elseif (ResourceFiles::conflictsWithPrivateCopy($path)) {
            $this->error("Conflict, a different private file has this name: {$path}");
            $leftPublic++;
        } elseif (! $apply) {
            $this->line("Would move: {$path}");
            $movable++;
        } elseif (ResourceFiles::makePrivate($path)) {
            $this->line("Moved: {$path}");
            $movable++;
        } else {
            $this->error("Not moved, the copy could not be verified: {$path}");
            $leftPublic++;
        }
    }

    $summary = ($apply ? "Moved {$movable} file(s)." : "Dry run: {$movable} file(s) to move. Re-run with --apply.")
        . " Still public and needing attention: {$leftPublic}. Already private: {$alreadyPrivate}. Missing: {$missing}.";
    $this->info($summary);

    return $apply && $leftPublic > 0 ? 1 : 0;
})->purpose('Move course material files off the public disk');

Artisan::command('installments:detect-overdue {--dry-run : Report what would change and change nothing.}', function (InstallmentOverdue $overdue) {
    $dryRun = (bool) $this->option('dry-run');
    $result = $overdue->run(null, $dryRun);

    $this->info(($dryRun ? 'Dry run, nothing changed. ' : '') . "Checked {$result['enrolments']} enrolment(s): "
        . "{$result['became_overdue']} installment(s) " . ($dryRun ? 'would become' : 'became') . ' overdue, '
        . "{$result['cleared']} " . ($dryRun ? 'would stop' : 'stopped') . " being overdue. Overdue in total: {$result['overdue']}. "
        . "Failed enrolments: {$result['failed']}.");

    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Mark installments overdue once their due date and grace period have passed');

// Just after midnight, so the day's state is settled before the 07:00 payment reminders. Needs the
// server's cron to run "php artisan schedule:run" every minute (docs/OVERDUE_DETECTION.md). call()
// for the reason given below.
Schedule::call(fn () => Artisan::call('installments:detect-overdue') === 0)
    ->name('installments:detect-overdue')
    ->dailyAt('00:05')
    ->withoutOverlapping(60);

Artisan::command('restrictions:release-satisfied {--dry-run : Report what would be released and release nothing.}', function (RestrictionRelease $release) {
    $dryRun = (bool) $this->option('dry-run');
    $result = $release->run($dryRun);

    $this->info(($dryRun ? 'Dry run, nothing changed. ' : '') . "Checked {$result['enrolments']} enrolment(s): "
        . "{$result['released']} restriction(s) " . ($dryRun ? 'would be' : 'were') . " released. Failed enrolments: {$result['failed']}.");

    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Release restrictions whose release condition is now satisfied');

// A backstop. A confirmed payment releases its enrolment's restrictions at once; this catches what
// no payment changes, such as an installment waived by an administrator. call() for the reason
// given below.
Schedule::call(fn () => Artisan::call('restrictions:release-satisfied') === 0)
    ->name('restrictions:release-satisfied')
    ->hourly()
    ->withoutOverlapping(60);

Artisan::command('payments:send-reminders {--dry-run : Report what would be sent and change nothing.}', function (PaymentReminders $reminders) {
    $dryRun = (bool) $this->option('dry-run');
    $result = $reminders->run($dryRun);

    $this->info(($dryRun ? 'Dry run, nothing changed. Would send' : 'Sent') . " {$result['sent']} payment message(s) and "
        . ($dryRun ? 'retire' : 'retired') . " {$result['retired']}. Failed enrolments: {$result['failed']}.");

    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Tell students about upcoming and overdue payments');

// Needs the server's cron to run "php artisan schedule:run" every minute (docs/NOTIFICATIONS.md).
//
// Scheduled with call(), not command(): command() starts a new PHP process with proc_open, which
// shared hosting may disable. The overlap lock expires so a killed run cannot block the next day.
Schedule::call(fn () => Artisan::call('payments:send-reminders') === 0)
    ->name('payments:send-reminders')
    ->dailyAt('07:00')
    ->withoutOverlapping(60);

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

Artisan::command('announcements:deliver', function (AnnouncementDelivery $delivery) {
    $result = $delivery->deliverDue();

    $this->info("Delivered {$result['announcements']} announcement(s) as {$result['notifications']} notification(s). Failed: {$result['failed']}.");

    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Notify the audience of announcements that have gone live');

// For scheduled announcements. Needs the server's cron to run "php artisan schedule:run" every
// minute (docs/NOTIFICATIONS.md). Publishing without a future start date delivers at once.
// call() for the reason given above.
Schedule::call(fn () => Artisan::call('announcements:deliver') === 0)
    ->name('announcements:deliver')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

Artisan::command('quizzes:finalize-expired', function (QuizAttempts $attempts) {
    $this->info('Submitted ' . $attempts->finalizeAllExpired() . ' quiz attempt(s) whose time ran out.');
})->purpose('Submit quiz attempts whose time limit has passed');

// An attempt is also submitted by the first request that touches it after its time is up, so this
// only makes sure that an abandoned attempt is marked promptly. Needs the server's cron to run
// "php artisan schedule:run" every minute (docs/NOTIFICATIONS.md). call() for the reason given above.
Schedule::call(fn () => Artisan::call('quizzes:finalize-expired') === 0)
    ->name('quizzes:finalize-expired')
    ->everyMinute()
    ->withoutOverlapping(5);

Artisan::command('queue:drain', function () {
    // Works through the jobs that are waiting and returns, so a cron run never leaves a process
    // holding a database connection. A job is tried three times, a minute apart; after that it
    // stays in failed_jobs (php artisan queue:failed). max-time stops the run well inside the
    // minute, so the next cron run is not left waiting behind it.
    return $this->call('queue:work', [
        '--stop-when-empty' => true,
        '--max-time' => 25,
        '--tries' => 3,
        '--backoff' => 60,
        '--sleep' => 1,
        // The worker stops itself above this much memory (default 128 MB) with exit code 12, which
        // the scheduler would report as a failed task. The run is short; PHP's own limit still applies.
        '--memory' => 512,
    ]);
})->purpose('Send the queued mail and run any other waiting jobs, then stop');

// The host has no long-running worker, so the queue is worked from the scheduler: needs the
// server's cron to run "php artisan schedule:run" every minute (docs/QUEUE.md). It does nothing
// while QUEUE_CONNECTION is sync, where jobs already run inside the request. Defined last, because
// the scheduler runs its tasks one after another and this one may take a while. call() for the
// reason given above.
Schedule::call(fn () => Artisan::call('queue:drain') === 0)
    ->name('queue:drain')
    ->everyMinute()
    ->when(fn () => config('queue.default') !== 'sync')
    ->withoutOverlapping(2);
