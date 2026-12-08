<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddCohortEnrollmentsRequest;
use App\Http\Requests\Admin\CohortReasonRequest;
use App\Http\Requests\Admin\ListCohortsRequest;
use App\Http\Requests\Admin\SaveCohortRequest;
use App\Http\Resources\Admin\CohortResource;
use App\Models\Cohort;
use App\Services\Admin\CohortAdministration;
use App\Support\Admin\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Administrators create, edit, activate and archive cohorts and choose what belongs to them (#34). */
class CohortController extends Controller
{
    public function __construct(private readonly CohortAdministration $cohorts) {}

    public function index(ListCohortsRequest $request): JsonResponse
    {
        $query = Cohort::query()->withCount(['courses', 'enrollments']);

        $status = $request->query('status');
        if ($status === null) {
            $query->whereIn('status', [Cohort::STATUS_DRAFT, Cohort::STATUS_ACTIVE]);
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }
        if ($request->filled('search')) {
            Listing::likeAny($query, ['code', 'name'], (string) $request->query('search'));
        }

        $query->orderByDesc('starts_on')->orderBy('code');

        return response()->json(Listing::respond($query->paginate(Listing::perPage($request)), CohortResource::class));
    }

    public function show(string $id): JsonResponse
    {
        return $this->detail(Cohort::query()->findOrFail($id));
    }

    public function store(SaveCohortRequest $request): JsonResponse
    {
        return $this->detail($this->cohorts->create($request->user(), $request->validated()), 201);
    }

    public function update(SaveCohortRequest $request, string $id): JsonResponse
    {
        return $this->detail($this->cohorts->update($request->user(), $id, $request->validated()));
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        return $this->detail($this->cohorts->activate($request->user(), $id));
    }

    public function archive(CohortReasonRequest $request, string $id): JsonResponse
    {
        return $this->detail($this->cohorts->archive($request->user(), $id, (string) $request->validated('reason')));
    }

    public function addCourse(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['course_id' => ['required', 'uuid', 'exists:courses,id']]);

        return $this->detail($this->cohorts->addCourse($request->user(), $id, $data['course_id']), 201);
    }

    public function removeCourse(Request $request, string $id, string $courseId): JsonResponse
    {
        return $this->detail($this->cohorts->removeCourse($request->user(), $id, $courseId));
    }

    public function addEnrollments(AddCohortEnrollmentsRequest $request, string $id): JsonResponse
    {
        $added = $this->cohorts->addEnrollments($request->user(), $id, $request->validated('enrollment_ids'), (string) $request->validated('reason'));

        return response()->json(['added' => $added], 201);
    }

    public function removeEnrollment(CohortReasonRequest $request, string $id, string $enrollmentId): JsonResponse
    {
        $this->cohorts->removeEnrollment($request->user(), $id, $enrollmentId, (string) $request->validated('reason'));

        return response()->json(['message' => 'The enrolment was removed from the cohort.']);
    }

    /** One cohort with the courses it offers and how many of its enrolments are for each. */
    private function detail(Cohort $cohort, int $status = 200): JsonResponse
    {
        $cohort->loadCount(['courses', 'enrollments']);
        $enrolments = DB::table('enrollments')->where('cohort_id', $cohort->getKey())
            ->groupBy('course_id')->selectRaw('course_id, count(*) as total')->pluck('total', 'course_id');

        $courses = $cohort->courses()->orderBy('title')->get(['courses.id', 'courses.title', 'courses.status'])
            ->map(fn ($course) => [
                'id' => (string) $course->id,
                'title' => $course->title,
                'status' => $course->status,
                'enrollments_count' => (int) ($enrolments[$course->id] ?? 0),
            ]);

        return response()->json(['data' => (new CohortResource($cohort))->resolve() + ['courses' => $courses->all()]], $status);
    }
}
