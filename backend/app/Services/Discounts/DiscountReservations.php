<?php

namespace App\Services\Discounts;

use App\Models\Course;
use App\Models\DiscountRedemption;
use App\Models\Payment;
use App\Models\User;
use App\Support\Payments\PriceContext;
use Illuminate\Support\Collection;

/**
 * The life of a use of a code: reserved when a payment starts, redeemed when the enrolment it paid
 * for exists, released when the payment fails or is replaced. Call inside a transaction that has
 * already locked the code through {@see DiscountPricing::evaluate()}.
 */
class DiscountReservations
{
    /** A use held by a payment that has just been started. Replaces this student's earlier ones for the course. */
    public function reserve(DiscountApplication $application, User $student, Course $course, Payment $payment): DiscountRedemption
    {
        DiscountRedemption::query()
            ->where('discount_code_id', $application->code->getKey())
            ->where('student_id', $student->getKey())
            ->where('course_id', (string) $course->getKey())
            ->where('status', DiscountRedemption::RESERVED)
            ->update(['status' => DiscountRedemption::RELEASED, 'released_at' => now()]);

        return DiscountRedemption::query()->create($this->amounts($application) + [
            'discount_code_id' => $application->code->getKey(),
            'code' => $application->code->code,
            'student_id' => $student->getKey(),
            'course_id' => (string) $course->getKey(),
            'payment_id' => (string) $payment->getKey(),
            'status' => DiscountRedemption::RESERVED,
            'reserved_until' => now()->addMinutes(DiscountPricing::RESERVATION_MINUTES),
        ]);
    }

    /** The use is given back. A payment that is later confirmed anyway is handled by {@see redeemForPayment()}. */
    public function releaseForPayments(Collection|array $paymentIds): void
    {
        if (! DiscountPricing::supported()) {
            return;
        }

        DiscountRedemption::query()
            ->whereIn('payment_id', collect($paymentIds)->map(fn ($id) => (string) $id)->all())
            ->where('status', DiscountRedemption::RESERVED)
            ->update(['status' => DiscountRedemption::RELEASED, 'released_at' => now()]);
    }

    /**
     * The payment is confirmed and the enrolment exists: the use is redeemed. The student paid the
     * discounted price, so it is honoured even when the reservation had lapsed or been released and
     * the limit has been reached since; that case is flagged for an administrator.
     */
    public function redeemForPayment(Payment $payment, User $student, string $enrollmentId): ?DiscountRedemption
    {
        if (! DiscountPricing::supported()) {
            return null;
        }

        /** @var DiscountRedemption|null $redemption */
        $redemption = DiscountRedemption::query()->where('payment_id', (string) $payment->getKey())->lockForUpdate()->first();
        if (! $redemption || $redemption->status === DiscountRedemption::REDEEMED) {
            return $redemption;
        }

        $wasHeld = $redemption->status === DiscountRedemption::RESERVED && $redemption->reserved_until?->isFuture();

        if (! $wasHeld) {
            $code = \App\Models\DiscountCode::query()->whereKey($redemption->discount_code_id)->lockForUpdate()->first();
            $others = DiscountRedemption::query()
                ->where('discount_code_id', $redemption->discount_code_id)
                ->whereKeyNot($redemption->getKey())
                ->where(fn ($q) => $q->where('status', DiscountRedemption::REDEEMED)
                    ->orWhere(fn ($q) => $q->where('status', DiscountRedemption::RESERVED)->where('reserved_until', '>', now())));
            $overStudent = (clone $others)->where('student_id', $student->getKey())->exists();
            $overLimit = $code?->max_uses !== null && (clone $others)->count() >= $code->max_uses;

            if ($overStudent || $overLimit) {
                PriceContext::flag($payment, PriceContext::DISCOUNT_HONOURED_LATE,
                    'The payment was started with a discount code whose reservation had lapsed, and the code has since reached its limit or been used by this student again. The discounted price was honoured because it was paid.',
                    ['enrollment_id' => $enrollmentId, 'discount_code' => $redemption->code, 'discount_minor' => (int) $redemption->discount_minor], $student);
            }
        }

        $redemption->forceFill([
            'status' => DiscountRedemption::REDEEMED,
            'enrollment_id' => $enrollmentId,
            'redeemed_at' => now(),
            'released_at' => null,
            'reserved_until' => null,
        ])->save();

        return $redemption;
    }

    /** A use redeemed on the spot, for an enrolment the code makes free (no payment). */
    public function redeemWithoutPayment(DiscountApplication $application, User $student, Course $course, string $enrollmentId): DiscountRedemption
    {
        return DiscountRedemption::query()->create($this->amounts($application) + [
            'discount_code_id' => $application->code->getKey(),
            'code' => $application->code->code,
            'student_id' => $student->getKey(),
            'course_id' => (string) $course->getKey(),
            'enrollment_id' => $enrollmentId,
            'status' => DiscountRedemption::REDEEMED,
            'redeemed_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function amounts(DiscountApplication $application): array
    {
        return [
            'original_total_minor' => $application->originalMinor,
            'discount_minor' => $application->discountMinor,
            'final_total_minor' => $application->finalMinor,
            'currency' => $application->currency,
        ];
    }
}
