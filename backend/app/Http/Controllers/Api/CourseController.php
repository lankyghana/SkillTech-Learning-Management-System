<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseInstructor;
use App\Support\Admin\Refused;
use App\Support\AdminRefusals;
use App\Support\AuditTrail;
use App\Support\CourseFields;
use App\Support\CourseTeachers;
use App\Support\Currency;
use App\Support\Payments\CourseLock;
use App\Support\RichText;
use App\Support\UploadRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CourseController extends Controller
{
    public function index(Request $request)
    {
        $query = Course::with('instructor:id,name,email');

        // Public and non-admin users should only ever see published courses.
        $user = $request->user();
        $isAdmin = $user && method_exists($user, 'isAdmin') && $user->isAdmin();
        if (! $isAdmin) {
            $query->published();
        }

        if ($request->boolean('enrollable')) {
            $query->published();
        }

        // Administrators also see who is assigned to teach each course now, with the period (#37).
        if ($isAdmin) {
            $query->with('currentInstructors:id,name,full_name,email,avatar_url');
        }

        if ($isAdmin && $request->has('status')) {
            $query->where('status', $request->status);
        }

        // Courses this instructor teaches now (#66), not the ones they happened to create.
        if ($request->filled('instructor_id')) {
            $query->whereIn('id', CourseInstructor::query()->select('course_id')
                ->where('instructor_id', $request->integer('instructor_id'))->current());
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->query('search'));
            if ($term !== '') {
                $query->where(function ($q) use ($term) {
                    $q->where('title', 'like', '%' . $term . '%')
                        ->orWhere('short_description', 'like', '%' . $term . '%');
                });
            }
        }

        if ($request->filled('ids')) {
            $ids = $request->query('ids');
            if (is_array($ids)) {
                $query->whereIn('id', $ids);
            } else {
                $parts = array_filter(array_map('trim', explode(',', (string) $ids)));
                if (! empty($parts)) {
                    $query->whereIn('id', $parts);
                }
            }
        }

        $pageSize = (int) ($request->query('pageSize') ?? $request->query('per_page') ?? 0);
        if ($pageSize > 0) {
            $pageSize = max(1, min($pageSize, 100));

            return $this->listed($request, response()->json($query->latest()->paginate($pageSize)));
        }

        return $this->listed($request, response()->json($query->latest()->get()));
    }

    /**
     * The published catalogue is the same for every visitor, so a browser may keep it for a few seconds:
     * coming back to the home page or the catalogue then costs no request. A signed-in caller can see more
     * (an administrator sees drafts), so a request with credentials is never shared, and the answer says
     * it varies by them.
     */
    private function listed(Request $request, JsonResponse $response): JsonResponse
    {
        $response->headers->set('Vary', 'Authorization');
        if (! $request->headers->has('Authorization')) {
            $response->headers->set('Cache-Control', 'public, max-age=20, stale-while-revalidate=60');
        }

        return $response;
    }

    /**
     * Admin-only: list all courses (including draft/archived).
     */
    public function adminIndex(Request $request)
    {
        if (! $request->user() || ! $request->user()->isAdmin()) {
            throw new AuthorizationException;
        }

        return $this->index($request);
    }

    /**
     * An empty editor still sends "<p></p>", which is not empty to the `required` rule. The check is on
     * the text a student would see, so a description of only tags or only spaces is refused.
     */
    private function descriptionNotBlank(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && RichText::isBlank($value)) {
                $fail('The description field is required.');
            }
        };
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Course::class);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => ['required', 'string', 'max:12000', $this->descriptionNotBlank()],
            'short_description' => 'nullable|string',
            'price' => 'nullable|numeric|min:0',
            'price_minor' => 'nullable|integer|min:0',
            'is_free' => 'nullable|boolean',
            'currency' => 'nullable|string|size:3',
            'duration_weeks' => 'nullable|integer|min:1',
            'status' => 'nullable|in:draft,published,archived',
            'published' => 'nullable|boolean',
            'start_date' => 'required|date|after:now',
            'end_date' => 'nullable|date|after:start_date',
            'max_students' => 'nullable|integer|min:1',
            'thumbnail_path' => 'nullable|string',
        ]);

        $this->assertPublicationAgrees($validated);

        $validated['start_date'] = Carbon::parse((string) $validated['start_date'])->utc();
        if (! empty($validated['end_date'])) {
            $validated['end_date'] = Carbon::parse((string) $validated['end_date'])->utc();
        }

        // Pricing and publication are administrator decisions (#67, #78): a course an instructor
        // creates is an unpublished draft with no price, whatever the request says.
        if (! $request->user()->isAdmin()) {
            unset($validated['price'], $validated['price_minor'], $validated['is_free'], $validated['currency'], $validated['status'], $validated['published']);
        }

        $this->applyFreeTag($validated, null);
        $validated['is_free'] = (bool) ($validated['is_free'] ?? false);

        $defaultCurrency = Currency::platform();
        $currency = Currency::normalize((string) ($validated['currency'] ?? $defaultCurrency)) ?: $defaultCurrency;

        $priceMinor = array_key_exists('price_minor', $validated) ? $validated['price_minor'] : null;
        if ($priceMinor === null && array_key_exists('price', $validated)) {
            // Legacy major-unit pricing support (for backward compatibility).
            $priceMinor = (int) round(((float) $validated['price']) * 100);
        }

        $published = (bool) ($validated['published'] ?? false);

        // Keep legacy status in sync.
        $status = $published ? 'published' : 'draft';
        if (array_key_exists('status', $validated)) {
            $status = (string) $validated['status'];
            $published = ($status === 'published');
        }

        $thumbnailPath = $this->storeThumbnail($request) ?? $validated['thumbnail_path'] ?? null;

        // Created and recorded together: a course is never kept without its audit record.
        $course = DB::transaction(function () use ($request, $validated, $currency, $priceMinor, $published, $status, $thumbnailPath) {
            $course = Course::create([
                'id' => Str::uuid(),
                'instructor_id' => $request->user()->id,
                ...$validated,
                'currency' => $currency,
                'price_minor' => $priceMinor,
                'price' => (array_key_exists('price', $validated) && $validated['price'] !== null)
                    ? $validated['price']
                    : ($priceMinor !== null ? ((float) $priceMinor) / 100 : 0),
                'published' => $published,
                'status' => $status,
                'thumbnail_path' => $thumbnailPath,
            ]);

            AuditTrail::log('course.created', $request->user(), 'course', $course->id, after: $this->courseSnapshot($course));
            if ($course->published) {
                $this->recordPublication($request, $course, null);
            }

            return $course;
        });

        return response()->json($course->load('instructor'), 201);
    }

    public function show(Request $request, string $slugOrId)
    {
        $course = Course::with(['instructor:id,name,email,avatar_url,bio'])
            ->where('slug', $slugOrId)
            ->orWhere('id', $slugOrId)
            ->firstOrFail();

        $user = $request->user();
        $isAdmin = $user && method_exists($user, 'isAdmin') && $user->isAdmin();
        if (! $isAdmin && ! $course->published) {
            // Hide unpublished courses from non-admins.
            abort(404);
        }

        // If accessed by UUID and course has a slug, redirect to canonical slug URL
        if (preg_match('/^[0-9a-fA-F-]{36}$/', $slugOrId) && $course->slug && $course->slug !== $slugOrId) {
            return redirect()->to('/api/courses/' . $course->slug, 301);
        }

        // Who teaches it now, as they describe themselves (#77).
        $course->setAttribute('instructors', CourseTeachers::for($course));

        return response()->json($course);
    }

    /**
     * Admin-only: access a course regardless of status.
     */
    public function adminShow(Request $request, string $id)
    {
        if (! $request->user() || ! $request->user()->isAdmin()) {
            throw new AuthorizationException;
        }

        $course = Course::with(['instructor:id,name,email,avatar_url,bio'])
            ->findOrFail($id);

        return response()->json($course);
    }

    public function update(Request $request, string $id)
    {
        $course = Course::findOrFail($id);
        Gate::authorize('update', $course);

        // An assigned instructor edits the teaching content only, on drafts too (they prepare
        // them). Price, currency, schedule and publication are refused outright (#67).
        if (! $request->user()->isAdmin()) {
            $refused = CourseFields::adminOnlyIn($request->all());

            if ($refused !== []) {
                // An administrative change attempted on a route instructors may otherwise use.
                AdminRefusals::record($request, $request->user(), AdminRefusals::ADMIN_ONLY_FIELDS, ['fields' => $refused]);

                return response()->json([
                    'message' => 'Only an administrator can change ' . implode(', ', $refused) . '.',
                    'code' => 'ADMIN_ONLY_FIELDS',
                    'fields' => $refused,
                ], 403);
            }
        }

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => ['sometimes', 'string', 'max:12000', $this->descriptionNotBlank()],
            'short_description' => 'nullable|string',
            'price' => 'sometimes|numeric|min:0',
            'price_minor' => 'nullable|integer|min:0',
            'is_free' => 'sometimes|boolean',
            'duration_weeks' => 'nullable|integer|min:1',
            'status' => 'sometimes|in:draft,published,archived',
            'published' => 'nullable|boolean',
            'start_date' => $request->user()->isAdmin() ? 'sometimes|date' : 'sometimes|date|after:now',
            'end_date' => 'nullable|date|after:start_date',
            'thumbnail_url' => 'nullable|string',
            'thumbnail_path' => 'nullable|string',
            'currency' => 'nullable|string|size:3',
        ]);

        if ($request->user()->isAdmin()) {
            $this->assertPublicationAgrees($validated);
        }

        if (array_key_exists('start_date', $validated) && $validated['start_date'] !== null) {
            // Do not allow changing start_date after the course has started, unless the user is an admin.
            if (! $request->user()->isAdmin() && $course->start_date && $course->start_date->lte(now())) {
                return response()->json([
                    'message' => 'Course start date can no longer be modified after the course has started.',
                ], 422);
            }

            $validated['start_date'] = Carbon::parse((string) $validated['start_date'])->utc();
        }

        if (array_key_exists('end_date', $validated) && $validated['end_date'] !== null) {
            $validated['end_date'] = Carbon::parse((string) $validated['end_date'])->utc();
        }

        if (array_key_exists('currency', $validated)) {
            $normalized = Currency::normalize((string) ($validated['currency'] ?? ''));
            if ($normalized) {
                $validated['currency'] = $normalized;
            } else {
                unset($validated['currency']);
            }
        }

        $uploadedThumbnail = $this->storeThumbnail($request);
        if ($uploadedThumbnail !== null) {
            $validated['thumbnail_path'] = $uploadedThumbnail;
            $validated['thumbnail_url'] = $uploadedThumbnail;
        }

        if (! $request->user()->isAdmin()) {
            // Non-admins should not be able to hide courses.
            unset($validated['status'], $validated['published']);
        }

        // Keep status/published consistent for admins.
        if ($request->user()->isAdmin()) {
            // The status says more than the flag (a course is archived, not only unpublished), so
            // where both are given, which must agree, the status is kept.
            if (array_key_exists('status', $validated)) {
                $validated['published'] = ((string) $validated['status']) === 'published';
            } elseif (array_key_exists('published', $validated)) {
                $validated['published'] = (bool) $validated['published'];
                $validated['status'] = $validated['published'] ? 'published' : 'draft';
            }
        }

        $this->applyFreeTag($validated, $course);

        if (array_key_exists('price_minor', $validated)) {
            // Prefer minor-unit pricing when provided.
            if ($validated['price_minor'] !== null) {
                $validated['price'] = ((float) $validated['price_minor']) / 100;
            }
        } elseif (array_key_exists('price', $validated)) {
            $validated['price_minor'] = (int) round(((float) $validated['price']) * 100);
        }

        DB::transaction(function () use ($course, $validated, $request) {
            // Row lock first, so the check below and the change cannot be separated by another change to this course.
            // Exclusive: it also waits for every payment, enrolment and settlement that has this course
            // locked shared, and keeps new ones out until this commits. This transaction takes no other
            // lock, so it cannot be one end of a cycle. See CourseLock.
            $course = CourseLock::exclusive($course->id);
            $this->assertCurrencyMayChange($course, $validated);

            $before = $this->courseSnapshot($course);
            $course->update($validated);
            $after = $this->courseSnapshot($course);

            $changed = array_keys(array_diff_assoc(array_map('json_encode', $after), array_map('json_encode', $before)));
            // Long text is recorded as "changed", never copied into the log.
            $textChanged = array_values(array_filter(['description', 'short_description'], fn (string $field) => $course->wasChanged($field)));

            if ($changed !== [] || $textChanged !== []) {
                AuditTrail::log(
                    'course.updated',
                    $request->user(),
                    'course',
                    $course->id,
                    before: array_intersect_key($before, array_flip($changed)),
                    after: array_intersect_key($after, array_flip($changed)),
                    context: ['fields' => array_merge($changed, $textChanged)],
                );
            }

            if ((bool) $before['published'] !== (bool) $after['published']) {
                $this->recordPublication($request, $course, $before);
            }
        });

        return response()->json($course->fresh('instructor'));
    }

    /**
     * `status` and `published` describe the same thing (published means status is "published").
     * A request that gives both and disagrees is refused, rather than letting one quietly win (#35).
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertPublicationAgrees(array $validated): void
    {
        if (($validated['published'] ?? null) === null || ! array_key_exists('status', $validated)) {
            return;
        }

        if ((bool) $validated['published'] !== ((string) $validated['status'] === 'published')) {
            throw ValidationException::withMessages([
                'status' => 'The status "' . $validated['status'] . '" contradicts published = ' . ((bool) $validated['published'] ? 'true' : 'false') . '. Send one of them.',
            ]);
        }
    }

    /**
     * A course's currency is fixed once anyone has paid or enrolled. What an enrolment has paid is
     * counted in the course's currency only (see PaidAmount), so changing it would make every
     * earlier payment stop counting. Setting the currency it already has is not a change.
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertCurrencyMayChange(Course $course, array $validated): void
    {
        if (! array_key_exists('currency', $validated) || $validated['currency'] === Currency::forCourse($course->currency)) {
            return;
        }

        $records = [
            'enrollments' => DB::table('enrollments')->where('course_id', $course->id)->count(),
            'payments' => DB::table('payments')->where('course_id', $course->id)->count(),
        ];

        if (array_sum($records) > 0) {
            throw new Refused(
                409,
                'COURSE_CURRENCY_LOCKED',
                'This course already has enrolments or payments, so its currency cannot be changed. Create a new course in the other currency instead.',
                ['currency' => Currency::forCourse($course->currency), 'records' => $records],
            );
        }
    }

    public function destroy(Request $request, string $id)
    {
        Gate::authorize('delete', Course::findOrFail($id));

        return DB::transaction(function () use ($id, $request) {
            $course = Course::query()->lockForUpdate()->findOrFail($id);

            // Deleting a course cascades to these tables, so any such record blocks it.
            $records = [
                'announcements' => DB::table('announcements')->where('course_id', $course->id)->count(),
                'messages' => DB::table('messages')->where('course_id', $course->id)->count(),
                'enrollments' => DB::table('enrollments')->where('course_id', $course->id)->count(),
                'payments' => DB::table('payments')->where('course_id', $course->id)->count(),
                'certificates' => DB::table('certificates')->where('course_id', $course->id)->count(),
                // Tables added by the Phase 3 migrations. Their foreign keys refuse the delete, so a
                // row is reported here instead of surfacing as a database error. Skipped until the
                // tables exist, so deleting a course works on either side of those migrations.
                'installment_plans' => Schema::hasTable('installment_plans')
                    ? DB::table('installment_plans')->where('course_id', $course->id)->count() : 0,
                'notices' => Schema::hasTable('notices')
                    ? DB::table('notices')->where('course_id', $course->id)->count() : 0,
                'submissions' => DB::table('submissions')
                    ->join('assignments', 'assignments.id', '=', 'submissions.assignment_id')
                    ->where('assignments.course_id', $course->id)
                    ->count(),
                'quiz_attempts' => Schema::hasTable('quiz_attempts')
                    ? DB::table('quiz_attempts')
                        ->join('quizzes', 'quizzes.id', '=', 'quiz_attempts.quiz_id')
                        ->where('quizzes.course_id', $course->id)
                        ->count() : 0,
            ];

            if (array_sum($records) > 0) {
                return response()->json([
                    'message' => 'This course has enrollment, payment, certificate, submission, quiz attempt, announcement or message records and cannot be deleted. Archive it instead.',
                    'code' => 'COURSE_HAS_RECORDS',
                    'records' => $records,
                ], 409);
            }

            // Instructor assignments are staffing history of this course only, so they go with it
            // (#37). Who was assigned is kept in the deletion's audit record.
            $assignments = $course->instructorAssignments()->get(['instructor_id', 'role', 'starts_on', 'ends_on']);
            $before = $this->courseSnapshot($course) + [
                'instructor_assignments' => $assignments->map(fn ($assignment) => [
                    'instructor_id' => $assignment->instructor_id,
                    'role' => $assignment->role,
                    'starts_on' => $assignment->starts_on?->toDateString(),
                    'ends_on' => $assignment->ends_on?->toDateString(),
                ])->all(),
            ];

            AuditTrail::log('course.deleted', $request->user(), 'course', $course->id, before: $before);
            $course->instructorAssignments()->delete();
            // Assignments and quizzes no student has worked on are course content, so they go with
            // the course rather than being left attached to no course (#11). Both refuse a course
            // delete at the database level, and quiz questions and options cascade from the quiz.
            DB::table('assignments')->where('course_id', $course->id)->delete();
            if (Schema::hasTable('quizzes')) {
                DB::table('quizzes')->where('course_id', $course->id)->delete();
            }
            $course->delete();

            return response()->json(['message' => 'Course deleted successfully']);
        });
    }

    /**
     * The fields of a course worth recording in the audit log. Dates are text so that two snapshots
     * can be compared and stored; descriptions are left out on purpose.
     *
     * @return array<string, mixed>
     */
    /**
     * A course marked free has no price: tagging it sets the price to 0, and a price above 0 is
     * refused for a course that is, or is being made, free. Untagging leaves the price at 0 for the
     * administrator to set.
     *
     * @param  array<string, mixed>  $validated
     */
    private function applyFreeTag(array &$validated, ?Course $course): void
    {
        $free = array_key_exists('is_free', $validated) && $validated['is_free'] !== null
            ? (bool) $validated['is_free']
            : (bool) $course?->is_free;

        if (! $free) {
            return;
        }

        $priced = (isset($validated['price']) && (float) $validated['price'] > 0)
            || (isset($validated['price_minor']) && (int) $validated['price_minor'] > 0);
        if ($priced) {
            throw ValidationException::withMessages(['price' => ['A free course has no price. Remove the free tag to set one.']]);
        }

        if (array_key_exists('is_free', $validated)) {
            $validated['price'] = 0;
            $validated['price_minor'] = 0;
        }
    }

    private function courseSnapshot(Course $course): array
    {
        $fields = $course->only(['title', 'price', 'price_minor', 'is_free', 'currency', 'status', 'published', 'duration_weeks', 'start_date', 'end_date', 'instructor_id']);

        return array_map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : $value, $fields);
    }

    /**
     * Publication has its own entries, beside the general course change, so it can be searched for.
     *
     * @param  array<string, mixed>|null  $before  null for a course published as it was created
     */
    private function recordPublication(Request $request, Course $course, ?array $before): void
    {
        AuditTrail::log(
            $course->published ? 'course.published' : 'course.unpublished',
            $request->user(),
            'course',
            $course->id,
            before: $before ? ['status' => $before['status'], 'published' => (bool) $before['published']] : [],
            after: ['status' => $course->status, 'published' => (bool) $course->published],
            context: ['title' => $course->title],
        );
    }

    /**
     * Store an uploaded thumbnail, if there is one. The public disk is served directly by the
     * web server, so only real images may be written to it.
     */
    private function storeThumbnail(Request $request): ?string
    {
        if (! $request->hasFile('thumbnail')) {
            return null;
        }

        $request->validate(
            ['thumbnail' => UploadRules::for(UploadRules::THUMBNAIL)],
            UploadRules::messages(UploadRules::THUMBNAIL, 'thumbnail'),
        );

        return $request->file('thumbnail')->store('uploads', 'public');
    }
}
