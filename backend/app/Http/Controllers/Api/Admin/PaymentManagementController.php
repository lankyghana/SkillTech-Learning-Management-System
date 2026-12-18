<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListPaymentsRequest;
use App\Http\Requests\Admin\PaymentReportRequest;
use App\Http\Requests\Admin\RefundPaymentRequest;
use App\Http\Requests\Admin\ReverifyPaymentRequest;
use App\Http\Requests\Admin\ReviewPaymentRequest;
use App\Http\Resources\Admin\EnrollmentResource;
use App\Http\Resources\Admin\PaymentResource;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\User;
use App\Services\Admin\PaymentAdministration;
use App\Services\Admin\PaymentInstallments;
use App\Services\Admin\PaymentRefunds;
use App\Services\Admin\PaymentReports;
use App\Support\Admin\Listing;
use App\Support\Admin\PaymentQuery;
use App\Support\Admin\Refused;
use App\Support\Payments\GatewayUnavailableException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use RuntimeException;

class PaymentManagementController extends Controller
{
    public function __construct(
        private readonly PaymentAdministration $payments,
        private readonly PaymentReports $reports,
        private readonly PaymentInstallments $installments,
        private readonly PaymentRefunds $refunds,
    ) {}

    public function index(ListPaymentsRequest $request): JsonResponse
    {
        return $this->listing($request);
    }

    /** One student's payment history. The student comes from the path; a `student_id` filter is ignored. */
    public function forStudent(ListPaymentsRequest $request, string $id): JsonResponse
    {
        // Not a route constraint: an unauthorised caller must be refused before the path is judged.
        abort_unless(ctype_digit($id), 404);

        User::query()->findOrFail((int) $id);
        $request->query->set('student_id', $id);

        return $this->listing($request);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $payment = Payment::query()->with(['student:id,name,full_name,email', 'course:id,title', 'latestReview'])->findOrFail($id);

        $reviews = $payment->reviews()->with('reviewer:id,name')->get()->map(fn ($review) => [
            'id' => (string) $review->id,
            'decision' => $review->decision,
            'note' => $review->note,
            'reviewer' => $review->reviewer ? ['id' => $review->reviewer->id, 'name' => $review->reviewer->name] : null,
            'created_at' => $review->created_at?->toIso8601String(),
        ])->all();

        $enrollment = Enrollment::query()
            ->with(['student:id,name,full_name,email,status', 'course:id,title,status,currency,price'])
            ->where('student_id', $payment->student_id)->where('course_id', $payment->course_id)->first();

        $payment->setRelation('settles', collect($this->installments->settledBy([$payment])[(string) $payment->id] ?? []));

        return response()->json(['data' => (new PaymentResource($payment))->resolve() + [
            'reviews' => $reviews,
            'enrollment' => $enrollment ? (new EnrollmentResource($enrollment))->resolve() : null,
        ]]);
    }

    /** The platform's payment position at a glance, one entry per currency (#38). */
    public function overview(PaymentReportRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->overview()]);
    }

    public function outstanding(PaymentReportRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->outstanding($request->query('course_id'))]);
    }

    public function overdueInstallments(PaymentReportRequest $request): JsonResponse
    {
        $result = $this->reports->overdueInstallments($request);
        $perPage = Listing::perPage($request);
        $page = max(1, (int) $request->query('page', 1));

        $paginator = new LengthAwarePaginator(
            array_slice($result['rows'], ($page - 1) * $perPage, $perPage),
            count($result['rows']),
            $perPage,
            $page,
        );

        return response()->json([
            'data' => $paginator->items(),
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
            'totals' => $result['totals'],
            'truncated' => $result['truncated'],
        ]);
    }

    public function reconciliation(PaymentReportRequest $request): JsonResponse
    {
        $report = $this->reports->reconciliation((int) $request->query('stale_hours', 24));

        foreach (['successful_without_enrolment', 'stale_pending', 'successful_unverified', 'received_on_withdrawn_enrolment'] as $section) {
            if (isset($report[$section])) {
                $payments = Payment::loadRefunded($report[$section]['payments']->load(['student:id,name,full_name,email', 'course:id,title']));
                $report[$section]['payments'] = PaymentResource::collection($payments)->resolve();
            }
        }

        // Each mismatched payment carries what the provider reported; amounts are never summed.
        $details = $report['verification_mismatches']['details'];
        unset($report['verification_mismatches']['details']);
        $payments = Payment::loadRefunded($report['verification_mismatches']['payments']->load(['student:id,name,full_name,email', 'course:id,title']));
        $report['verification_mismatches']['payments'] = $payments->map(
            fn (Payment $payment) => (new PaymentResource($payment))->resolve() + ['mismatches' => $details[(string) $payment->id] ?? []]
        )->all();

        return response()->json(['data' => $report]);
    }

    public function review(ReviewPaymentRequest $request, string $id): JsonResponse
    {
        $review = $this->payments->review($request->user(), $id, (string) $request->validated('decision'), $request->validated('note'));

        return response()->json(['data' => [
            'id' => (string) $review->id,
            'payment_id' => (string) $review->payment_id,
            'decision' => $review->decision,
            'note' => $review->note,
            'created_at' => $review->created_at?->toIso8601String(),
        ]], 201);
    }

    public function reverify(ReverifyPaymentRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->payments->reverify($request->user(), $id, (string) $request->validated('reason'));
        } catch (GatewayUnavailableException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'GATEWAY_UNAVAILABLE'], 502);
        } catch (Refused|QueryException|ModelNotFoundException $e) {
            // All of these extend RuntimeException, so they must be let through before the gateway
            // catch below: refusals render themselves, a missing payment is a 404, and a database
            // error is not a gateway error.
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'GATEWAY_NOT_AVAILABLE'], 501);
        }

        return response()->json([
            'data' => (new PaymentResource($result['payment']->load(['student:id,name,full_name,email', 'course:id,title', 'latestReview'])))->resolve(),
            'outcome' => $result['outcome'],
            'message' => $result['message'],
        ]);
    }

    /** Records a refund already made in the provider (#44). Nothing is sent to the provider. */
    public function refund(RefundPaymentRequest $request, string $id): JsonResponse
    {
        $result = $this->refunds->record(
            $request->user(),
            $id,
            (int) $request->validated('amount_minor'),
            (string) $request->validated('reason'),
            $request->validated('provider_reference'),
        );

        $refund = $result['refund'];
        $payment = $result['payment'];
        $enrollment = $result['enrollment'];

        return response()->json([
            'data' => [
                'id' => (string) $refund->id,
                'payment_id' => (string) $refund->payment_id,
                'amount_minor' => (int) $refund->amount_minor,
                'currency' => $refund->currency,
                'reason' => $refund->reason,
                'provider_reference' => $refund->provider_reference,
                'refunded_at' => $refund->refunded_at?->toIso8601String(),
            ],
            'payment' => [
                'id' => (string) $payment->id,
                'amount_minor' => $payment->amountMinor(),
                'refunded_minor' => $payment->refundedMinor(),
                'net_minor' => $payment->netMinor(),
            ],
            'enrollment' => $enrollment === null ? null : [
                'id' => (string) $enrollment['id'],
                'total_price' => (float) $enrollment['total_price'],
                'amount_paid' => (float) $enrollment['amount_paid'],
                'balance_due' => (float) $enrollment['balance_due'],
                'payment_status' => $enrollment['payment_status'],
            ],
            'message' => 'The refund was recorded. The balance and installments were updated. Nothing was sent to the payment provider.',
        ], 201);
    }

    private function listing(ListPaymentsRequest $request): JsonResponse
    {
        $filtered = PaymentQuery::filtered($request);
        // Totals first: they cover the whole filtered set and need the query before paging is applied.
        $totals = PaymentQuery::totals($filtered);
        $page = PaymentQuery::page($filtered, $request)->paginate(Listing::perPage($request));
        // Which installment each shown payment settled, worked out for the page only.
        $settled = $this->installments->settledBy($page->items());
        foreach ($page->items() as $payment) {
            $payment->setRelation('settles', collect($settled[(string) $payment->id] ?? []));
        }

        return response()->json(Listing::respond($page, PaymentResource::class, ['totals' => $totals]));
    }
}
