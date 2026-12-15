<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListSessionsRequest;
use App\Http\Requests\Admin\StoreSessionRequest;
use App\Http\Requests\Admin\UpdateSessionRequest;
use App\Http\Resources\Admin\SessionResource;
use App\Models\CourseSession;
use App\Services\Admin\SessionAdministration;
use App\Support\Admin\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Live sessions, as administrators schedule and change them. Students read them through the course routes. */
class SessionController extends Controller
{
    public function __construct(private readonly SessionAdministration $sessions) {}

    public function index(ListSessionsRequest $request): JsonResponse
    {
        $query = CourseSession::query()->with('course:id,title');
        $when = (string) $request->query('when', 'upcoming');

        if ($when === 'upcoming') {
            CourseSession::upcoming($query)->orderBy('scheduled_at');
        } elseif ($when === 'past') {
            // The opposite of upcoming, so every session is in exactly one of the two.
            $query->whereNotIn('id', CourseSession::upcoming(CourseSession::query()->select('id'))->toBase())
                ->orderByDesc('scheduled_at');
        } else {
            $query->orderBy('scheduled_at');
        }

        if ($request->filled('course_id')) {
            $query->where('course_id', $request->query('course_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json(Listing::respond($query->paginate(Listing::perPage($request)), SessionResource::class));
    }

    public function store(StoreSessionRequest $request): JsonResponse
    {
        $session = $this->sessions->create($request->user(), $request->validated());

        return (new SessionResource($session->load('course:id,title')))->response()->setStatusCode(201);
    }

    public function update(UpdateSessionRequest $request, string $id): JsonResponse
    {
        $session = $this->sessions->update($request->user(), $id, $request->validated());

        return (new SessionResource($session->load('course:id,title')))->response();
    }

    /** The courses a session can be scheduled for. */
    public function courses(Request $request): JsonResponse
    {
        $courses = SessionAdministration::availableCourses()->get(['id', 'title', 'start_date'])
            ->map(fn ($course) => [
                'id' => (string) $course->id,
                'title' => $course->title,
                'start_date' => $course->start_date?->toIso8601String(),
            ])
            ->values();

        return response()->json(['data' => $courses]);
    }
}
