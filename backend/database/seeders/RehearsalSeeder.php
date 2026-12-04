<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Representative data for rehearsing migrations (#20). It fills every student, course,
 * enrolment, payment and assessment table that exists, using the columns that exist at
 * the time, so it can run against an older schema and the later migrations' backfills
 * are tested on real-looking rows.
 *
 * It deliberately includes awkward cases: unpaid, part-paid and failed enrolments, prices
 * with pesewas (e.g. 1499.99), students with no enrolment, a course with no modules, an
 * assignment with no course, and ungraded submissions.
 *
 * Never runs in production. Run with: php artisan db:seed --class=RehearsalSeeder
 * The output is the same on every run (fixed random seed).
 */
class RehearsalSeeder extends Seeder
{
    private const STUDENTS = 120;

    private const INSTRUCTORS = 4;

    private const COURSES = 8;

    /** @var array<string, list<string>> */
    private array $columns = [];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('RehearsalSeeder must never run in production.');
        }

        if (DB::table('users')->exists()) {
            throw new RuntimeException('RehearsalSeeder expects an empty database. Run php artisan migrate:fresh first.');
        }

        mt_srand(20);
        $password = Hash::make('rehearsal-only');
        $start = Carbon::create(2026, 1, 12, 9);

        // Users: 1 admin, instructors, students (the last 10 students never enrol).
        $this->insert('users', [$this->user('admin', 1, $password)]);
        $instructorIds = [];
        for ($i = 1; $i <= self::INSTRUCTORS; $i++) {
            $instructorIds[] = $this->insert('users', [$this->user('instructor', $i, $password)], returnId: true);
        }
        $studentIds = [];
        for ($i = 1; $i <= self::STUDENTS; $i++) {
            $studentIds[] = $this->insert('users', [$this->user('student', $i, $password)], returnId: true);
        }

        // Courses, modules, lessons, sessions, resources.
        $prices = [0, 350.00, 499.50, 750.00, 1200.00, 1499.99, 2000.00, 99.95];
        $courses = [];
        for ($c = 0; $c < self::COURSES; $c++) {
            $id = (string) Str::uuid();
            $courses[] = ['id' => $id, 'price' => $prices[$c]];
            $this->insert('courses', [[
                'id' => $id,
                'title' => 'Rehearsal Course ' . ($c + 1),
                'description' => 'Representative course used to rehearse migrations.',
                'short_description' => 'Course ' . ($c + 1),
                'instructor_id' => $instructorIds[$c % count($instructorIds)],
                'price' => $prices[$c],
                'currency' => 'GHS',
                'duration_weeks' => 4 + $c,
                'status' => $c === 7 ? 'draft' : ($c === 6 ? 'archived' : 'published'),
                'enrollment_count' => 0,
                'max_students' => 60,
                'start_date' => $start->copy()->addWeeks($c),
                'end_date' => $start->copy()->addWeeks($c + 8),
                'created_at' => $start,
                'updated_at' => $start,
            ]]);

            if ($c === 5) {
                continue; // a course with no content yet
            }

            for ($m = 0; $m < 3; $m++) {
                $moduleId = (string) Str::uuid();
                $this->insert('course_modules', [[
                    'id' => $moduleId, 'course_id' => $id, 'title' => 'Module ' . ($m + 1),
                    'description' => null, 'order_index' => $m, 'created_at' => $start, 'updated_at' => $start,
                ]]);

                if (Schema::hasTable('course_lessons')) {
                    for ($l = 0; $l < 3; $l++) {
                        $this->insert('course_lessons', [[
                            'id' => (string) Str::uuid(), 'module_id' => $moduleId, 'title' => 'Lesson ' . ($l + 1),
                            'content' => 'Lesson text.', 'order_index' => $l,
                            'topics' => json_encode(['topic']), 'learning_outcomes' => json_encode(['outcome']),
                            'created_at' => $start, 'updated_at' => $start,
                        ]]);
                    }
                }

                $this->insert('course_sessions', [[
                    'id' => (string) Str::uuid(), 'course_id' => $id, 'module_id' => $moduleId,
                    'title' => 'Live session ' . ($m + 1), 'scheduled_at' => $start->copy()->addWeeks($c + $m),
                    'duration_minutes' => 60, 'status' => 'scheduled', 'created_at' => $start, 'updated_at' => $start,
                ]]);
            }

            $this->insert('resources', [[
                'id' => (string) Str::uuid(), 'course_id' => $id, 'title' => 'Reading list',
                'type' => 'link', 'url' => 'https://example.com/reading', 'created_at' => $start, 'updated_at' => $start,
            ]]);
        }

        // Enrolments and payments. Students 1..110 enrol in 1-3 courses each.
        $enrolments = [];
        foreach (array_slice($studentIds, 0, self::STUDENTS - 10) as $s => $studentId) {
            $picked = [];
            $count = 1 + ($s % 3);
            for ($k = 0; $k < $count; $k++) {
                $course = $courses[($s + $k * 3) % self::COURSES];
                if (isset($picked[$course['id']])) {
                    continue;
                }
                $picked[$course['id']] = true;

                $roll = mt_rand(1, 10);
                [$status, $paid] = match (true) {
                    $course['price'] == 0 => ['paid', 0.0],
                    $roll <= 6 => ['paid', $course['price']],
                    $roll <= 8 => ['pending', round($course['price'] * 0.4, 2)], // part-paid
                    $roll === 9 => ['pending', 0.0],
                    default => ['failed', 0.0],
                };

                $enrolmentId = (string) Str::uuid();
                $when = $start->copy()->addDays(mt_rand(0, 60));
                $enrolments[] = ['id' => $enrolmentId, 'student' => $studentId, 'course' => $course['id']];

                $this->insert('enrollments', [[
                    'id' => $enrolmentId, 'student_id' => $studentId, 'course_id' => $course['id'],
                    'enrolled_at' => $when, 'payment_status' => $status, 'amount_paid' => $paid,
                    'created_at' => $when, 'updated_at' => $when,
                ]]);

                if ($course['price'] == 0) {
                    continue;
                }

                $paymentStatus = ['paid' => 'successful', 'pending' => $paid > 0 ? 'successful' : 'pending', 'failed' => 'failed'][$status];
                $this->insert('payments', [[
                    'id' => (string) Str::uuid(), 'student_id' => $studentId, 'course_id' => $course['id'],
                    'amount' => $paid > 0 ? $paid : $course['price'], 'currency' => 'GHS',
                    'status' => $paymentStatus, 'payment_method' => 'paystack',
                    'paystack_reference' => 'RH-' . strtoupper(Str::random(12)),
                    'paystack_response' => json_encode(['rehearsal' => true]),
                    'created_at' => $when, 'updated_at' => $when,
                ]]);
            }
        }

        // Assignments, submissions, files, grades.
        foreach ($courses as $c => $course) {
            for ($a = 0; $a < 2; $a++) {
                $assignmentId = (string) Str::uuid();
                $this->insert('assignments', [[
                    'id' => $assignmentId, 'course_id' => $course['id'], 'title' => "Assignment {$a}",
                    'instructions' => 'Submit your work.', 'due_at' => $start->copy()->addWeeks($c + $a + 2),
                    'created_by' => $instructorIds[$c % count($instructorIds)], 'created_at' => $start, 'updated_at' => $start,
                ]]);

                foreach ($enrolments as $e => $enrolment) {
                    if ($enrolment['course'] !== $course['id'] || $e % 4 === 0) {
                        continue; // about a quarter never submit
                    }
                    $submissionId = (string) Str::uuid();
                    $this->insert('submissions', [[
                        'id' => $submissionId, 'assignment_id' => $assignmentId, 'user_id' => $enrolment['student'],
                        'body' => 'My answer.', 'submitted_at' => $start, 'created_at' => $start, 'updated_at' => $start,
                    ]]);
                    $this->insert('submission_files', [[
                        'id' => (string) Str::uuid(), 'submission_id' => $submissionId,
                        'storage_path' => "submissions/{$submissionId}.pdf", 'original_name' => 'answer.pdf',
                        'mime_type' => 'application/pdf', 'file_size' => 20480, 'created_at' => $start, 'updated_at' => $start,
                    ]]);
                    if ($e % 3 !== 0) { // some stay ungraded
                        $this->insert('grades', [[
                            'id' => (string) Str::uuid(), 'submission_id' => $submissionId,
                            'score' => mt_rand(4000, 10000) / 100, 'max_score' => 100, 'feedback' => 'Good work.',
                            'graded_by' => $instructorIds[$c % count($instructorIds)], 'created_at' => $start, 'updated_at' => $start,
                        ]]);
                    }
                }
            }
        }

        // An assignment with no course (allowed by the schema today).
        $this->insert('assignments', [[
            'id' => (string) Str::uuid(), 'course_id' => null, 'title' => 'Orphan assignment',
            'created_by' => $instructorIds[0], 'created_at' => $start, 'updated_at' => $start,
        ]]);

        // Certificates, announcements, messages.
        foreach (array_slice($enrolments, 0, 15) as $enrolment) {
            $this->insert('certificates', [[
                'id' => (string) Str::uuid(), 'student_id' => $enrolment['student'], 'course_id' => $enrolment['course'],
                'certificate_url' => 'https://example.com/cert.pdf', 'issued_at' => $start, 'created_at' => $start, 'updated_at' => $start,
            ]]);
        }
        foreach ($courses as $c => $course) {
            $this->insert('announcements', [[
                'id' => (string) Str::uuid(), 'course_id' => $course['id'], 'title' => 'Welcome',
                'content' => 'Welcome to the course.', 'author_id' => $instructorIds[$c % count($instructorIds)],
                'created_at' => $start, 'updated_at' => $start,
            ]]);
            $this->insert('messages', [[
                'id' => (string) Str::uuid(), 'sender_id' => $instructorIds[$c % count($instructorIds)],
                'recipient_id' => $studentIds[$c], 'course_id' => $course['id'], 'subject' => 'Hello',
                'content' => 'Message body.', 'read' => false, 'created_at' => $start, 'updated_at' => $start,
            ]]);
        }

        $this->command?->info(sprintf(
            'Rehearsal data: %d users, %d courses, %d enrolments, %d payments, %d submissions.',
            DB::table('users')->count(), DB::table('courses')->count(), DB::table('enrollments')->count(),
            DB::table('payments')->count(), DB::table('submissions')->count()
        ));
    }

    private function user(string $role, int $n, string $password): array
    {
        $now = Carbon::create(2026, 1, 5, 8);

        return [
            'name' => ucfirst($role) . " {$n}",
            'full_name' => ucfirst($role) . " Number {$n}",
            'email' => "{$role}{$n}@rehearsal.test",
            'password' => $password,
            'role' => $role,
            'phone' => '+23320000' . str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'email_verified_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /** Inserts rows using only the columns this table has right now. */
    private function insert(string $table, array $rows, bool $returnId = false): mixed
    {
        $this->columns[$table] ??= Schema::getColumnListing($table);
        $rows = array_map(fn ($row) => array_intersect_key($row, array_flip($this->columns[$table])), $rows);

        if ($returnId) {
            return DB::table($table)->insertGetId($rows[0]);
        }

        DB::table($table)->insert($rows);

        return null;
    }
}
