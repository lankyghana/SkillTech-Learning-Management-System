<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AnnouncementResource;
use App\Models\Announcement;
use App\Models\Course;
use App\Services\Admin\AnnouncementAdministration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Announcements from an instructor to the students of one course they teach (#75). Everything is
 * the same machinery as an administrator's announcement to a course (App\Services\Admin\
 * AnnouncementAdministration: drafts, scheduling, delivery as notifications, withdrawal), with
 * these limits, all enforced here:
 *
 *  - the audience is always "course", and the course must be one the user teaches today
 *    (CoursePolicy::teach), so an announcement can never reach beyond the class;
 *  - an instructor manages only their own announcements; someone else's is simply not found;
 *  - the course of an announcement is chosen when it is written and never changes.
 *
 * Who receives it is decided in AnnouncementDelivery: students with an active or completed
 * enrolment in the course, and the course's other current instructors.
 */
class InstructorAnnouncementController extends Controller
{
    private const WITH = ['course:id,title', 'author:id,name'];

    public function __construct(private readonly AnnouncementAdministration $announcements) {}

    /** The announcements the user wrote for a course. */
    public function index(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $filters = $request->validate(['status' => ['sometimes', Rule::in(['draft', 'published', 'unpublished', 'archived'])]]);

        $query = Announcement::query()->with(self::WITH)
            ->where('audience', Announcement::AUDIENCE_COURSE)
            ->where('course_id', $course->id)
            ->when(! $request->user()->isAdmin(), fn ($q) => $q->where('author_id', $request->user()->id))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('created_at')->orderBy('id');

        return response()->json(['data' => AnnouncementResource::collection($query->get())->resolve($request)]);
    }

    public function store(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);

        $data = $request->validate($this->fields(required: true));

        $announcement = $this->announcements->create($request->user(), $data + [
            'audience' => Announcement::AUDIENCE_COURSE,
            'course_id' => (string) $course->id,
        ]);

        return (new AnnouncementResource($announcement->load(self::WITH)))->response()->setStatusCode(201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->ownAnnouncement($request, $id);

        $data = $request->validate($this->fields(required: false));

        return (new AnnouncementResource($this->announcements->update($request->user(), $id, $data)->load(self::WITH)))->response();
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        $this->ownAnnouncement($request, $id);

        return (new AnnouncementResource($this->announcements->publish($request->user(), $id, $this->reason($request))->load(self::WITH)))->response();
    }

    /** Withdraws it: students no longer see it and the notifications already sent are taken back. */
    public function unpublish(Request $request, string $id): JsonResponse
    {
        $this->ownAnnouncement($request, $id);

        return (new AnnouncementResource($this->announcements->unpublish($request->user(), $id, $this->reason($request))->load(self::WITH)))->response();
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $this->ownAnnouncement($request, $id);

        return (new AnnouncementResource($this->announcements->archive($request->user(), $id, $this->reason($request))->load(self::WITH)))->response();
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private function fields(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'title' => [$presence, 'string', 'min:2', 'max:191'],
            // Plain text. Clients must show it as text, never as markup.
            'content' => [$presence, 'string', 'min:1', 'max:5000'],
            'publish_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            // Who it reaches is not the writer's to change.
            'audience' => ['prohibited'],
            'course_id' => ['prohibited'],
            'cohort_id' => ['prohibited'],
            'status' => ['prohibited'],
            'author_id' => ['prohibited'],
        ];
    }

    private function reason(Request $request): ?string
    {
        return $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'min:3', 'max:500']])['reason'] ?? null;
    }

    private function taughtCourse(Request $request, string $courseId): Course
    {
        $course = Course::query()->findOrFail($courseId);

        if ($request->user()->cannot('teach', $course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        return $course;
    }

    /**
     * The user's own course announcement, for a course they still teach. Someone who does not teach
     * the course is refused outright; a co-instructor looking for another's announcement finds nothing.
     */
    private function ownAnnouncement(Request $request, string $id): Announcement
    {
        $announcement = Announcement::query()
            ->where('audience', Announcement::AUDIENCE_COURSE)
            ->whereNotNull('course_id')
            ->findOrFail($id);

        // Having written it is not enough once the assignment has ended.
        $this->taughtCourse($request, (string) $announcement->course_id);

        abort_unless($request->user()->isAdmin() || (int) $announcement->author_id === (int) $request->user()->id, 404);

        return $announcement;
    }
}
