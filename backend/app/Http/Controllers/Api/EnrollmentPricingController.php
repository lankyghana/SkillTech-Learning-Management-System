<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\User;
use App\Models\Setting;
use App\Services\Discounts\DiscountApplication;
use App\Services\Discounts\DiscountPricing;
use App\Services\Discounts\DiscountRefusal;
use App\Support\Currency;
use Illuminate\Http\Request;

class EnrollmentPricingController extends Controller
{
    public function quote(Request $request)
    {
        $validated = $request->validate([
            'enrollment_intent_id' => 'required|uuid|exists:enrollment_intents,id',
            'course_id' => 'required|uuid|exists:courses,id',
            'discount_code' => 'nullable|string|max:60',
        ]);

        /** @var EnrollmentIntent $intent */
        $intent = EnrollmentIntent::query()->findOrFail($validated['enrollment_intent_id']);

        /** @var Course $course */
        $course = Course::query()->findOrFail($validated['course_id']);

        $defaultCurrency = Currency::platform();
        $currency = Currency::normalize((string) ($course->currency ?: $defaultCurrency)) ?: $defaultCurrency;

        // A free course has nothing to pay, whatever its stored price or the enrolment fee.
        $isFree = (bool) $course->is_free;
        $totalPrice = $isFree ? 0.0 : (float) $course->price;

        $enrollmentFeeRaw = Setting::getValue('enrollment_fee', '0');
        $enrollmentFee = max(0.0, (float) $enrollmentFeeRaw);
        $enrollmentFee = min($enrollmentFee, $totalPrice);

        $balanceDue = max(0.0, $totalPrice - $enrollmentFee);

        // A code is checked by the same rules as the payment and the free enrolment, and only worked
        // out here for display: nothing is reserved, and the payment works it out again.
        $discount = null;
        $original = $totalPrice;
        if (! empty($validated['discount_code'])) {
            $student = User::query()->find($intent->user_id);
            $discount = $student
                ? app(DiscountPricing::class)->evaluate($validated['discount_code'], $student, $course, (int) round($totalPrice * 100), $currency)
                : DiscountRefusal::invalid();
            if ($discount instanceof DiscountRefusal) {
                return response()->json($discount->body(), 422);
            }
            $totalPrice = $discount->finalMinor / 100;
            $enrollmentFee = min($enrollmentFee, $totalPrice);
            $balanceDue = max(0.0, $totalPrice - $enrollmentFee);
        }

        return response()->json([
            'enrollment_intent_id' => (string) $intent->id,
            'course_id' => (string) $course->id,
            'currency' => $currency,
            'is_free' => $isFree,
            'original_total' => $original,
            'discount' => $discount instanceof DiscountApplication ? [
                'code' => $discount->code->code,
                'amount' => $discount->discountMinor / 100,
                'covers_total' => $discount->finalMinor <= 0,
            ] : null,
            // What is paid at once with a code, which applies to a full payment only.
            'payable_now' => $totalPrice,
            'total_price' => $totalPrice,
            'enrollment_fee' => $enrollmentFee,
            'balance_due' => $balanceDue,
            'start_date' => $course->start_date ? $course->start_date->toISOString() : null,
        ]);
    }
}
