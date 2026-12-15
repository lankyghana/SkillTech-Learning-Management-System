<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\CourseLesson;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptAnswer;
use App\Models\QuizQuestion;
use App\Models\Restriction;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\User;
use App\Support\LessonFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The instructor access boundary (#78), checked over the whole inventory in
 * config/rbac.php `instructor_boundary`: instructors reach only courses they are currently
 * assigned to, and nothing they can reach carries student financial data.
 *
 * Refusal of every administrative endpoint is proved by RoleRefusalTest, which calls each
 * route in the matrix that instructors lack the permission for.
 */
class InstructorBoundaryTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    /** Key names that would carry student money or restriction data. */
    private const FINANCIAL_KEYS = '/payment|balance|amount|paid|installment|invoice|restriction|restricted_|access_locked|total_price|outstanding|overdue|paystack|gateway|(^|_)fee(s|_|$)/i';

    /** Values planted in the student's records. None may appear in any instructor response. */
    private const SENTINELS = ['4321.77', '9876.55', '5554.78', 'SENTINEL-PAYREF', 'SENTINEL-RESTRICTION', 'SENTINEL-OVERDUE'];

    private User $owner;

    private User $student;

    private Course $course;

    private Assignment $assignment;

    private Submission $submission;

    private string $material;

    private string $draftMaterial;

    private string $upload;

    private string $submissionFile;

    private string $module;

    private string $lesson;

    private string $quiz;

    private string $question;

    private string $assessedQuiz;

    private string $attempt;

    private string $assessedQuestion;

    private string $announcement;

    protected function setUp(): void
    {
        parent::setUp();

        // These tests send more requests than a rate limit window allows.
        $this->withoutMiddleware(ThrottleRequests::class);
        Storage::fake('local');
        Storage::fake('public');
        Setting::setValue('platform_currency', 'GHS');

        $this->owner = $this->makeUser('instructor');
        $this->student = $this->makeUser();
        $this->course = $this->makeCourse($this->owner);

        $this->upload = Str::uuid() . '.pdf';
        Storage::disk('local')->put("course-files/{$this->course->id}/{$this->upload}", 'course notes');
        Storage::disk('local')->put('uploads/older.pdf', 'older notes');

        $this->assignment = $this->makeAssignment($this->course, $this->owner, [
            'instructions' => 'Read /storage/uploads/older.pdf first.',
        ]);
        $this->submission = $this->makeSubmission($this->assignment, $this->student);

        Storage::disk('local')->put('submissions/work.pdf', 'student work');
        $this->submissionFile = (string) $this->submission->submissionFiles()->create([
            'storage_path' => 'submissions/work.pdf',
            'original_name' => 'work.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 12,
        ])->id;

        $this->material = $this->addMaterial($this->course, true, 1);
        $this->draftMaterial = $this->addMaterial($this->course, false, 2);

        $this->module = (string) $this->course->modules()->create(['title' => 'Week one', 'order_index' => 1])->id;
        $this->lesson = (string) CourseLesson::query()->create(['module_id' => $this->module, 'title' => 'Welcome', 'order_index' => 1])->id;

        $this->quiz = (string) Quiz::query()->create(['course_id' => $this->course->id, 'created_by' => $this->owner->id, 'title' => 'Week one quiz', 'total_marks' => 2])->id;
        $this->question = (string) QuizQuestion::query()->create(['quiz_id' => $this->quiz, 'type' => 'essay', 'prompt' => 'Explain.', 'marks' => 2])->id;

        // A separate quiz that a student has attempted, for the assessment routes (#73): attempts lock the first quiz's scoring.
        $this->assessedQuiz = (string) Quiz::query()->create(['course_id' => $this->course->id, 'created_by' => $this->owner->id, 'title' => 'Marked quiz', 'status' => 'published', 'total_marks' => 2])->id;
        $assessed = (string) QuizQuestion::query()->create(['quiz_id' => $this->assessedQuiz, 'type' => 'essay', 'prompt' => 'Explain.', 'marks' => 2])->id;
        $attempt = QuizAttempt::query()->create([
            'quiz_id' => $this->assessedQuiz, 'student_id' => $this->student->id, 'attempt_no' => 1,
            'started_at' => now()->subHour(), 'submitted_at' => now(), 'status' => QuizAttempt::STATUS_AWAITING_REVIEW,
        ]);
        QuizAttemptAnswer::query()->create(['attempt_id' => $attempt->id, 'question_id' => $assessed, 'answer_text' => 'An answer', 'saved_at' => now()]);
        $this->attempt = (string) $attempt->id;
        $this->assessedQuestion = $assessed;

        $this->announcement = (string) Announcement::query()->create([
            'title' => 'Welcome', 'content' => 'Hello class', 'audience' => 'course', 'course_id' => $this->course->id,
            'author_id' => $this->owner->id, 'status' => Announcement::DRAFT,
        ])->id;
    }

    public function test_the_inventory_lists_every_route_an_instructor_can_pass(): void
    {
        $permissions = config('rbac.permissions');
        $reachable = array_keys(array_filter(
            config('rbac.route_permissions'),
            fn (array $needed) => array_filter($needed, fn (string $name) => ! in_array('instructor', $permissions[$name], true)) === [],
        ));
        $reachable = array_merge($reachable, config('rbac.signed_routes'));

        $listed = array_keys($this->inventory());

        $this->assertEqualsCanonicalizing($reachable, $listed, 'config/rbac.php instructor_boundary is out of date.');

        $document = file_get_contents(base_path('../docs/INSTRUCTOR_BOUNDARY.md'));
        foreach ($listed as $route) {
            $this->assertStringContainsString("`{$route}`", $document, "[{$route}] is missing from the boundary review.");
        }
    }

    public static function unassignedStates(): array
    {
        return [
            'never assigned' => [null, null],
            'assignment ended' => [-30, -1],
            'assignment not started' => [1, null],
        ];
    }

    #[DataProvider('unassignedStates')]
    public function test_an_unassigned_instructor_is_refused_by_every_course_route(?int $startsIn, ?int $endsIn): void
    {
        $outsider = $this->makeUser('instructor');
        if ($startsIn !== null) {
            CourseInstructor::query()->create([
                'course_id' => $this->course->id,
                'instructor_id' => $outsider->id,
                'starts_on' => now()->addDays($startsIn)->toDateString(),
                'ends_on' => $endsIn === null ? null : now()->addDays($endsIn)->toDateString(),
            ]);
        }

        $probes = $this->probes();
        $this->assertEqualsCanonicalizing(
            array_keys(config('rbac.instructor_boundary.course_scoped')),
            array_keys($probes),
            'Every course-scoped route needs a refusal probe.',
        );

        $before = $this->records();

        foreach ($probes as $route => $probe) {
            $response = $this->send($outsider, $probe);

            if ($probe['listing'] ?? false) {
                $response->assertOk();
                $body = $response->getContent();
                foreach ([$this->course->id, $this->assignment->id, $this->submission->id] as $id) {
                    $this->assertStringNotContainsString((string) $id, $body, "[{$route}] listed another course's record.");
                }
            } else {
                $this->assertSame(403, $response->getStatusCode(), "[{$route}] did not refuse an unassigned instructor.");
            }
        }

        $this->assertSame($before, $this->records(), 'A refused request changed data or files.');
    }

    /** The control for the test above: the same requests work once the instructor is assigned. */
    public function test_the_same_requests_succeed_for_the_assigned_instructor(): void
    {
        foreach ($this->probes() as $route => $probe) {
            $status = $this->send($this->owner, $probe)->getStatusCode();

            $this->assertContains($status, $probe['allowed'] ?? [200, 201, 204], "[{$route}] answered {$status} to the assigned instructor.");
        }
    }

    public function test_a_record_of_another_course_cannot_be_reached_through_an_assigned_course(): void
    {
        $outsider = $this->makeUser('instructor');
        $own = $this->makeCourse($outsider);
        $before = $this->records();

        $base = "/api/courses/{$own->id}/materials/{$this->material}";
        $this->withBearer($outsider)->putJson($base, ['title' => 'Taken'])->assertNotFound();
        $this->withBearer($outsider)->post("{$base}/file", ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertNotFound();
        $this->withBearer($outsider)->deleteJson($base)->assertNotFound();
        $this->withBearer($outsider)->putJson("/api/courses/{$own->id}/materials/order", ['ids' => [$this->material]])->assertUnprocessable();
        $this->withBearer($outsider)->getJson("/api/course-files/{$own->id}/{$this->upload}")->assertNotFound();
        $this->withBearer($outsider)->getJson("/api/course-files/{$own->id}/legacy/uploads/older.pdf")->assertNotFound();

        $this->withBearer($outsider)->putJson("/api/courses/{$own->id}/modules/{$this->module}", ['title' => 'Taken'])->assertNotFound();
        $this->withBearer($outsider)->deleteJson("/api/courses/{$own->id}/modules/{$this->module}")->assertNotFound();
        $this->withBearer($outsider)->postJson("/api/courses/{$own->id}/modules/{$this->module}/lessons", ['title' => 'Taken'])->assertNotFound();
        $this->withBearer($outsider)->putJson("/api/courses/{$own->id}/lessons/{$this->lesson}", ['title' => 'Taken'])->assertNotFound();
        $this->withBearer($outsider)->deleteJson("/api/courses/{$own->id}/lessons/{$this->lesson}")->assertNotFound();

        foreach (['resources', 'course_modules', 'course_lessons'] as $table) {
            $this->assertSame($before[$table], $this->records()[$table]);
        }
    }

    public function test_lesson_text_cannot_borrow_a_file_from_another_course(): void
    {
        $outsider = $this->makeUser('instructor');
        $own = $this->makeCourse($outsider);
        $module = (string) $own->modules()->create(['title' => 'Mine', 'order_index' => 1])->id;
        $lessons = "/api/courses/{$own->id}/modules/{$module}/lessons";
        $borrowed = 'See /storage/uploads/older.pdf';

        $this->withBearer($outsider)->postJson($lessons, ['title' => 'Borrowed', 'content' => $borrowed])
            ->assertUnprocessable()->assertJsonValidationErrors('content');

        $this->withBearer($outsider)->postJson($lessons, ['title' => 'Plain'])->assertCreated();
        $lesson = CourseLesson::query()->where('module_id', $module)->firstOrFail();
        $this->withBearer($outsider)->putJson("/api/courses/{$own->id}/lessons/{$lesson->id}", ['content' => $borrowed])
            ->assertUnprocessable()->assertJsonValidationErrors('content');

        $this->assertNull($lesson->refresh()->content);
        $this->withBearer($outsider)->getJson("/api/course-files/{$own->id}/legacy/uploads/older.pdf")->assertNotFound();

        // The course the file belongs to may still use it.
        $this->withBearer($this->owner)->putJson("/api/courses/{$this->course->id}/lessons/{$this->lesson}", ['content' => $borrowed])
            ->assertOk();
    }

    public function test_lesson_content_of_another_course_is_withheld(): void
    {
        $module = (string) Str::uuid();
        DB::table('course_modules')->insert(['id' => $module, 'course_id' => $this->course->id, 'title' => 'M', 'order_index' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('course_lessons')->insert(['id' => (string) Str::uuid(), 'module_id' => $module, 'title' => 'L', 'content' => 'PAID LESSON BODY', 'order_index' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $url = "/api/courses/{$this->course->id}/curriculum";

        $this->withBearer($this->makeUser('instructor'))->getJson($url)->assertOk()->assertDontSee('PAID LESSON BODY');
        $this->withBearer($this->owner)->getJson($url)->assertOk()->assertSee('PAID LESSON BODY');
    }

    public function test_no_instructor_reachable_response_contains_student_financial_data(): void
    {
        $this->plantFinancialRecords();
        $message = $this->notify($this->owner, 'admin.message', 'Timetable change');
        $second = $this->notify($this->owner, 'admin.message', 'Room change');
        // Student-only types are never shown to an instructor, even if a row is addressed to one.
        $stray = $this->notify($this->owner, 'payment.overdue', 'SENTINEL-OVERDUE');

        $calls = $this->probes() + $this->ownAccountCalls($message, $second);
        $this->assertEqualsCanonicalizing(array_keys($this->inventory()), array_keys($calls), 'Every route needs a response check.');

        foreach ($calls as $route => $call) {
            $response = $this->send($this->owner, $call);

            // File downloads carry the file itself, which is a course file or a student's work.
            if ($response->baseResponse instanceof BinaryFileResponse) {
                continue;
            }

            $body = (string) $response->getContent();
            foreach (self::SENTINELS as $sentinel) {
                $this->assertStringNotContainsString($sentinel, $body, "[{$route}] leaked {$sentinel}.");
            }
            $this->assertSame([], $this->financialKeys(json_decode($body, true)), "[{$route}] returned a financial field.");
        }

        $this->withBearer($this->owner)->postJson("/api/notifications/{$stray}/read")->assertNotFound();
    }

    public function test_a_course_an_instructor_creates_is_an_unpriced_draft(): void
    {
        $instructor = $this->makeUser('instructor');

        $this->withBearer($instructor)->postJson('/api/courses', [
            'title' => 'My new course', 'description' => 'About it', 'start_date' => now()->addWeek()->toIso8601String(),
            'price' => 500, 'price_minor' => 50000, 'currency' => 'USD', 'status' => 'published', 'published' => true,
        ])->assertCreated()->assertJsonPath('status', 'draft')->assertJsonPath('published', false);

        $course = Course::query()->where('title', 'My new course')->firstOrFail();
        $this->assertSame([false, 'draft', null, 0.0], [$course->published, $course->status, $course->price_minor, (float) $course->price]);
        $this->assertNotSame('USD', $course->currency);
        $this->assertDatabaseMissing('security_audit_logs', ['event' => 'course.published', 'entity_id' => $course->id]);
    }

    public function test_an_instructor_cannot_take_an_assignment_out_of_its_course(): void
    {
        $url = "/api/assignments/{$this->assignment->id}";

        $this->withBearer($this->owner)->putJson($url, ['course_id' => null])
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        // Nor carry its submitted work into another course they teach.
        $other = $this->makeCourse($this->owner);
        $this->withBearer($this->owner)->putJson($url, ['course_id' => (string) $other->id, 'instructions' => 'Moved'])
            ->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_HAS_SUBMISSIONS');

        $this->assertDatabaseHas('assignments', ['id' => $this->assignment->id, 'course_id' => $this->course->id]);

        // Sending the same course back, and moving an assignment nobody has answered, still work.
        $this->withBearer($this->owner)->putJson($url, ['course_id' => (string) $this->course->id, 'title' => 'Renamed'])->assertOk();
        $unanswered = $this->makeAssignment($this->course, $this->owner);
        $this->withBearer($this->owner)->putJson("/api/assignments/{$unanswered->id}", ['course_id' => (string) $other->id])->assertOk();
    }

    public function test_student_work_without_a_course_is_closed_to_instructors(): void
    {
        $this->assignment->update(['course_id' => null]);
        $id = $this->assignment->id;

        $this->withBearer($this->owner)->getJson("/api/assignments/{$id}/submissions")->assertForbidden();
        $this->withBearer($this->owner)->postJson("/api/submissions/{$this->submission->id}/grade", ['score' => 1])->assertForbidden();
        $this->withBearer($this->owner)->getJson("/api/submission-files/{$this->submissionFile}/download")->assertForbidden();
        $this->withBearer($this->owner)->putJson("/api/assignments/{$id}", ['course_id' => (string) $this->course->id])->assertStatus(409);

        $this->withBearer($this->makeUser('admin'))->getJson("/api/assignments/{$id}/submissions")->assertOk();
    }

    public function test_a_material_link_cannot_reach_files_outside_the_course(): void
    {
        $outsider = $this->makeUser('instructor');
        $own = $this->makeCourse($outsider);
        $url = "/api/courses/{$own->id}/materials";
        $host = rtrim((string) config('app.url'), '/');
        Storage::disk('local')->put('certificates/one.pdf', 'certificate');
        $count = DB::table('resources')->count();

        foreach ([
            "{$host}/storage/uploads/older.pdf",
            'https://elsewhere.example/storage/uploads/older.pdf',
            "{$host}/storage/submissions/work.pdf",
            "{$host}/storage/certificates/one.pdf",
            "{$host}/storage/course-files/{$this->course->id}/{$this->upload}",
            $host . LessonFiles::reference((string) $this->course->id, $this->upload),
        ] as $link) {
            $this->withBearer($outsider)->postJson($url, ['title' => 'Borrowed', 'url' => $link])
                ->assertUnprocessable()->assertJsonValidationErrors('url');
        }

        $this->assertSame($count, DB::table('resources')->count());

        // Links to other sites and to this course's own files are still accepted.
        $name = Str::uuid() . '.pdf';
        Storage::disk('local')->put("course-files/{$own->id}/{$name}", 'own notes');
        foreach (['https://example.com/reading', $host . LessonFiles::reference((string) $own->id, $name)] as $link) {
            $this->withBearer($outsider)->postJson($url, ['title' => 'Fine', 'url' => $link])->assertCreated();
        }
    }

    /**
     * One request per course-scoped route, aimed at this test's course. Deletions come last so
     * that the assigned instructor can run them in order.
     *
     * @return array<string, array<string, mixed>>
     */
    private function probes(): array
    {
        $course = (string) $this->course->id;
        $materials = "/api/courses/{$course}/materials";
        $modules = "/api/courses/{$course}/modules";
        $assignment = "/api/assignments/{$this->assignment->id}";
        $quiz = "/api/quizzes/{$this->quiz}";
        $get = fn (string $url, array $extra = []) => ['method' => 'GET', 'url' => $url] + $extra;
        $call = fn (string $method, string $url, array $data = [], array $extra = []) => compact('method', 'url', 'data') + $extra;

        return [
            'GET api/instructor/dashboard' => $get('/api/instructor/dashboard', ['listing' => true]),
            'GET api/instructor/courses' => $get('/api/instructor/courses', ['listing' => true]),
            'GET api/instructor/courses/{id}' => $get("/api/instructor/courses/{$course}"),
            'GET api/instructor/courses/{id}/students' => $get("/api/instructor/courses/{$course}/students"),
            'PUT api/courses/{id}' => $call('PUT', "/api/courses/{$course}", ['title' => 'Retitled']),
            'POST api/uploads' => $call('POST', '/api/uploads', ['course_id' => $course, 'file' => $this->pdf()]),
            'GET api/courses/{courseId}/materials' => $get($materials),
            'POST api/courses/{courseId}/materials' => $call('POST', $materials, ['title' => 'New', 'url' => 'https://example.com/a']),
            'GET api/courses/{courseId}/resources' => $get("/api/courses/{$course}/resources"),
            'GET api/courses/{courseId}/modules' => $get($modules),
            // Reordering comes before adding, while the order still lists every item.
            'PUT api/courses/{courseId}/modules/order' => $call('PUT', "{$modules}/order", ['ids' => [$this->module]]),
            'PUT api/courses/{courseId}/modules/{moduleId}/lessons/order' => $call('PUT', "{$modules}/{$this->module}/lessons/order", ['ids' => [$this->lesson]]),
            'POST api/courses/{courseId}/modules' => $call('POST', $modules, ['title' => 'Week two']),
            'PUT api/courses/{courseId}/modules/{moduleId}' => $call('PUT', "{$modules}/{$this->module}", ['title' => 'Renamed week']),
            'POST api/courses/{courseId}/modules/{moduleId}/lessons' => $call('POST', "{$modules}/{$this->module}/lessons", ['title' => 'Another lesson']),
            'PUT api/courses/{courseId}/lessons/{lessonId}' => $call('PUT', "/api/courses/{$course}/lessons/{$this->lesson}", ['title' => 'Renamed lesson']),
            // Announcements (#75): publish comes after the edit, and the withdrawal and archive follow it.
            'GET api/courses/{courseId}/announcements' => $get("/api/courses/{$course}/announcements"),
            'POST api/courses/{courseId}/announcements' => $call('POST', "/api/courses/{$course}/announcements", ['title' => 'Notice', 'content' => 'Class moved']),
            'PUT api/announcements/{id}' => $call('PUT', "/api/announcements/{$this->announcement}", ['content' => 'Hello again, class']),
            'POST api/announcements/{id}/publish' => $call('POST', "/api/announcements/{$this->announcement}/publish"),
            'POST api/announcements/{id}/unpublish' => $call('POST', "/api/announcements/{$this->announcement}/unpublish"),
            'POST api/announcements/{id}/archive' => $call('POST', "/api/announcements/{$this->announcement}/archive"),
            'GET api/assignments' => $get("/api/assignments?course_id={$course}", ['listing' => true]),
            'POST api/assignments' => $call('POST', '/api/assignments', ['title' => 'Another', 'course_id' => $course]),
            'GET api/assignments/{id}' => $get($assignment),
            'PUT api/assignments/{id}' => $call('PUT', $assignment, ['title' => 'Edited']),
            'GET api/assignments/{id}/submissions' => $get("{$assignment}/submissions"),
            'POST api/submissions/{id}/grade' => $call('POST', "/api/submissions/{$this->submission->id}/grade", ['score' => 70]),
            // After grading, so there is a grade to release. Closing and archiving come last: they end the assignment's life.
            'GET api/assignments/{id}/missing' => $get("{$assignment}/missing"),
            'POST api/assignments/{id}/publish' => $call('POST', "{$assignment}/publish"),
            'POST api/submissions/{id}/grade/release' => $call('POST', "/api/submissions/{$this->submission->id}/grade/release"),
            'POST api/assignments/{id}/grades/release' => $call('POST', "{$assignment}/grades/release"),
            'POST api/assignments/{id}/close' => $call('POST', "{$assignment}/close"),
            'POST api/assignments/{id}/archive' => $call('POST', "{$assignment}/archive"),
            'GET api/resources/{resourceId}/download' => $get("/api/resources/{$this->material}/download"),
            'GET api/course-files/{courseId}/legacy/{path}' => $get("/api/course-files/{$course}/legacy/uploads/older.pdf"),
            'GET api/course-files/{courseId}/{name}' => $get("/api/course-files/{$course}/{$this->upload}"),
            'GET api/submission-files/{fileId}/download' => $get("/api/submission-files/{$this->submissionFile}/download"),
            'PUT api/courses/{courseId}/materials/order' => $call('PUT', "{$materials}/order", ['ids' => [$this->draftMaterial, $this->material]], ['allowed' => [200, 422]]),
            'PUT api/courses/{courseId}/materials/{materialId}' => $call('PUT', "{$materials}/{$this->draftMaterial}", ['title' => 'Renamed']),
            'POST api/courses/{courseId}/materials/{materialId}/file' => $call('POST', "{$materials}/{$this->material}/file", ['file' => $this->pdf()]),
            'DELETE api/courses/{courseId}/materials/{materialId}' => $call('DELETE', "{$materials}/{$this->draftMaterial}"),
            'DELETE api/courses/{courseId}/lessons/{lessonId}' => $call('DELETE', "/api/courses/{$course}/lessons/{$this->lesson}"),
            'DELETE api/courses/{courseId}/modules/{moduleId}' => $call('DELETE', "{$modules}/{$this->module}"),
            // Quizzes (#72), in the order that keeps each call valid for the assigned instructor.
            'GET api/courses/{courseId}/quizzes' => $get("/api/courses/{$course}/quizzes"),
            'POST api/courses/{courseId}/quizzes' => $call('POST', "/api/courses/{$course}/quizzes", ['title' => 'Another quiz']),
            'GET api/quizzes/{id}' => $get($quiz),
            'PUT api/quizzes/{id}/questions/order' => $call('PUT', "{$quiz}/questions/order", ['ids' => [$this->question]]),
            'POST api/quizzes/{id}/questions' => $call('POST', "{$quiz}/questions", ['type' => 'essay', 'prompt' => 'Another', 'marks' => 1]),
            'PUT api/quizzes/{id}/questions/{questionId}' => $call('PUT', "{$quiz}/questions/{$this->question}", ['prompt' => 'Reworded', 'marks' => 2]),
            'PUT api/quizzes/{id}' => $call('PUT', $quiz, ['title' => 'Renamed quiz']),
            'POST api/quizzes/{id}/publish' => $call('POST', "{$quiz}/publish"),
            'POST api/quizzes/{id}/unpublish' => $call('POST', "{$quiz}/unpublish"),
            'DELETE api/quizzes/{id}/questions/{questionId}' => $call('DELETE', "{$quiz}/questions/{$this->question}"),
            'DELETE api/quizzes/{id}' => $call('DELETE', $quiz),
            // Assessment (#73): marking comes before the release.
            'GET api/quizzes/{id}/attempts' => $get("/api/quizzes/{$this->assessedQuiz}/attempts"),
            'GET api/quiz-attempts/{id}' => $get("/api/quiz-attempts/{$this->attempt}"),
            'POST api/quiz-attempts/{id}/marks' => $call('POST', "/api/quiz-attempts/{$this->attempt}/marks", ['marks' => [['question_id' => $this->assessedQuestion, 'marks_awarded' => 1, 'feedback' => 'Fair']]]),
            'POST api/quizzes/{id}/results/release' => $call('POST', "/api/quizzes/{$this->assessedQuiz}/results/release"),
            // The assigned instructor is stopped only by the rule that keeps submitted work.
            'DELETE api/assignments/{id}' => $call('DELETE', $assignment, [], ['allowed' => [409]]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function ownAccountCalls(string $notification, string $second): array
    {
        $call = fn (string $method, string $url, array $data = []) => compact('method', 'url', 'data');

        return [
            'GET api/user' => $call('GET', '/api/user'),
            'POST api/user/profile' => $call('POST', '/api/user/profile', ['bio' => 'Teaches']),
            // Refused for a wrong current password, so the loop above changes nothing; PasswordChangeTest does the rest.
            'POST api/user/password' => $call('POST', '/api/user/password', ['current_password' => 'not-the-password', 'password' => 'Another-Pass-9', 'password_confirmation' => 'Another-Pass-9']),
            'GET api/notifications' => $call('GET', '/api/notifications'),
            'GET api/notifications/unread-count' => $call('GET', '/api/notifications/unread-count'),
            'POST api/notifications/{id}/read' => $call('POST', "/api/notifications/{$notification}/read"),
            'POST api/notifications/read-all' => $call('POST', '/api/notifications/read-all'),
            'DELETE api/notifications/{id}' => $call('DELETE', "/api/notifications/{$second}"),
            'POST api/courses' => $call('POST', '/api/courses', [
                'title' => 'Draft ' . Str::random(8), 'description' => 'd', 'start_date' => now()->addWeek()->toIso8601String(),
            ]),
            'POST api/logout' => $call('POST', '/api/logout'),
        ];
    }

    /** @return array<string, string> route => the check that scopes it */
    private function inventory(): array
    {
        return array_merge(config('rbac.instructor_boundary.course_scoped'), config('rbac.instructor_boundary.own_account'));
    }

    private function send(User $user, array $probe): TestResponse
    {
        return $this->withBearer($user)->json($probe['method'], $probe['url'], $probe['data'] ?? []);
    }

    /** Everything a refused request must leave untouched. */
    private function records(): array
    {
        $records = [];
        foreach (['courses', 'assignments', 'submissions', 'submission_files', 'grades', 'resources', 'course_instructors', 'course_modules', 'course_lessons', 'quizzes', 'quiz_questions', 'quiz_question_options', 'quiz_attempts', 'quiz_attempt_answers', 'announcements'] as $table) {
            $records[$table] = json_encode(DB::table($table)->orderBy('id')->get());
        }
        $records['files'] = [Storage::disk('local')->allFiles(), Storage::disk('public')->allFiles()];

        return $records;
    }

    /** @return list<string> */
    private function financialKeys(mixed $value): array
    {
        $found = [];

        if (is_array($value)) {
            foreach ($value as $key => $child) {
                if (is_string($key) && preg_match(self::FINANCIAL_KEYS, $key)) {
                    $found[] = $key;
                }
                $found = array_merge($found, $this->financialKeys($child));
            }
        }

        return $found;
    }

    private function plantFinancialRecords(): void
    {
        $enrollment = $this->makeEnrollment($this->student, $this->course, [
            'payment_status' => 'partial', 'total_price' => 9876.55, 'amount_paid' => 5554.78,
            'balance_due' => 4321.77, 'access_locked' => true,
        ]);
        $this->makePayment($this->student, $this->course, [
            'amount' => 5554.78, 'amount_minor' => 555478, 'status' => 'success',
            'reference' => 'SENTINEL-PAYREF', 'paystack_reference' => 'SENTINEL-PAYREF',
        ]);
        Restriction::query()->create([
            'user_id' => $this->student->id, 'scope' => Restriction::SCOPE_ENROLLMENT, 'enrollment_id' => $enrollment,
            'reason' => Restriction::REASON_MANUAL, 'note' => 'SENTINEL-RESTRICTION',
            'release_condition' => Restriction::RELEASE_ADMIN_ONLY, 'restricted_at' => now(),
        ]);
    }

    private function notify(User $user, string $type, string $title): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id, 'type' => $type, 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
            'data' => json_encode(['title' => $title]), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function addMaterial(Course $course, bool $published, int $position): string
    {
        $id = (string) Str::uuid();
        $path = "course-files/{$course->id}/" . Str::uuid() . '.pdf';
        Storage::disk('local')->put($path, 'material');
        DB::table('resources')->insert([
            'id' => $id, 'course_id' => $course->id, 'title' => 'Material', 'type' => 'file', 'storage_path' => $path,
            'published' => $published, 'position' => $position, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('notes.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }
}
