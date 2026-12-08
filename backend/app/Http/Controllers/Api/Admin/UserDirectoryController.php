<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListUsersRequest;
use App\Http\Resources\Admin\EnrollmentResource;
use App\Http\Resources\Admin\NoticeResource;
use App\Http\Resources\Admin\UserResource;
use App\Models\Enrollment;
use App\Models\Notice;
use App\Models\Restriction;
use App\Models\User;
use App\Support\Admin\Listing;
use Illuminate\Http\JsonResponse;

/**
 * Finding accounts and reading one in full (#29, ADM-02 and ADM-03). Read only: accounts are
 * changed through UserController. The permission:admin.manage middleware guards both routes.
 */
class UserDirectoryController extends Controller
{
    public function index(ListUsersRequest $request): JsonResponse
    {
        $query = User::query();

        if ($request->filled('search')) {
            Listing::likeAny($query, ['name', 'full_name', 'email'], (string) $request->query('search'));
        }
        if ($request->filled('role')) {
            $query->where('role', $request->query('role'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        // The id breaks ties, so accounts created in the same second do not move between pages.
        $page = $query->latest()->orderByDesc('id')->paginate(Listing::perPage($request));

        return response()->json(Listing::respond($page, UserResource::class, ['counts' => $this->roleCounts()]));
    }

    public function show(string $id): JsonResponse
    {
        // Checked here, not on the route, so a refused caller is told 403 whatever they send.
        // MySQL would otherwise read "7abc" as account 7.
        abort_unless(ctype_digit($id), 404);

        $user = User::findOrFail($id);

        $enrollments = Enrollment::query()
            ->where('student_id', $user->id)
            ->with(['student:id,name,full_name,email,status', 'course:id,title,status,currency,price', 'cohort:id,code,name,status'])
            ->orderByDesc('enrolled_at')
            ->orderBy('id')
            ->get();

        // Notices placed on this account and visible now. Course-wide and all-student notices are
        // not about the account, so they are left to the notices screen.
        $notices = Notice::query()
            ->where('audience', Notice::AUDIENCE_STUDENT)
            ->where('user_id', $user->id)
            ->inPhase(Notice::LIVE)
            ->with(['author:id,name'])
            ->orderByDesc('published_at')
            ->get();

        $restrictions = $user->activeRestrictions()
            ->with(['restrictedBy:id,name', 'enrollment.course:id,title'])
            ->orderByDesc('restricted_at')
            ->get();

        return response()->json([
            'data' => (new UserResource($user))->resolve() + [
                'bio' => $user->bio,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                // Lets the portal leave out actions the protection rules would refuse anyway.
                'is_protected' => $user->isProtectedAdmin(),
                'enrollments' => EnrollmentResource::collection($enrollments)->resolve(),
                'notices' => NoticeResource::collection($notices)->resolve(),
                'restrictions' => $restrictions->map(fn (Restriction $restriction) => $this->restriction($restriction))->all(),
            ],
        ]);
    }

    /** Accounts of each role, whatever is being searched for: the figures on the role tabs. */
    private function roleCounts(): array
    {
        $counts = User::query()->toBase()->selectRaw('role, COUNT(*) as total')->groupBy('role')->pluck('total', 'role');

        $byRole = [];
        foreach (ListUsersRequest::ROLES as $role) {
            $byRole[$role] = (int) ($counts[$role] ?? 0);
        }

        return ['all' => (int) $counts->sum()] + $byRole;
    }

    private function restriction(Restriction $restriction): array
    {
        $course = $restriction->enrollment?->course;

        return [
            'id' => (string) $restriction->id,
            'scope' => $restriction->scope,
            'reason' => $restriction->reason,
            'note' => $restriction->note,
            'release_condition' => $restriction->release_condition,
            'restricted_at' => $restriction->restricted_at?->toIso8601String(),
            // Empty when the system placed it.
            'restricted_by' => $restriction->restrictedBy ? ['id' => $restriction->restrictedBy->id, 'name' => $restriction->restrictedBy->name] : null,
            'course' => $course ? ['id' => (string) $course->id, 'title' => $course->title] : null,
        ];
    }
}
