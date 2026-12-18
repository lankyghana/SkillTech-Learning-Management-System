<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Services\Admin\DiscountCodes;
use App\Support\Admin\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DiscountCodeController extends Controller
{
    public function __construct(private readonly DiscountCodes $codes) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(Listing::pagingRules() + Listing::sortRules(['created_at', 'code', 'expires_at']) + [
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'expired'])],
            'search' => ['sometimes', 'string', 'max:100'],
        ]);

        $query = DiscountCode::query()->with('courses:id,title');
        if ($request->filled('search')) {
            Listing::likeAny($query, ['discount_codes.code', 'discount_codes.description'], (string) $request->query('search'));
        }
        match ($request->query('status')) {
            'active' => $query->where('active', true)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            'inactive' => $query->where('active', false),
            'expired' => $query->whereNotNull('expires_at')->where('expires_at', '<=', now()),
            default => null,
        };
        $query->orderBy($request->query('sort', 'created_at'), $request->query('direction', 'desc'))->orderBy('id');

        $page = $query->paginate(Listing::perPage($request));

        return response()->json([
            'data' => $page->getCollection()->map(fn (DiscountCode $code) => $this->present($code))->all(),
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ]);
    }

    /** A fresh code to put in the form. Nothing is stored until the code is created. */
    public function suggest(Request $request): JsonResponse
    {
        $request->validate(['prefix' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,12}$/']]);

        return response()->json(['code' => $this->codes->suggest($request->query('prefix'))]);
    }

    public function store(Request $request): JsonResponse
    {
        $code = $this->codes->create($request->user(), $this->validated($request, creating: true));

        return response()->json($this->present($code->load('courses:id,title')), 201);
    }

    public function show(string $id): JsonResponse
    {
        $code = DiscountCode::query()->with('courses:id,title')->findOrFail($id);

        return response()->json($this->present($code) + ['totals' => $this->totals($code)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $code = $this->codes->update($request->user(), $id, $this->validated($request, creating: false));

        return response()->json($this->present($code->load('courses:id,title')) + ['totals' => $this->totals($code)]);
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        return response()->json($this->present($this->codes->setActive($request->user(), $id, true)->load('courses:id,title')));
    }

    public function deactivate(Request $request, string $id): JsonResponse
    {
        return response()->json($this->present($this->codes->setActive($request->user(), $id, false)->load('courses:id,title')));
    }

    public function redemptions(Request $request, string $id): JsonResponse
    {
        $request->validate(Listing::pagingRules() + ['status' => ['sometimes', Rule::in(['reserved', 'redeemed', 'released'])]]);
        $code = DiscountCode::query()->findOrFail($id);

        $query = $code->redemptions()->with(['student:id,name,email', 'course:id,title'])->latest('created_at')->orderByDesc('id');
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        $page = $query->paginate(Listing::perPage($request));

        return response()->json([
            'data' => $page->getCollection()->map(fn (DiscountRedemption $r) => [
                'id' => (string) $r->id,
                'status' => $r->status,
                'student' => $r->student ? ['id' => $r->student->id, 'name' => $r->student->name, 'email' => $r->student->email] : null,
                'course' => $r->course ? ['id' => (string) $r->course->id, 'title' => $r->course->title] : null,
                'currency' => $r->currency,
                'original_total_minor' => $r->original_total_minor,
                'discount_minor' => $r->discount_minor,
                'final_total_minor' => $r->final_total_minor,
                'payment_id' => $r->payment_id,
                'enrollment_id' => $r->enrollment_id,
                'redeemed_at' => $r->redeemed_at?->toAtomString(),
                'created_at' => $r->created_at?->toAtomString(),
            ])->all(),
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $rules = [
            'code' => $creating ? ['sometimes', 'nullable', 'string', 'min:4', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'] : ['prohibited'],
            'prefix' => $creating ? ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,12}$/'] : ['prohibited'],
            'description' => ['sometimes', 'nullable', 'string', 'max:191'],
            'type' => [$creating ? 'required' : 'sometimes', Rule::in([DiscountCode::PERCENT, DiscountCode::FIXED])],
            // A percentage as typed by a person (12.5), stored as basis points.
            'percent' => ['sometimes', 'nullable', 'numeric', 'min:0.01', 'max:100'],
            'amount_minor' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000000'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3', 'alpha'],
            'all_courses' => ['sometimes', 'boolean'],
            'course_ids' => ['sometimes', 'array', 'max:200'],
            'course_ids.*' => ['uuid', 'distinct', 'exists:courses,id'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000000'],
            'active' => ['sometimes', 'boolean'],
        ];
        $data = $request->validate($rules);

        if (isset($data['percent'])) {
            $data['percent_bp'] = (int) round((float) $data['percent'] * 100);
        }
        unset($data['percent']);

        $type = $data['type'] ?? ($creating ? null : DiscountCode::query()->whereKey($request->route('id'))->value('type'));
        if ($type === DiscountCode::PERCENT && $creating && empty($data['percent_bp'])) {
            throw ValidationException::withMessages(['percent' => ['A percentage is required.']]);
        }
        if ($type === DiscountCode::FIXED && $creating && (empty($data['amount_minor']) || empty($data['currency']))) {
            throw ValidationException::withMessages(['amount_minor' => ['A fixed discount needs an amount and a currency.']]);
        }
        if (array_key_exists('all_courses', $data) && ! $data['all_courses'] && empty($data['course_ids'])) {
            if ($creating || ! DiscountCode::query()->whereKey($request->route('id'))->first()?->courses()->exists()) {
                throw ValidationException::withMessages(['course_ids' => ['Choose at least one course, or allow all courses.']]);
            }
        }
        if (! empty($data['starts_at']) && ! empty($data['expires_at']) && strtotime($data['expires_at']) <= strtotime($data['starts_at'])) {
            throw ValidationException::withMessages(['expires_at' => ['The expiry must be after the start.']]);
        }
        if ($creating && ! empty($data['expires_at']) && strtotime($data['expires_at']) <= time()) {
            throw ValidationException::withMessages(['expires_at' => ['The expiry must be in the future.']]);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function present(DiscountCode $code): array
    {
        $redeemed = $code->redemptions()->where('status', DiscountRedemption::REDEEMED)->count();
        $reserved = $code->redemptions()->where('status', DiscountRedemption::RESERVED)->where('reserved_until', '>', now())->count();

        return [
            'id' => (string) $code->id,
            'code' => $code->code,
            'description' => $code->description,
            'type' => $code->type,
            'percent' => $code->percent_bp !== null ? $code->percent_bp / 100 : null,
            'amount_minor' => $code->amount_minor,
            'currency' => $code->currency,
            'all_courses' => $code->all_courses,
            'courses' => $code->all_courses ? [] : $code->courses->map(fn ($c) => ['id' => (string) $c->id, 'title' => $c->title])->values()->all(),
            'starts_at' => $code->starts_at?->toAtomString(),
            'expires_at' => $code->expires_at?->toAtomString(),
            'expired' => (bool) $code->expires_at?->isPast(),
            'max_uses' => $code->max_uses,
            'active' => $code->active,
            'redeemed_count' => $redeemed,
            'reserved_count' => $reserved,
            'remaining' => $code->max_uses === null ? null : max(0, $code->max_uses - $redeemed - $reserved),
            'created_at' => $code->created_at?->toAtomString(),
        ];
    }

    /**
     * What redeemed uses gave away, one row per currency: amounts in different currencies are
     * never added together.
     *
     * @return list<array{currency: string, uses: int, original_minor: int, discount_minor: int, final_minor: int}>
     */
    private function totals(DiscountCode $code): array
    {
        return DB::table('discount_redemptions')
            ->where('discount_code_id', $code->id)
            ->where('status', DiscountRedemption::REDEEMED)
            ->groupBy('currency')->orderBy('currency')
            ->selectRaw('currency, COUNT(*) as uses, SUM(original_total_minor) as original_minor, SUM(discount_minor) as discount_minor, SUM(final_total_minor) as final_minor')
            ->get()
            ->map(fn ($row) => [
                'currency' => (string) $row->currency,
                'uses' => (int) $row->uses,
                'original_minor' => (int) $row->original_minor,
                'discount_minor' => (int) $row->discount_minor,
                'final_minor' => (int) $row->final_minor,
            ])->all();
    }
}
