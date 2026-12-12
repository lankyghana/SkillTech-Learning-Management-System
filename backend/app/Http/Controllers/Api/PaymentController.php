<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\PaymentInitiation;
use App\Services\Payments\PaymentRefusal;
use App\Services\Payments\PaymentVerification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Payment listings, and the two public payment routes. Starting and confirming a payment are
 * services (#99): this controller reads the request, calls them and turns what they return into
 * a response.
 */
class PaymentController extends Controller
{
    public function index(Request $request)
    {
        // Payments are admin-only for this management view.
        if (! $request->user() || ! $request->user()->isAdmin()) {
            throw new AuthorizationException;
        }

        $limit = (int) $request->query('limit', 100);
        $limit = max(1, min($limit, 500));

        $query = Payment::query()->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $payments = $query->limit($limit)->get();

        return response()->json([
            'data' => $payments,
        ]);
    }

    public function studentIndex(Request $request)
    {
        $payments = Payment::query()
            ->where('student_id', $request->user()->id)
            ->latest()
            ->get([
                'id',
                'course_id',
                'amount',
                'currency',
                'status',
                'payment_type',
                'created_at',
            ]);

        return response()->json($payments);
    }

    public function initiate(Request $request, PaymentInitiation $initiation)
    {
        $validated = $request->validate([
            'enrollment_intent_id' => 'nullable|uuid|exists:enrollment_intents,id',
            'course_id' => 'required|uuid',
            'payment_type' => 'nullable|in:enrollment_fee,full,balance',
        ]);

        // This route is public (guest checkout uses an enrollment intent), so the default guard
        // does not read bearer tokens: the Sanctum guard has to be asked explicitly.
        /** @var User|null $authUser */
        $authUser = $request->user('sanctum');

        return $this->respond($initiation->start($validated, $authUser, $request->headers->get('Origin')));
    }

    public function verify(Request $request, PaymentVerification $verification)
    {
        $validated = $request->validate([
            'reference' => 'required|string|max:255',
            'state' => 'nullable|string|max:255',
            'enrollment_intent_id' => 'nullable|uuid|exists:enrollment_intents,id',
        ]);

        // Public route: ask the Sanctum guard explicitly so a signed-in owner is recognised.
        /** @var User|null $authUser */
        $authUser = $request->user('sanctum');

        return $this->respond($verification->verify($validated, $authUser));
    }

    /** A refusal with its own status, anything else as the 200 answer. */
    private function respond(PaymentRefusal|array $result): JsonResponse
    {
        return $result instanceof PaymentRefusal ? $result->toResponse() : response()->json($result);
    }
}
