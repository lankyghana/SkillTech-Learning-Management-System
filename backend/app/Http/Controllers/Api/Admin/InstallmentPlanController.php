<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListInstallmentPlansRequest;
use App\Http\Requests\Admin\StoreInstallmentPlanRequest;
use App\Http\Requests\Admin\UpdateInstallmentPlanRequest;
use App\Http\Resources\Admin\InstallmentPlanResource;
use App\Models\InstallmentPlan;
use App\Services\Admin\InstallmentPlans;
use App\Support\Admin\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InstallmentPlanController extends Controller
{
    public function __construct(private readonly InstallmentPlans $plans) {}

    public function index(ListInstallmentPlansRequest $request): JsonResponse
    {
        $query = InstallmentPlan::query()->with(['course:id,title,price,currency', 'items']);

        if ($request->filled('course_id')) {
            $query->where('course_id', $request->query('course_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('search')) {
            Listing::likeAny($query, ['installment_plans.name'], (string) $request->query('search'));
        }

        $sort = $request->query('sort', 'created_at');
        $query->orderBy($sort, $request->query('direction', 'desc'))->orderBy('id');

        $page = $query->paginate(Listing::perPage($request));
        $this->countIssued($page->getCollection());

        return response()->json(Listing::respond($page, InstallmentPlanResource::class));
    }

    public function store(StoreInstallmentPlanRequest $request): JsonResponse
    {
        $plan = $this->plans->create($request->user(), $request->validated());

        return (new InstallmentPlanResource($plan))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $plan = InstallmentPlan::query()->with(['course:id,title,price,currency', 'items'])->findOrFail($id);
        $this->countIssued(collect([$plan]));

        return (new InstallmentPlanResource($plan))->response();
    }

    public function update(UpdateInstallmentPlanRequest $request, string $id): JsonResponse
    {
        $plan = $this->plans->update($request->user(), $id, $request->validated());
        $this->countIssued(collect([$plan]));

        return (new InstallmentPlanResource($plan))->response();
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        $plan = $this->plans->activate($request->user(), $id);
        $this->countIssued(collect([$plan]));

        return (new InstallmentPlanResource($plan))->response();
    }

    public function deactivate(Request $request, string $id): JsonResponse
    {
        $plan = $this->plans->deactivate($request->user(), $id);
        $this->countIssued(collect([$plan]));

        return (new InstallmentPlanResource($plan))->response();
    }

    /** One query for the whole page: how many enrolments hold a current schedule from each plan. */
    private function countIssued($plans): void
    {
        $counts = DB::table('student_installments')
            ->whereNull('superseded_at')
            ->whereIn('plan_id', $plans->pluck('id')->all())
            ->selectRaw('plan_id, COUNT(DISTINCT enrollment_id) as total')
            ->groupBy('plan_id')
            ->pluck('total', 'plan_id');

        foreach ($plans as $plan) {
            $plan->setAttribute('issued_count', (int) ($counts[$plan->id] ?? 0));
        }
    }
}
