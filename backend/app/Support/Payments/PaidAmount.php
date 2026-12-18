<?php

namespace App\Support\Payments;

use App\Models\Course;
use App\Models\Payment;
use App\Support\Currency;

/**
 * What a student has paid for a course: successful payments in the course's own currency only,
 * less any refunds recorded against them (#44).
 *
 * Payments in any other currency are left out, never converted and never added in. A balance is a
 * comparison between a price and payments, which only means something in one currency. The
 * payment being settled and the administrator's enrol action both use this, so an enrolment's
 * recorded balance and the installment schedule (which also counts one currency) agree.
 */
final class PaidAmount
{
    /**
     * @param  ?string  $fallbackCurrency  used only when neither the course nor the platform has a currency
     * @param  ?string  $platformCurrency  the platform currency, when the caller has just read it under
     *                                     PlatformCurrencyLock ('' for none); null reads the cached setting
     * @return float the amount in major units, exact to two decimals
     */
    public static function forCourse(int|string $studentId, Course $course, ?string $fallbackCurrency = null, ?string $platformCurrency = null): float
    {
        return self::minorForCourse($studentId, $course, $fallbackCurrency, $platformCurrency) / 100;
    }

    public static function currencyFor(Course $course, ?string $fallbackCurrency = null, ?string $platformCurrency = null): string
    {
        $priced = $platformCurrency === null
            ? Currency::forCourse($course->currency)
            : (Currency::normalize($course->currency) ?? Currency::normalize($platformCurrency) ?? '');

        return $priced ?: (string) Currency::normalize($fallbackCurrency);
    }

    public static function minorForCourse(int|string $studentId, Course $course, ?string $fallbackCurrency = null, ?string $platformCurrency = null): int
    {
        $currency = self::currencyFor($course, $fallbackCurrency, $platformCurrency);

        return (int) Payment::query()
            ->withRefunded()
            ->where('student_id', $studentId)
            ->where('course_id', $course->getKey())
            ->where('status', Payment::SUCCESSFUL)
            ->get(['id', 'amount', 'currency'])
            // A payment recorded without a currency predates currencies and was in the course's.
            ->filter(fn (Payment $payment) => Currency::normalize($payment->currency) === null || Currency::normalize($payment->currency) === $currency)
            // Refunds recorded against a payment are no longer paid (#44).
            ->sum(fn (Payment $payment) => max(0, (int) round(((float) $payment->amount) * 100) - $payment->refundedMinor()));
    }
}
