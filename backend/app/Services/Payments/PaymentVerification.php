<?php

namespace App\Services\Payments;

use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\User;
use App\Support\Payments\GatewayUnavailableException;
use App\Support\Payments\PaymentSettlement;
use App\Support\SignInSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * Confirming a payment when the payer comes back from checkout (#99).
 *
 * The provider, not the browser, says whether the payment succeeded: {@see PaymentSettlement}
 * asks it and records the result, the same way the provider's own notification does.
 *
 * Who may ask: the signed-in payer, or a guest holding the one-time state the redirect carried
 * (or, for a payment made before that state existed, proof of the enrolment intent). A guest's
 * link signs them in at most once.
 *
 * It refuses by returning a {@see PaymentRefusal}; a caller who may not ask at all is refused with
 * an {@see AuthorizationException}.
 */
class PaymentVerification
{
    /**
     * @param  array{reference: string, state?: ?string, enrollment_intent_id?: ?string}  $validated
     * @return PaymentRefusal|array{user: User, token: ?string, course: array{id: string, start_date: ?string}}
     *
     * @throws AuthorizationException
     */
    public function verify(array $validated, ?User $authUser): PaymentRefusal|array
    {
        $reference = $validated['reference'];

        $payment = PaymentSettlement::findByReference($reference);

        if (! $payment) {
            throw new AuthorizationException;
        }

        if ($refusal = $this->authorise($payment, $validated, $authUser)) {
            return $refusal;
        }

        if ($refusal = $this->settle($payment, $reference)) {
            return $refusal;
        }

        $user = User::query()->find($payment->student_id);
        if (! $user || ! $user->isStudent()) {
            throw new AuthorizationException;
        }

        $course = Course::query()->find($payment->course_id);
        if (! $course) {
            return PaymentRefusal::of(404, ['message' => 'Course not found for payment.']);
        }

        $token = $this->claimLink($payment, $user, $authUser);
        if ($token instanceof PaymentRefusal) {
            return $token;
        }

        return [
            'user' => $user,
            'token' => $token,
            'course' => [
                'id' => (string) $course->id,
                'start_date' => $course->start_date ? $course->start_date->toISOString() : null,
            ],
        ];
    }

    /**
     * Ownership and anti-token-minting guard. The route is public, so the Sanctum guard was asked
     * explicitly for the signed-in owner.
     *
     * @throws AuthorizationException
     */
    private function authorise(Payment $payment, array $validated, ?User $authUser): ?PaymentRefusal
    {
        if ($authUser) {
            if ((int) $authUser->id !== (int) $payment->student_id) {
                return PaymentRefusal::accountMismatch();
            }

            if (! $authUser->isStudent()) {
                throw new AuthorizationException;
            }

            return null;
        }

        return empty($payment->verify_token_hash)
            ? $this->authoriseByIntent($payment, $validated)
            : $this->authoriseByState($payment, (string) ($validated['state'] ?? ''));
    }

    /**
     * New flow: require the state token and make sure it is not reused.
     *
     * @throws AuthorizationException
     */
    private function authoriseByState(Payment $payment, string $state): ?PaymentRefusal
    {
        if ($state === '' || ! hash_equals((string) $payment->verify_token_hash, hash('sha256', $state))) {
            throw new AuthorizationException;
        }

        return empty($payment->verify_token_used_at) ? null : $this->linkUsed();
    }

    /**
     * Legacy fallback: allow verification only if the caller proves knowledge of the enrollment
     * intent.
     *
     * @throws AuthorizationException
     */
    private function authoriseByIntent(Payment $payment, array $validated): ?PaymentRefusal
    {
        $intentId = (string) ($validated['enrollment_intent_id'] ?? '');
        if ($intentId === '') {
            throw new AuthorizationException;
        }

        /** @var EnrollmentIntent $intent */
        $intent = EnrollmentIntent::query()->findOrFail($intentId);
        $intentMatches = (int) $intent->user_id === (int) $payment->student_id && (string) $intent->reference === (string) $validated['reference'];
        if (! $intentMatches) {
            throw new AuthorizationException;
        }

        return null;
    }

    /** Asks the provider and records the answer. Null when the payment succeeded. */
    private function settle(Payment $payment, string $reference): ?PaymentRefusal
    {
        try {
            $outcome = PaymentSettlement::settle($payment, $reference);
        } catch (GatewayUnavailableException $e) {
            return PaymentRefusal::of(502, ['message' => $e->getMessage()]);
        } catch (QueryException $e) {
            // QueryException extends RuntimeException: do not report database errors as gateway errors.
            throw $e;
        } catch (RuntimeException $e) {
            return PaymentRefusal::of(501, ['message' => $e->getMessage()]);
        }

        if ($outcome === PaymentSettlement::SUCCESSFUL) {
            return null;
        }

        return PaymentRefusal::of(402, match ($outcome) {
            PaymentSettlement::PENDING => [
                'message' => 'Payment has not been completed yet.',
                'code' => 'PAYMENT_PENDING',
            ],
            PaymentSettlement::AMOUNT_MISMATCH => ['message' => 'Payment amount mismatch.'],
            PaymentSettlement::CURRENCY_MISMATCH => ['message' => 'Payment currency mismatch.'],
            default => ['message' => 'Payment verification failed.'],
        });
    }

    /**
     * The redirect link signs a guest in at most once. Claiming it with one conditional update
     * stops two concurrent requests from both receiving a token. A signed-in owner also consumes
     * the link, because it is no longer needed.
     *
     * Only a guest is given a new token, and only an active student: null if the account was closed
     * in the meantime (paid, but not signed in).
     */
    private function claimLink(Payment $payment, User $user, ?User $authUser): PaymentRefusal|string|null
    {
        $claimed = Payment::query()
            ->whereKey($payment->getKey())
            ->whereNull('verify_token_used_at')
            ->update(['verify_token_used_at' => now()]);

        if ($authUser) {
            return null;
        }

        if (! $claimed) {
            return $this->linkUsed();
        }

        return $user->isStudent() && $user->status === 'active' ? SignInSession::issue($user) : null;
    }

    private function linkUsed(): PaymentRefusal
    {
        return PaymentRefusal::of(409, [
            'code' => 'VERIFY_LINK_USED',
            'message' => 'This verification link was already used. Please log in to continue.',
        ]);
    }
}
