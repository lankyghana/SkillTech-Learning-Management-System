<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListEnrollmentsRequest;
use App\Http\Requests\Admin\StoreEnrollmentRequest;
use App\Http\Requests\Admin\UpdateEnrollmentRequest;
use App\Http\Resources\Admin\EnrollmentResource;
use App\Http\Resources\Admin\PaymentResource;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\StudentInstallment;
use App\Services\Admin\EnrollmentAdministration;
use App\Services\Admin\InstallmentSchedule;
use App\Support\Admin\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class EnrollmentManagementController extends Controller
{
    private const WITH = ['student:id,name,full_name,email,status', 'course:id,title,status,currency,price', 'cohort:id,code,name,status'];

    private const SORT_COLUMNS = [
        'enrolled_at' => 'enrollments.enrolled_at',
        'student' => 'users.name',
        'course' => 'courses.title',
        'status' => 'enrollments.status',
        'balance_due' => 'enrollments.balance_due',
        'amount_paid' => 'enrollments.amount_paid',
        'total_price' => 'enrollments.total_price',
    ];

    public function __construct(private readonly EnrollmentAdministration $enrollments) {}

    /** Constrains a query on installments to the ones the overdue detection has marked overdue (#46). */
    private static function overdue(): \Closure
    {
        return fn ($query) => $query->whereNull('superseded_at')->where('status', StudentInstallment::STATUS_OVERDUE);
    }

    public function index(ListEnrollmentsRequest $request): JsonResponse
    {
        $query = Enrollment::query()
            ->join('users', 'users.id', '=', 'enrollments.student_id')
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->select('enrollments.*')
            ->with(self::WITH)
            ->withCount(['installments as overdue_installments_count' => self::overdue()]);

        if ($request->filled('search')) {
            Listing::likeAny($query, ['users.name', 'users.full_name', 'users.email', 'courses.title'], (string) $request->query('search'));
        }
        if ($request->filled('course_id')) {
            $query->where('enrollments.course_id', $request->query('course_id'));
        }
        if ($request->filled('student_id')) {
            $query->where('enrollments.student_id', (int) $request->query('student_id'));
        }
        if ($request->query('cohort_id') === 'none') {
            $query->whereNull('enrollments.cohort_id');
        } elseif ($request->filled('cohort_id')) {
            $query->where('enrollments.cohort_id', $request->query('cohort_id'));
        }
        if ($request->filled('status')) {
            $query->where('enrollments.status', $request->query('status'));
        }
        if ($request->filled('payment_status')) {
            $query->where('enrollments.payment_status', $request->query('payment_status'));
        }
        if ($request->query('balance') === 'outstanding') {
            $query->where('enrollments.balance_due', '>', 0);
        } elseif ($request->query('balance') === 'settled') {
            $query->where('enrollments.balance_due', '<=', 0);
        }
        if ($request->query('installments') === 'overdue') {
            $query->whereHas('installments', self::overdue())
                ->where('enrollments.status', '<>', Enrollment::STATUS_WITHDRAWN);
        }
        if ($request->query('access') === 'overdue') {
            $query->where('enrollments.balance_due', '>', 0)
                ->whereNotNull('enrollments.payment_deadline')
                ->where('enrollments.payment_deadline', '<=', now())
                ->where('enrollments.status', '<>', Enrollment::STATUS_WITHDRAWN);
        } elseif ($request->query('access') === 'restricted') {
            $query->where('enrollments.access_locked', true);
        }
        if ($request->filled('from')) {
            $query->where('enrollments.enrolled_at', '>=', Carbon::parse((string) $request->query('from'))->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where('enrollments.enrolled_at', '<=', Carbon::parse((string) $request->query('to'))->endOfDay());
        }

        $column = self::SORT_COLUMNS[$request->query('sort', 'enrolled_at')];
        $query->orderBy($column, $request->query('direction', 'desc'))->orderBy('enrollments.id');

        return response()->json(Listing::respond($query->paginate(Listing::perPage($request)), EnrollmentResource::class));
    }

    public function show(Request $request, string $enrollment): JsonResponse
    {
        $row = Enrollment::query()->with(self::WITH)
            ->withCount(['installments as overdue_installments_count' => self::overdue()])
            ->findOrFail($enrollment);

        $payments = Payment::query()
            ->where('student_id', $row->student_id)
            ->where('course_id', $row->course_id)
            ->withRefunded()
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => (new EnrollmentResource($row))->resolve() + [
                'payments' => PaymentResource::collection($payments)->resolve(),
                'installments' => InstallmentSchedule::forEnrollment((string) $row->id, $row->student_id, (string) $row->course_id),
            ],
        ]);
    }

    public function store(StoreEnrollmentRequest $request): JsonResponse
    {
        $enrollment = $this->enrollments->enrol(
            $request->user(),
            (int) $request->validated('student_id'),
            (string) $request->validated('course_id'),
            $request->validated('payment_deadline') ? Carbon::parse((string) $request->validated('payment_deadline'))->endOfDay() : null,
            (string) $request->validated('reason'),
        );

        return (new EnrollmentResource($enrollment->load(self::WITH)))
            ->response()->setStatusCode(201);
    }

    public function update(UpdateEnrollmentRequest $request, string $enrollment): JsonResponse
    {
        $row = $this->enrollments->changeStatus(
            $request->user(),
            $enrollment,
            (string) $request->validated('status'),
            (string) $request->validated('reason'),
        );

        return (new EnrollmentResource($row->load(self::WITH)))->response();
    }

    public function destroy(Request $request, string $enrollment): JsonResponse
    {
        $this->enrollments->delete($request->user(), $enrollment);

        return response()->json(['message' => 'Enrolment deleted.']);
    }
}
