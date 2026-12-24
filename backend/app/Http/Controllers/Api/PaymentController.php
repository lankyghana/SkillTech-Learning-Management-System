<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\StudentPaymentResource;
use App\Models\Payment;
use App\Models\User;
use App\Services\Admin\PaymentInstallments;
use App\Services\Payments\PaymentInitiation;
use App\Services\Payments\PaymentRefusal;
use App\Services\Payments\PaymentVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Payment listings, and the two public payment routes. Starting and confirming a payment are
 * services (#99): this controller reads the request, calls them and turns what they return into
 * a response.
 */
class PaymentController extends Controller
{
    /**
     * The signed-in student's own payment history (#50): date, amount, status, reference and the
     * installment each payment settled. Only the caller's payments; there is no student id to pass.
     * Readable while a course is paused (financial.read.self is never restricted).
     */
    public function studentIndex(Request $request, PaymentInstallments $installments)
    {
        $payments = Payment::query()
            ->withRefunded()
            ->with('course:id,title')
            ->where('student_id', $request->user()->id)
            ->latest()
            ->latest('id')
            ->get();

        // The same installment split the administrators' per-student history shows (#38).
        $settled = $installments->settledBy($payments);
        foreach ($payments as $payment) {
            $payment->setRelation('settles', collect($settled[(string) $payment->id] ?? []));
        }

        return response()->json(StudentPaymentResource::collection($payments)->resolve($request));
    }

    public function initiate(Request $request, PaymentInitiation $initiation)
    {
        $validated = $request->validate([
            'enrollment_intent_id' => 'nullable|uuid|exists:enrollment_intents,id',
            'course_id' => 'required|uuid',
            'payment_type' => 'nullable|in:enrollment_fee,full,balance',
            'discount_code' => 'nullable|string|max:60',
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
