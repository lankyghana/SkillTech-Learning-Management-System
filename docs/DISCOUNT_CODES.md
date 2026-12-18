# Discount codes

A code takes a percentage or a fixed amount off a course's price when a **student first enrols and pays in full**. Free courses are separate (`courses.is_free`, `POST /api/enrollment/free`).

## Rules

- Codes apply only to `payment_type = full`, and only when the student has no enrolment in the course yet. Balance and enrolment-fee payments refuse a code (`DISCOUNT_FULL_PAYMENT_ONLY`, `DISCOUNT_NOT_APPLICABLE`).
- The server works out every amount (`App\Services\Discounts\DiscountPricing`). The client sends only a code. The same rules answer the quote, the payment and the free enrolment.
- One use per student per code, whatever the overall limit. Optional total limit, start and expiry, and an optional list of courses.
- A percentage is rounded down to a whole minor unit. A fixed discount applies only to courses in its own currency and is clamped to the price: a larger one makes the course free for that student.
- Unknown, switched-off and not-yet-started codes get the same answer (`DISCOUNT_INVALID`).
- Codes are never deleted, only deactivated. After a code is used (or held by a payment in progress) its type and value cannot change.

## Lifecycle of a use (`discount_redemptions`)

1. **Reserved** when a payment starts (`PaymentInitiation::record`), for 60 minutes (`DiscountPricing::RESERVATION_MINUTES`). Counts against the limits while in time.
2. **Redeemed** when the payment is confirmed and the enrolment is created (`PaymentFulfillment`). The enrolment's agreed total is the discounted total, taken from `payments.agreed_total_minor`.
3. **Released** when the payment fails, or is replaced by a new one.

A payment confirmed after its reservation lapsed is honoured (the student paid that price) and flagged to an administrator (`PriceContext::DISCOUNT_HONOURED_LATE`) when the code has since reached its limit.

A code that takes the whole price off enrols the student through `FreeEnrollment` with no payment row, redeemed in the same transaction (`enrollment.discount_enrolled`).

## Locking

Student, intent, platform currency, course (shared), **then the code row (exclusive)**, then payment and enrolment rows. The code is read with `lockForUpdate` and its uses counted under that lock, so two requests for the last use cannot both succeed. An administrator editing a code locks only that row. `tests/Concurrency/DiscountCodeConcurrencyTest.php` exercises it on MySQL (written, not yet run: it needs a disposable `*_concurrency_test` database).

## Installment plans

A discounted enrolment's total is below the plan's, so `InstallmentPlans::generateForNewEnrollment(scaleToTotal: true)` scales each installment down in proportion (rounded down, the last takes the remainder; an installment scaled to nothing is left out). Audited with `scaled_to_minor`.

## History

A redemption copies the code text, the original total, the discount and the final total. Editing or deactivating a code, or changing the course price, never changes it, and payments keep their own amount and agreed total.

## Migration

`2026_12_18_000002_create_discount_code_tables.php` — new tables only. Proposed for review; not run on any shared or production database.

## Tests

`tests/Feature/DiscountCheckoutTest.php`, `tests/Feature/Admin/DiscountCodeManagementTest.php`, `src/__tests__/pages/onboarding/SelectCourse.test.tsx`, `src/__tests__/pages/admin/DiscountCodes.test.tsx`. `tests/Concurrency/DiscountCodeConcurrencyTest.php` covers the last-use race and is skipped unless `CONCURRENCY_DB_DATABASE` is set.
