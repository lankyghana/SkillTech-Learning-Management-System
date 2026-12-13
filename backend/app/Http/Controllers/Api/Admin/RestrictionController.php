<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApplyRestrictionRequest;
use App\Http\Requests\Admin\ListRestrictionsRequest;
use App\Http\Requests\Admin\ReleaseRestrictionRequest;
use App\Http\Resources\Admin\RestrictionResource;
use App\Models\Restriction;
use App\Services\Admin\RestrictionAdministration;
use App\Support\Admin\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Restrictions on students' learning access (#33): list and read them, apply one by hand, lift one
 * with a reason. What a restriction blocks is in docs/RESTRICTION_POLICY.md.
 */
class RestrictionController extends Controller
{
    private const WITH = ['user:id,name,full_name,email', 'enrollment.course:id,title', 'restrictedBy:id,name', 'releasedBy:id,name'];

    public function __construct(private readonly RestrictionAdministration $restrictions) {}

    public function index(ListRestrictionsRequest $request): JsonResponse
    {
        $query = Restriction::query()->with(self::WITH);

        if ($request->query('status') === 'active') {
            $query->whereNull('restrictions.released_at');
        } elseif ($request->query('status') === 'released') {
            $query->whereNotNull('restrictions.released_at');
        }
        foreach (['category' => 'reason', 'scope' => 'scope', 'student_id' => 'user_id', 'enrollment_id' => 'enrollment_id'] as $param => $column) {
            if ($request->filled($param)) {
                $query->where("restrictions.{$column}", $request->query($param));
            }
        }
        if ($request->filled('search')) {
            $term = (string) $request->query('search');
            $query->where(function ($match) use ($term) {
                $match->whereHas('user', fn ($user) => Listing::likeAny($user, ['users.name', 'users.full_name', 'users.email'], $term))
                    ->orWhereHas('enrollment.course', fn ($course) => Listing::likeAny($course, ['courses.title'], $term));
            });
        }

        $query->orderBy('restrictions.' . $request->query('sort', 'restricted_at'), $request->query('direction', 'desc'))
            ->orderBy('restrictions.id');

        return response()->json(Listing::respond($query->paginate(Listing::perPage($request)), RestrictionResource::class));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return (new RestrictionResource(Restriction::query()->with(self::WITH)->findOrFail($id)))->response();
    }

    public function store(ApplyRestrictionRequest $request): JsonResponse
    {
        $created = $this->restrictions->apply($request->user(), $request->validated());

        return response()->json([
            'data' => RestrictionResource::collection(Restriction::query()->with(self::WITH)->whereIn('id', collect($created)->pluck('id'))->get())->resolve(),
        ], 201);
    }

    public function release(ReleaseRestrictionRequest $request, string $id): JsonResponse
    {
        $restriction = $this->restrictions->release($request->user(), $id, $request->validated('reason'));

        return (new RestrictionResource($restriction->load(self::WITH)))->response();
    }
}
