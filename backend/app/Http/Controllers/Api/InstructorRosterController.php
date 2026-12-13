<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\User;
use App\Services\CourseProgress;
use App\Support\CourseMembers;
use App\Support\InstructorScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The class roster for a course an instructor teaches (#74): who is in the class, how far they
 * have got, and where they stand on the work. It is deliberately a learning view. Nothing here is
 * read from payments, balances, installments or restrictions, and the enrolment record contributes
 * only the date joined and whether the student is still studying or has completed.
 *
 * "In the class" means an active or completed enrolment (CourseMembers): a withdrawn student is
 * not on the roster, and neither is one whose enrolment has not been activated.
 */
class InstructorRosterController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request, string $id): JsonResponse
    {
        $course = Course::query()->findOrFail($id);

        if (! InstructorScope::teaches($request->user(), $course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        $filters = $request->validate([
            'q' => 'sometimes|nullable|string|max:100',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        $members = CourseMembers::students((string) $course->id)
            ->when($filters['q'] ?? null, fn ($query, $term) => $query->where(
                fn ($match) => $match->where('name', 'like', '%' . addcslashes($term, '%_\\') . '%')
                    ->orWhere('email', 'like', '%' . addcslashes($term, '%_\\') . '%')
            ));

        $total = (clone $members)->count();
        $page = $members->orderBy('name')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? self::PER_PAGE), ['id', 'name', 'email', 'avatar_url']);

        $ids = $page->getCollection()->pluck('id')->all();
        $progress = CourseProgress::forStudents((string) $course->id, $ids);
        $work = $this->work((string) $course->id, $ids);
        $enrolments = DB::table('enrollments')
            ->where('course_id', $course->id)->whereIn('student_id', $ids)
            ->whereIn('status', CourseMembers::MEMBER_STATUSES)
            ->select('student_id', 'enrolled_at', 'status')
            ->get()->keyBy('student_id');

        $rows = $page->getCollection()->map(fn (User $student) => [
            'id' => $student->id,
            'name' => $student->name,
            'email' => $student->email,
            'avatar_url' => $student->avatar_url,
            'enrolled_at' => $enrolments->get($student->id)?->enrolled_at,
            'status' => $enrolments->get($student->id)?->status,
            'progress' => $progress[$student->id],
            'assignments' => $work[$student->id],
        ])->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'total' => $page->total(),
                'class_size' => $total,
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
            ],
        ]);
    }

    /**
     * Each student's standing on the course's assignments that are open to work or closed.
     *
     * @param  list<int>  $studentIds
     * @return array<int, array{total: int, submitted: int, late: int, missing: int, awaiting_grade: int}>
     */
    private function work(string $courseId, array $studentIds): array
    {
        $assignments = Assignment::query()->where('course_id', $courseId)->listedForStudents()->get(['id', 'due_at']);
        $due = $assignments->pluck('due_at', 'id');

        $submissions = $studentIds === [] || $assignments->isEmpty()
            ? collect()
            : DB::table('submissions')
                ->leftJoin('grades', 'grades.submission_id', '=', 'submissions.id')
                ->whereIn('submissions.assignment_id', $assignments->pluck('id'))
                ->whereIn('submissions.user_id', $studentIds)
                ->get(['submissions.user_id', 'submissions.assignment_id', 'submissions.submitted_at', 'grades.id as grade_id'])
                ->groupBy('user_id');

        $now = now();
        $result = [];

        foreach ($studentIds as $studentId) {
            $mine = $submissions->get($studentId, collect());
            $handedIn = $mine->pluck('assignment_id')->all();
            $late = $mine->filter(fn ($row) => $due[$row->assignment_id] !== null
                && Carbon::parse($row->submitted_at)->gt($due[$row->assignment_id]))->count();

            $result[$studentId] = [
                'total' => $assignments->count(),
                'submitted' => count($handedIn),
                'late' => $late,
                // Past its deadline with nothing handed in.
                'missing' => $assignments->filter(fn (Assignment $a) => $a->due_at !== null && $a->due_at->lt($now) && ! in_array($a->id, $handedIn, true))->count(),
                'awaiting_grade' => $mine->whereNull('grade_id')->count(),
            ];
        }

        return $result;
    }
}
