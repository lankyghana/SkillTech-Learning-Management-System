<?php

/*
 * One process of a concurrency test: boots the application against a disposable MySQL
 * database, waits for the others, performs one action and prints the result as JSON.
 * Started by ConcurrencyTestCase; the argument is the path of a job file.
 *
 * It refuses to run unless the database is on this machine and its name ends in
 * "_concurrency_test", because it deletes every row.
 */

use App\Mail\EnrollmentConfirmed;
use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

$job = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$backend = dirname(__DIR__, 2);

$host = getenv('CONCURRENCY_DB_HOST') ?: '127.0.0.1';
$port = getenv('CONCURRENCY_DB_PORT') ?: '3306';
$database = (string) getenv('CONCURRENCY_DB_DATABASE');

if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true) || ! str_ends_with($database, '_concurrency_test')) {
    fwrite(STDERR, "Refusing to run: only a local database named *_concurrency_test may be used.\n");
    exit(2);
}

// Set before the application boots: some services keep the connection they first see.
$environment = [
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:' . base64_encode(str_repeat('c', 32)),
    'APP_CONFIG_CACHE' => $job['workdir'] . '/no-cached-config.php',
    'DB_CONNECTION' => 'mysql', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_DATABASE' => $database,
    'DB_USERNAME' => getenv('CONCURRENCY_DB_USERNAME') ?: 'root',
    'DB_PASSWORD' => (string) getenv('CONCURRENCY_DB_PASSWORD'),
    'DB_URL' => '', 'DB_SOCKET' => '',
    'CACHE_STORE' => $job['cache_store'], 'CACHE_PREFIX' => 'concurrency-',
    'DB_CACHE_CONNECTION' => 'mysql', 'DB_CACHE_LOCK_CONNECTION' => 'mysql',
    'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null', 'SESSION_DRIVER' => 'array',
    'BCRYPT_ROUNDS' => '4', 'ADMIN_EMAILS' => '', 'ADMIN_EMAIL' => '', 'TRUSTED_PROXIES' => '',
    'FRONTEND_URL' => 'https://frontend.example.test', 'PAYMENT_GATEWAY' => 'paystack',
];
foreach ($environment as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

require $backend . '/vendor/autoload.php';
$app = require $backend . '/bootstrap/app.php';
$app->useStoragePath($job['workdir'] . '/storage'); // never the project's own storage
$app->make(ConsoleKernel::class)->bootstrap();

$connection = config('database.connections.mysql');
if (config('database.default') !== 'mysql' || $connection['host'] !== $host || (string) $connection['port'] !== $port
    || DB::selectOne('select database() as name')->name !== $database) {
    fwrite(STDERR, "Refusing to run: the application is not using the disposable database.\n");
    exit(2);
}

foreach ($job['config'] ?? [] as $key => $value) {
    config([$key => $value]);
}

$errors = [];
Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$errors) {
    if (in_array($entry->level, ['error', 'critical', 'alert', 'emergency'], true)) {
        $errors[] = substr($entry->message . ' ' . json_encode($entry->context['error'] ?? null), 0, 400);
    }
});

Mail::fake();
Http::preventStrayRequests();
Http::fake(function ($request) use ($job) {
    if (str_ends_with($request->url(), '/transaction/initialize')) {
        usleep((int) (($job['gateway_delay'] ?? 0) * 1_000_000));

        return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/pay']]);
    }
    $reference = urldecode(Str::afterLast($request->url(), '/transaction/verify/'));
    $answer = $job['gateway'][$reference] ?? null;

    return $answer
        ? Http::response(['status' => true, 'data' => [
            'status' => $answer['status'], 'amount' => $answer['amount_minor'], 'currency' => $answer['currency'] ?? 'GHS',
        ]])
        : Http::response(['status' => false], 404);
});

/** Sends a request through the whole application, middleware included. */
$send = function (string $method, string $path, array $body, array $server = []): array {
    $request = Request::create("https://api.example.test{$path}", $method, [], [], [], $server + [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '198.51.100.1',
    ], json_encode($body));
    $response = app(HttpKernel::class)->handle($request);

    return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
};

$deadlocks = fn (): int => (int) DB::selectOne(
    "select `COUNT` as total from information_schema.INNODB_METRICS where NAME = 'lock_deadlocks'"
)->total;

$actions = [
    'prepare' => function () use ($backend) {
        $files = glob($backend . '/database/migrations/*.php');
        sort($files);
        // The repository's order creates course_modules before the courses table it refers to.
        $early = $backend . '/database/migrations/2025_11_21_040218_create_course_modules_table.php';
        $courses = $backend . '/database/migrations/2025_11_21_040218_create_courses_table.php';
        $files = array_values(array_filter($files, fn ($file) => basename($file) !== basename($early)));
        $after = array_search(basename($courses), array_map('basename', $files), true);
        array_splice($files, $after + 1, 0, [$early]);

        foreach ($files as $file) {
            if (Artisan::call('migrate', ['--path' => $file, '--realpath' => true, '--force' => true]) !== 0) {
                throw new RuntimeException('Migration failed: ' . basename($file) . ' ' . Artisan::output());
            }
        }

        return ['migrations' => DB::table('migrations')->count()];
    },

    'reset' => function () {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['restrictions', 'email_verification_tokens', 'payment_allocations', 'payment_reviews', 'student_installments', 'installment_plan_items', 'installment_plans',
            'payments', 'enrollments', 'enrollment_intents', 'personal_access_tokens', 'security_audit_logs',
            'admin_invitations', 'password_reset_tokens', 'cohort_course', 'cohorts', 'courses', 'users', 'settings', 'cache', 'cache_locks'] as $table) {
            DB::table($table)->delete();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        cache()->flush();
        Setting::setValue('platform_currency', 'GHS');
        Setting::setValue('enrollment_fee', '20');
        Setting::setValue('payment_active_gateway', 'paystack');
        Setting::setValue('paystack_secret_key', 'sk_test_concurrency');

        return [];
    },

    'seed' => function (array $args) {
        $make = fn (string $role, array $extra = []) => User::create($extra + [
            'name' => ucfirst($role), 'email' => Str::random(12) . '@example.test', 'password' => 'Password-1x',
            'role' => $role, 'status' => 'active', 'has_active_enrollment' => true,
        ]);
        $student = $make('student', $args['student'] ?? []);
        $admin = $make('admin');
        // A course given by id is shared with the other seeds, so that several students contend for it.
        $course = ! empty($args['course_id'])
            ? Course::query()->findOrFail($args['course_id'])
            : Course::create([
                'title' => 'Concurrency course ' . Str::random(8), 'description' => 'd', 'instructor_id' => $make('instructor')->id,
                'price' => $args['price'] ?? 100, 'price_minor' => (int) round(($args['price'] ?? 100) * 100),
                'currency' => array_key_exists('course_currency', $args) ? $args['course_currency'] : 'GHS', 'duration_weeks' => 4,
                'start_date' => now()->addWeek(), 'status' => 'published', 'published' => true,
            ]);

        $payments = [];
        foreach ($args['payments'] ?? [] as $spec) {
            $reference = (string) Str::uuid();
            $state = Str::random(64);
            $payment = new Payment;
            foreach ([
                'id' => (string) Str::uuid(), 'student_id' => $student->id, 'course_id' => (string) $course->id,
                'amount' => $spec['amount'], 'amount_minor' => (int) round($spec['amount'] * 100), 'currency' => 'GHS',
                'status' => $spec['status'] ?? 'pending', 'gateway' => 'paystack', 'payment_method' => 'paystack',
                'reference' => $reference, 'paystack_reference' => $reference,
                'payment_type' => $spec['type'] ?? 'balance', 'verify_token_hash' => hash('sha256', $state),
            ] + (isset($spec['agreed_total_minor']) ? ['agreed_total_minor' => $spec['agreed_total_minor']] : []) as $key => $value) {
                $payment->{$key} = $value;
            }
            $payment->save();
            $payments[] = ['id' => $payment->id, 'reference' => $reference, 'state' => $state,
                'amount_minor' => $payment->amount_minor];
        }

        $enrollmentId = null;
        if (isset($args['enrollment'])) {
            $enrollmentId = (string) Str::uuid();
            DB::table('enrollments')->insert($args['enrollment'] + [
                'id' => $enrollmentId, 'student_id' => $student->id, 'course_id' => (string) $course->id,
                'enrolled_at' => now(), 'payment_status' => 'pending', 'total_price' => $args['price'] ?? 100,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $intent = ! empty($args['intent'])
            ? EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'awaiting_course'])
            : null;

        return [
            'student_id' => $student->id, 'student_email' => $student->email, 'course_id' => (string) $course->id,
            'admin_id' => $admin->id, 'intent_id' => $intent?->id, 'payments' => $payments, 'enrollment_id' => $enrollmentId,
            'student_token' => $student->createToken('auth_token')->plainTextToken,
            'admin_token' => $admin->createToken('auth_token')->plainTextToken,
        ];
    },

    'inspect' => fn (array $args) => [
        'user' => (array) DB::table('users')->where('id', $args['student_id'])->first(['status', 'has_active_enrollment']),
        'enrollments' => DB::table('enrollments')->where('student_id', $args['student_id'])
            ->get(['amount_paid', 'balance_due', 'payment_status', 'access_locked', 'confirmation_sent_at'])
            ->map(fn ($row) => (array) $row)->all(),
        'payments' => DB::table('payments')->where('student_id', $args['student_id'])->orderBy('amount')
            ->get(['id', 'amount', 'status'])->map(fn ($row) => (array) $row)->all(),
        'tokens' => DB::table('personal_access_tokens')->where('tokenable_id', $args['student_id'])->count(),
        'mismatches' => DB::table('security_audit_logs')->where('event', 'payment.verification_mismatch')->where('subject_id', $args['student_id'])->count(),
        'reviews' => DB::table('payment_reviews')->whereIn('payment_id', DB::table('payments')->where('student_id', $args['student_id'])->pluck('id'))->count(),
        'deadlocks' => $deadlocks(),
    ],

    'active_admins' => fn () => ['count' => DB::table('users')->where('role', 'admin')->where('status', 'active')->count()],

    // Cohorts: any administrator request about them, and what a cohort holds afterwards.
    'cohort' => fn (array $args) => $send($args['method'], $args['path'], $args['body'], ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']]),

    'inspect_cohort' => fn (array $args) => isset($args['code'])
        ? ['cohorts' => DB::table('cohorts')->where('code', $args['code'])->count()]
        : [
            'status' => DB::table('cohorts')->where('id', $args['id'])->value('status'),
            'courses' => DB::table('cohort_course')->where('cohort_id', $args['id'])->count(),
            'members' => DB::table('enrollments')->where('cohort_id', $args['id'])->count(),
        ],

    'expire_cache' => fn () => ['rows' => DB::table('cache')->update(['expiration' => time() - 5])],

    'webhook' => function (array $args) use ($send) {
        $body = ['event' => 'charge.success', 'data' => ['reference' => $args['reference']]];

        return $send('POST', '/api/webhooks/paystack', $body, [
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', json_encode($body), 'sk_test_concurrency'),
        ]);
    },

    'verify' => fn (array $args) => $send('POST', '/api/payments/verify', $args['body'],
        isset($args['token']) ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']] : []),

    'initiate' => fn (array $args) => $send('POST', '/api/payments/initiate', $args['body'],
        isset($args['token']) ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']] : []),

    'deactivate' => fn (array $args) => $send('POST', "/api/users/{$args['student_id']}/deactivate", ['reason' => 'concurrency test'],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']]),

    // Platform currency: an administrator changes it, enrols a student, and the state is read back.
    'change_currency' => fn (array $args) => $send('PUT', '/api/platform-settings/currency', ['currency' => $args['currency']],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']]),

    'enrol' => fn (array $args) => $send('POST', '/api/enrollments', [
        'student_id' => $args['student_id'], 'course_id' => $args['course_id'], 'reason' => 'concurrency test',
    ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']]),

    // Course price and currency: an administrator edits a course, and the state is read back.
    'update_course' => fn (array $args) => $send('PUT', "/api/courses/{$args['course_id']}", $args['body'],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']]),

    'inspect_course' => fn (array $args) => [
        'course' => (array) DB::table('courses')->where('id', $args['course_id'])->first(['price', 'currency']),
        'payments' => DB::table('payments')->where('course_id', $args['course_id'])->orderBy('created_at')
            ->get(['currency', 'amount_minor', 'agreed_total_minor', 'status'])->map(fn ($row) => (array) $row)->all(),
        'enrollments' => DB::table('enrollments')->where('course_id', $args['course_id'])
            ->get(['total_price', 'amount_paid', 'balance_due', 'payment_status'])->map(fn ($row) => (array) $row)->all(),
        'edits' => DB::table('security_audit_logs')->where('event', 'course.updated')->count(),
        'deadlocks' => $deadlocks(),
    ],

    // Discount codes: one is made directly, and what it holds and has given out is read back.
    'create_code' => function (array $args) {
        $code = \App\Models\DiscountCode::create([
            'code' => $args['code'], 'type' => 'percent', 'percent_bp' => $args['percent_bp'] ?? 1000,
            'all_courses' => true, 'active' => true, 'max_uses' => $args['max_uses'] ?? null,
        ]);

        return ['code_id' => $code->id];
    },

    'inspect_code' => fn (array $args) => [
        'redemptions' => DB::table('discount_redemptions')->where('discount_code_id', $args['code_id'])
            ->get(['student_id', 'status', 'payment_id'])->map(fn ($row) => (array) $row)->all(),
        'payments' => DB::table('payments')->where('course_id', $args['course_id'])->count(),
        'deadlocks' => $deadlocks(),
    ],

    // Installment plans: an administrator makes one, edits or retires it, and issues its schedule.
    'create_plan' => function (array $args) use ($send) {
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']];
        $created = $send('POST', '/api/admin/installment-plans', [
            'course_id' => $args['course_id'], 'name' => 'Two parts', 'grace_days' => 5, 'items' => [
                ['amount_minor' => 5000, 'due_on' => now()->addDays(30)->toDateString()],
                ['amount_minor' => 5000, 'due_on' => now()->addDays(60)->toDateString()],
            ],
        ], $auth);
        $id = $created['body']['data']['id'] ?? null;
        if (! ($args['activate'] ?? true)) {
            return ['plan_id' => $id, 'status' => $created['status']];
        }
        $activated = $send('POST', "/api/admin/installment-plans/{$id}/activate", [], $auth);

        return ['plan_id' => $id, 'status' => $activated['status']];
    },

    'activate_plan' => fn (array $args) => $send('POST', "/api/admin/installment-plans/{$args['plan_id']}/activate", [],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']]),

    // Every enrolment of a course with its schedule rows, and the course's active plans.
    'inspect_schedules' => fn (array $args) => [
        'enrollments' => DB::table('enrollments')->where('course_id', $args['course_id'])->orderBy('student_id')->get(['id', 'student_id', 'total_price'])
            ->map(fn ($row) => (array) $row + ['rows' => DB::table('student_installments')->where('enrollment_id', $row->id)
                ->whereNull('superseded_at')->orderBy('sequence')->get(['sequence', 'plan_version', 'amount_minor'])
                ->map(fn ($item) => (array) $item)->all(),
                'all_rows' => DB::table('student_installments')->where('enrollment_id', $row->id)->count()])->all(),
        'active_plans' => DB::table('installment_plans')->where('course_id', $args['course_id'])->where('status', 'active')->count(),
        'deadlocks' => $deadlocks(),
    ],

    'update_plan' => fn (array $args) => $send('PUT', "/api/admin/installment-plans/{$args['plan_id']}", $args['body'],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']]),

    'retire_plan' => fn (array $args) => $send('POST', "/api/admin/installment-plans/{$args['plan_id']}/deactivate", [],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']]),

    'issue' => fn (array $args) => $send('POST', "/api/enrollments/{$args['enrollment_id']}/installments",
        ['plan_id' => $args['plan_id'], 'reason' => 'concurrency test'], ['HTTP_AUTHORIZATION' => 'Bearer ' . $args['token']]),

    'inspect_schedule' => fn (array $args) => [
        'rows' => DB::table('student_installments')->where('enrollment_id', $args['enrollment_id'])->orderBy('sequence')
            ->get(['plan_version', 'amount_minor'])->map(fn ($row) => (array) $row)->all(),
        'deadlocks' => $deadlocks(),
    ],

    'remove_currency_row' => function () {
        DB::table('settings')->where('key', 'platform_currency')->delete();
        cache()->flush();

        return [];
    },

    'inspect_currency' => fn () => [
        'rows' => DB::table('settings')->where('key', 'platform_currency')->pluck('value')->all(),
        'payments' => DB::table('payments')->orderBy('created_at')->get(['currency', 'status', 'course_id'])->map(fn ($row) => (array) $row)->all(),
        'enrollments' => DB::table('enrollments')->count(),
        'audits' => DB::table('security_audit_logs')->where('event', 'settings.updated')->count(),
        'deadlocks' => $deadlocks(),
    ],

    'login' => fn (array $args) => $send('POST', '/api/login', [
        'email' => $args['email'], 'password' => $args['password'], 'login_as' => 'student',
    ], ['REMOTE_ADDR' => $args['address']]),

    // Holds an uncommitted row for a cache key and then withdraws it, so that every request waiting
    // to insert the same key is released at once: the case in which InnoDB picks a deadlock victim.
    'hold_cache_key' => function (array $args) {
        DB::beginTransaction();
        DB::table('cache')->insert(['key' => $args['key'], 'value' => 'held', 'expiration' => time() + 60]);
        usleep((int) ($args['seconds'] * 1_000_000));
        DB::rollBack();

        return [];
    },

    // The email is sent after the response, so the request is also terminated. Nothing leaves:
    // mail is faked. What shows that a link was made is its stored token.
    'reset_link' => function (array $args) {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'mail.example.test',
            'mail.from.address' => 'no-reply@example.test']);
        $request = Request::create('https://api.example.test/api/password/reset-request', 'POST', [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $args['address'],
        ], json_encode(['email' => $args['email']]));
        $kernel = app(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return ['status' => $response->getStatusCode(), 'links' => DB::table('password_reset_tokens')->count()];
    },
];

// Wait until every process of this round has booted, then start together.
if (isset($job['barrier'])) {
    touch($job['barrier'] . '/ready-' . getmypid());
    $limit = microtime(true) + 90;
    while (! file_exists($job['barrier'] . '/go')) {
        if (microtime(true) > $limit) {
            fwrite(STDERR, "The start signal never came.\n");
            exit(3);
        }
        usleep(2000);
        clearstatcache();
    }
}
usleep((int) (($job['delay'] ?? 0) * 1_000_000));

// Holds this process for a while after its first query containing every given fragment,
// so that another process arrives while the locks are held.
if (isset($job['pause'])) {
    $paused = false;
    DB::listen(function ($query) use ($job, &$paused) {
        foreach ($job['pause']['query'] as $fragment) {
            if ($paused || ! str_contains($query->sql, $fragment)) {
                return;
            }
        }
        $paused = true;
        usleep((int) ($job['pause']['seconds'] * 1_000_000));
    });
}

$began = microtime(true);
try {
    $result = $actions[$job['action']]($job['args'] ?? []);
} catch (Throwable $e) {
    $result = ['exception' => $e::class . ': ' . substr($e->getMessage(), 0, 500)];
}

echo json_encode($result + [
    'seconds' => round(microtime(true) - $began, 2),
    'mails' => Mail::queued(EnrollmentConfirmed::class)->count(),
    'errors' => $errors,
]);
