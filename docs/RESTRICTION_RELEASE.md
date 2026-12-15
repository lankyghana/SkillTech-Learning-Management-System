# Automatic release of restrictions (#48)

A student who has met the condition that lifts a restriction gets their access back without an administrator, straight after the payment is confirmed. The release is recorded with what caused it.

## What lifts what

| Restriction | Released when | Released by |
| --- | --- | --- |
| **Overdue balance** (the course is paused because the balance is unpaid and the payment deadline has passed) | The whole outstanding balance is paid: `balance_due` reaches 0. A part payment does not lift it. | Nothing to release. It is worked out from the deadline on every request (`EnrollmentAccessService::isOverdue`), so paying lifts it at once. The release is **recorded** (see Audit). |
| **Restriction record** with condition `overdue_settled` | No installment of the enrolment is overdue under the rule in [OVERDUE_DETECTION.md](./OVERDUE_DETECTION.md), counting what has been paid. An installment an administrator waived counts as settled. | `RestrictionRelease`. |
| **Restriction record** with condition `fully_settled` | The enrolment's balance is 0 and it has a recorded price. | `RestrictionRelease`. |
| **Restriction record** with condition `admin_only`, any **account-wide** restriction, an **administrator's hold** (`enrollments.access_locked`) | Only an administrator lifts these. | A payment never does. |

A **withdrawn** enrolment is never released here, whatever is paid: only an administrator brings one back.

## When it runs

1. **Straight after a confirmed payment**, however the confirmation arrived: the student coming back from checkout, the provider's notification, or an administrator's re-check. It runs after the payment is saved and committed, so a failure in it is reported and never affects the payment.
2. **Hourly, as a backstop** (`restrictions:release-satisfied`, scheduled with `call()` like the other jobs, so it needs the server's cron to run `php artisan schedule:run` every minute). It catches what no payment changes, for example an installment an administrator waived. `--dry-run` prints how many restrictions it would release and releases none.

Both are safe to repeat: a restriction that is already released is never released again, and a second run changes nothing.

## What a release changes

Only the restriction record: it gets `released_at`, `release_type = condition_met`, no `released_by` (the system), and a `release_note` that names the trigger, for example "Released automatically: no installment is overdue after payment `<reference>` was confirmed." The record is kept.

It never writes `enrollments.access_locked`. That flag is an administrator's hold and payments never change it, so a hold that is still in force keeps the course paused after the balance is paid. The student sees `ACCESS_RESTRICTED` (not `OUTSTANDING_BALANCE`) and is not asked to pay. Nothing the student owns is touched: enrolment, submissions, grades and payment history stay as they were.

Every function the restriction paused comes back together, because they all read one decision (`CourseAccess::contentAccess` / `EnrollmentAccessService`). The tests check the course page, the resources and the sessions.

## Audit

Every release is an `restriction.released` entry with no actor (the system) and the student as the subject.

| Released | `target_type` | `after.release_trigger` |
| --- | --- | --- |
| A restriction record | `restriction` | `trigger` (`payment_confirmed` or `scheduled_check`) and, for a payment, `payment_id` |
| An overdue balance, lifted by a payment | `enrollment` | the same; `context.restriction_reason` is `overdue_balance`, and `context.still_restricted_by` lists `admin_hold` when a hold keeps the course paused |

A payment that does not lift an overdue balance (a part payment, or a course that was never overdue) writes no entry.

## For #47 (applying restrictions automatically)

- Create the record through the `Restriction` model (it audits `restriction.applied`), with `release_condition` set to `overdue_settled` or `fully_settled`. `RestrictionRelease` then releases it with no further work.
- **Enforce an automatic restriction through its active record, not through `enrollments.access_locked`.** The flag is the administrator's hold, and releasing never clears it. The place to read active records is the installment eligibility seam in `EnrollmentAccessService` (`InstallmentEligibilityContract`, today `NoInstallmentRestrictions`).
- A restriction with a new release condition needs a case in `RestrictionRelease::conditionMet()` and an entry in `RestrictionRelease::AUTOMATIC`.

## Not covered

- Releasing when an administrator changes a balance or waives an installment is left to the hourly check: there is no hook on those screens.
- The student is not sent a message when access returns. The restrictions screen and the course simply stop being paused.
- Restrictions that are not applied yet: nothing creates an `overdue_installment` record today (#47), so the record-based release is exercised by tests and ready for it. The overdue-balance release described above is live.

## Tests

`backend/tests/Feature/RestrictionReleaseTest.php`, including the end-to-end case: paused for an overdue balance, the checkout started and confirmed, every function available again with no scheduler run, the release audited with the payment.
