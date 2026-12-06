<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Fake students, courses, enrolments and payments for manual testing of the admin
 * dashboard and payment screens.
 *
 * Create (re-running resets the demo data to the same starting point):
 *   php artisan db:seed --class=DemoDataSeeder
 * Remove:
 *   php artisan tinker --execute="(new Database\Seeders\DemoDataSeeder)->purge();"
 *
 * Safety:
 *  - Deliberately NOT called from DatabaseSeeder, so `migrate --seed` never creates it.
 *  - Refuses to run outside the local/testing environments, and refuses any database
 *    that is not a local file or a localhost server.
 *  - Touches only rows it created: users @demo.test, courses with slug demo-*, and
 *    payments referenced DEMO-*. Existing data is left alone.
 *  - No gateway calls are made; payment references and responses are fake.
 */
class DemoDataSeeder extends Seeder
{
    private const EMAIL_DOMAIN = 'demo.test';

    private const SLUG_PREFIX = 'demo-';

    private const REFERENCE_PREFIX = 'DEMO-';

    /** @var array<int, array{title: string, price: int, weeks: int}> */
    private const COURSES = [
        ['title' => 'Demo: Full-Stack Web Development', 'price' => 1200, 'weeks' => 12],
        ['title' => 'Demo: Data Analysis with Python', 'price' => 900, 'weeks' => 8],
        ['title' => 'Demo: UI/UX Design Fundamentals', 'price' => 600, 'weeks' => 6],
        ['title' => 'Demo: Digital Marketing Essentials', 'price' => 300, 'weeks' => 4],
    ];

    private const ENROLLMENT_FEE = 50;

    private const FIRST_NAMES = ['Kwame', 'Ama', 'Kofi', 'Akosua', 'Yaw', 'Abena', 'Kojo', 'Efua', 'Nana', 'Esi',
        'Kwesi', 'Adwoa', 'Femi', 'Chidi', 'Zainab', 'Samuel', 'Grace', 'Daniel', 'Ruth', 'Michael'];

    private const LAST_NAMES = ['Mensah', 'Owusu', 'Boateng', 'Asante', 'Addo', 'Appiah', 'Osei', 'Agyeman',
        'Darko', 'Quaye', 'Tetteh', 'Amoah', 'Badu', 'Ofori', 'Annan'];

    public function run(): void
    {
        if (! $this->safeToRun()) {
            return;
        }

        // Fixed seed: every run produces the same people, amounts and dates.
        mt_srand(20261201);

        $this->purge();

        $configured = (string) config('seeding.test_user_password');
        $password = $configured !== '' ? $configured : Str::password(20, symbols: false);
        $passwordHash = Hash::make($password);

        $now = now();
        DB::transaction(function () use ($passwordHash, $now) {
            $instructorId = $this->createInstructor($passwordHash, $now);
            $courses = $this->createCourses($instructorId, $now);
            $students = $this->createStudents(40, $passwordHash, $now);
            $this->createEnrollmentsAndPayments($students, $courses, $now);
        });

        $counts = [
            'students' => DB::table('users')->where('email', 'like', '%@' . self::EMAIL_DOMAIN)->where('role', 'student')->count(),
            'enrolments' => DB::table('enrollments')->join('courses', 'courses.id', '=', 'enrollments.course_id')
                ->where('courses.slug', 'like', self::SLUG_PREFIX . '%')->count(),
            'payments' => DB::table('payments')->where('reference', 'like', self::REFERENCE_PREFIX . '%')->count(),
        ];
        $this->command?->info("Demo data created: {$counts['students']} students, {$counts['enrolments']} enrolments, {$counts['payments']} payments.");
        $this->command?->info('Demo students: demo.student01@' . self::EMAIL_DOMAIN . ' ... demo.student40@' . self::EMAIL_DOMAIN
            . ($configured !== '' ? ' (password from SEED_TEST_USER_PASSWORD)' : " (password: {$password})"));
    }

    /**
     * Removes everything this seeder created, and nothing else.
     */
    public function purge(): void
    {
        if (! $this->safeToRun()) {
            return;
        }

        DB::transaction(function () {
            $studentIds = DB::table('users')->where('email', 'like', '%@' . self::EMAIL_DOMAIN)->pluck('id');
            $courseIds = DB::table('courses')->where('slug', 'like', self::SLUG_PREFIX . '%')->pluck('id');

            DB::table('enrollments')->whereIn('student_id', $studentIds)->orWhereIn('course_id', $courseIds)->delete();
            DB::table('payments')->where('reference', 'like', self::REFERENCE_PREFIX . '%')
                ->orWhereIn('student_id', $studentIds)->orWhereIn('course_id', $courseIds)->delete();
            // Instructor assignments (#37) refuse the course delete, so they go first.
            DB::table('course_instructors')->whereIn('course_id', $courseIds)->delete();
            DB::table('courses')->whereIn('id', $courseIds)->delete();
            DB::table('users')->whereIn('id', $studentIds)->delete();
        });
    }

    private function safeToRun(): bool
    {
        if (! app()->environment('local', 'testing')) {
            $this->command?->error('Demo data can only be created in the local and testing environments.');

            return false;
        }

        $config = config('database.connections.' . config('database.default'));
        $driver = (string) ($config['driver'] ?? '');
        $host = strtolower((string) ($config['host'] ?? ''));

        $isLocalDatabase = $driver === 'sqlite' || in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (! $isLocalDatabase) {
            $this->command?->error("Refusing to create demo data in a non-local database (host: {$host}).");

            return false;
        }

        return true;
    }

    private function createInstructor(string $passwordHash, $now): int
    {
        $email = 'demo.instructor@' . self::EMAIL_DOMAIN;
        $existing = DB::table('users')->where('email', $email)->value('id');
        if ($existing) {
            return (int) $existing;
        }

        return (int) DB::table('users')->insertGetId([
            'name' => 'Demo Instructor',
            'full_name' => 'Demo Instructor',
            'email' => $email,
            'password' => $passwordHash,
            'role' => 'instructor',
            'status' => 'active',
            'email_verified_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return array<int, array{id: string, price: int, currency: string, start: \Illuminate\Support\Carbon}>
     */
    private function createCourses(int $instructorId, $now): array
    {
        $courses = [];
        foreach (self::COURSES as $i => $def) {
            $id = (string) Str::uuid7();
            $start = $now->copy()->subDays(60)->addDays($i * 20);
            DB::table('courses')->insert([
                'id' => $id,
                'title' => $def['title'],
                'slug' => self::SLUG_PREFIX . Str::slug(Str::after($def['title'], 'Demo: ')),
                'description' => 'Demo course used for testing. Not a real offering.',
                'short_description' => 'Demo course for testing.',
                'instructor_id' => $instructorId,
                'price' => $def['price'],
                'price_minor' => $def['price'] * 100,
                'currency' => 'GHS',
                'duration_weeks' => $def['weeks'],
                'duration_value' => $def['weeks'],
                'duration_unit' => 'weeks',
                'status' => 'published',
                'published' => true,
                'enrollment_count' => 0,
                'start_date' => $start,
                'end_date' => $start->copy()->addWeeks($def['weeks']),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            // The demo instructor teaches every demo course (#37: access comes from assignments).
            DB::table('course_instructors')->insert([
                'id' => (string) Str::uuid(),
                'course_id' => $id,
                'instructor_id' => $instructorId,
                'role' => 'lead',
                'starts_on' => $now->toDateString(),
                'ends_on' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $courses[] = ['id' => $id, 'price' => $def['price'], 'currency' => 'GHS', 'start' => $start];
        }

        return $courses;
    }

    /**
     * @return array<int, int> student ids
     */
    private function createStudents(int $count, string $passwordHash, $now): array
    {
        $ids = [];
        for ($n = 1; $n <= $count; $n++) {
            $first = self::FIRST_NAMES[array_rand(self::FIRST_NAMES)];
            $last = self::LAST_NAMES[array_rand(self::LAST_NAMES)];
            $created = $now->copy()->subDays(mt_rand(5, 90));
            $ids[] = (int) DB::table('users')->insertGetId([
                'name' => "{$first} {$last}",
                'full_name' => "{$first} {$last}",
                'email' => sprintf('demo.student%02d@%s', $n, self::EMAIL_DOMAIN),
                'password' => $passwordHash,
                'role' => 'student',
                'phone' => '+23324' . mt_rand(1000000, 9999999),
                'status' => 'active',
                'has_active_enrollment' => false,
                'email_verified_at' => $created,
                'created_at' => $created,
                'updated_at' => $created,
            ]);
        }

        return $ids;
    }

    /**
     * Gives each student one to three enrolments across the demo courses, in a spread of
     * states so every dashboard figure and filter has something to show.
     */
    private function createEnrollmentsAndPayments(array $students, array $courses, $now): void
    {
        // scenario => weight
        $scenarios = [
            'paid_full' => 30,
            'fee_only_on_time' => 22,
            'fee_only_overdue_locked' => 12,
            'part_paid' => 10,
            'abandoned_pending' => 14,
            'failed_then_paid' => 7,
            'failed_only' => 5,
        ];
        $bag = [];
        foreach ($scenarios as $name => $weight) {
            $bag = array_merge($bag, array_fill(0, $weight, $name));
        }

        $activeStudents = [];
        foreach ($students as $studentId) {
            $take = [1, 1, 1, 2, 2, 3][array_rand([1, 1, 1, 2, 2, 3])];
            $picked = (array) array_rand($courses, min($take, count($courses)));
            foreach ($picked as $courseIndex) {
                $scenario = $bag[array_rand($bag)];
                if ($this->createOne($studentId, $courses[$courseIndex], $scenario, $now)) {
                    $activeStudents[$studentId] = true;
                }
            }
        }

        if ($activeStudents) {
            DB::table('users')->whereIn('id', array_keys($activeStudents))->update(['has_active_enrollment' => true]);
        }
        foreach ($courses as $course) {
            DB::table('courses')->where('id', $course['id'])->update([
                'enrollment_count' => DB::table('enrollments')->where('course_id', $course['id'])->count(),
            ]);
        }
    }

    /**
     * @return bool whether the student ended up with an active enrolment
     */
    private function createOne(int $studentId, array $course, string $scenario, $now): bool
    {
        $total = $course['price'];
        $fee = min(self::ENROLLMENT_FEE, $total);
        $enrolledAt = $now->copy()->subDays(mt_rand(1, 85))->subMinutes(mt_rand(0, 1439));
        $deadline = $course['start']->copy()->addDays(14);

        $enrollmentId = (string) Str::uuid7();
        $payments = [];   // each: [status, amount, type, at]
        $paid = 0;
        $paymentStatus = 'pending';
        $locked = false;

        switch ($scenario) {
            case 'paid_full':
                $payments[] = ['successful', $fee, 'enrollment_fee', $enrolledAt];
                if ($total > $fee) {
                    $payments[] = ['successful', $total - $fee, 'balance', $enrolledAt->copy()->addDays(mt_rand(1, 12))];
                }
                $paid = $total;
                $paymentStatus = 'paid';
                break;

            case 'fee_only_on_time':
                $payments[] = ['successful', $fee, 'enrollment_fee', $enrolledAt];
                $paid = $fee;
                $deadline = $now->copy()->addDays(mt_rand(3, 30));
                break;

            case 'fee_only_overdue_locked':
                $payments[] = ['successful', $fee, 'enrollment_fee', $enrolledAt];
                $paid = $fee;
                $deadline = $now->copy()->subDays(mt_rand(2, 25));
                $locked = true;
                break;

            case 'part_paid':
                $payments[] = ['successful', $fee, 'enrollment_fee', $enrolledAt];
                $extra = (int) (round(($total - $fee) * mt_rand(25, 70) / 100 / 10) * 10);
                if ($extra > 0 && $fee + $extra < $total) {
                    $payments[] = ['successful', $extra, 'balance', $enrolledAt->copy()->addDays(mt_rand(1, 10))];
                    $paid = $fee + $extra;
                } else {
                    $paid = $fee;
                }
                $deadline = $now->copy()->addDays(mt_rand(5, 40));
                break;

            case 'abandoned_pending':
                $payments[] = ['pending', $fee, 'enrollment_fee', $enrolledAt];
                break;

            case 'failed_then_paid':
                $payments[] = ['failed', $fee, 'enrollment_fee', $enrolledAt];
                $payments[] = ['successful', $fee, 'enrollment_fee', $enrolledAt->copy()->addMinutes(mt_rand(5, 90))];
                $paid = $fee;
                $deadline = $now->copy()->addDays(mt_rand(3, 30));
                break;

            case 'failed_only':
                $payments[] = ['failed', $fee, 'enrollment_fee', $enrolledAt];
                break;
        }

        // Only an enrolment with some money behind it is a real one; abandoned and failed
        // attempts leave a payment record but no enrolment.
        $hasEnrollment = $paid > 0;

        $linkedPaymentId = null;
        foreach ($payments as [$status, $amount, $type, $at]) {
            $paymentId = (string) Str::uuid7();
            $reference = self::REFERENCE_PREFIX . strtoupper(Str::random(12));
            DB::table('payments')->insert([
                'id' => $paymentId,
                'student_id' => $studentId,
                'course_id' => $course['id'],
                'amount' => $amount,
                'amount_minor' => $amount * 100,
                'currency' => $course['currency'],
                'status' => $status,
                'payment_method' => 'paystack',
                'paystack_reference' => $reference,
                'reference' => $reference,
                'gateway' => 'paystack',
                'payment_type' => $type,
                'paystack_response' => json_encode(['demo' => true, 'status' => $status === 'successful']),
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            if ($status === 'successful' && $linkedPaymentId === null) {
                $linkedPaymentId = $paymentId;
            }
        }

        if (! $hasEnrollment) {
            return false;
        }

        DB::table('enrollments')->insert([
            'id' => $enrollmentId,
            'student_id' => $studentId,
            'course_id' => $course['id'],
            'payment_id' => $linkedPaymentId,
            'enrolled_at' => $enrolledAt,
            'payment_status' => $paymentStatus,
            // Paid in part or in full, so active: what a verified payment sets (and the
            // status migration's backfill rule), and what instructor student counts read.
            'status' => 'active',
            'activated_at' => $enrolledAt,
            'amount_paid' => $paid,
            'total_price' => $total,
            'balance_due' => max(0, $total - $paid),
            'payment_deadline' => $deadline,
            'access_locked' => $locked,
            'confirmation_sent_at' => $enrolledAt->copy()->addSeconds(3),
            'created_at' => $enrolledAt,
            'updated_at' => $enrolledAt,
        ]);

        return ! $locked;
    }
}
