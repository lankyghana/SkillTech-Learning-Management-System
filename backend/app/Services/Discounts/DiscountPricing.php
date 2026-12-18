<?php

namespace App\Services\Discounts;

use App\Models\Course;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\User;

/**
 * Whether a discount code may be used by a student for a course, and what it takes off.
 *
 * The server is the only place a discount is worked out: the client sends a code, never an amount.
 * The same rules answer the quote, the payment and the free enrolment.
 *
 * Call with $lock = true inside the transaction that will reserve or redeem the code. The code's
 * row is then locked exclusively, and the uses counted are those at that moment, so two requests
 * for the last use cannot both succeed. In the lock order of CourseLock it comes after the course.
 */
class DiscountPricing
{
    /** How long a started payment holds a use of a code. */
    public const RESERVATION_MINUTES = 60;

    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($code)) ?? '');
    }

    /** False until the migration has run, so checkout works on either side of it. */
    public static function supported(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('discount_codes')
            && \Illuminate\Support\Facades\Schema::hasTable('discount_redemptions');
    }

    public function evaluate(string $codeText, User $student, Course $course, int $totalMinor, string $currency, bool $lock = false): DiscountApplication|DiscountRefusal
    {
        if (! self::supported()) {
            return DiscountRefusal::invalid();
        }

        $query = DiscountCode::query()->where('code', self::normalize($codeText));
        $code = ($lock ? $query->lockForUpdate() : $query)->first();

        if (! $code || ! $code->active || ($code->starts_at && $code->starts_at->isFuture())) {
            return DiscountRefusal::invalid();
        }

        if ($code->expires_at && $code->expires_at->isPast()) {
            return new DiscountRefusal(DiscountRefusal::EXPIRED, 'This discount code has expired.');
        }

        if ($course->is_free || $totalMinor <= 0) {
            return new DiscountRefusal(DiscountRefusal::NOT_APPLICABLE, 'A discount cannot be applied to this course.');
        }

        if (! $code->all_courses && ! $code->courses()->whereKey($course->getKey())->exists()) {
            return new DiscountRefusal(DiscountRefusal::NOT_FOR_COURSE, 'This discount code does not apply to this course.');
        }

        if ($code->type === DiscountCode::FIXED && strtoupper((string) $code->currency) !== strtoupper($currency)) {
            return new DiscountRefusal(DiscountRefusal::CURRENCY_MISMATCH, 'This discount code cannot be used for a course priced in ' . strtoupper($currency) . '.');
        }

        // A student's own unfinished reservation for this course is about to be replaced by the
        // payment being started, so it does not count against them or the code.
        $counted = fn () => $code->redemptions()->where(function ($q) use ($student, $course) {
            $q->where('status', DiscountRedemption::REDEEMED)
                ->orWhere(function ($q) use ($student, $course) {
                    $q->where('status', DiscountRedemption::RESERVED)
                        ->where('reserved_until', '>', now())
                        ->whereNot(fn ($own) => $own->where('student_id', $student->getKey())->where('course_id', (string) $course->getKey()));
                });
        });

        if ($counted()->where('student_id', $student->getKey())->exists()) {
            return new DiscountRefusal(DiscountRefusal::ALREADY_USED, 'You have already used this discount code.');
        }

        if ($code->max_uses !== null && $counted()->count() >= $code->max_uses) {
            return new DiscountRefusal(DiscountRefusal::EXHAUSTED, 'This discount code has been used the maximum number of times.');
        }

        $discount = $code->type === DiscountCode::PERCENT
            ? intdiv($totalMinor * (int) $code->percent_bp, 10000)
            : min((int) $code->amount_minor, $totalMinor);
        $discount = max(0, min($discount, $totalMinor));

        return new DiscountApplication($code, $totalMinor, $discount, $totalMinor - $discount, strtoupper($currency));
    }
}
