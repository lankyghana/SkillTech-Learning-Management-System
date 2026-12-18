# Payment Model: Installment Plans, Transactions and Restriction Records

**Issue:** #18 (DATA-05) Model installment plans, payment transactions and restriction records
**Owner:** Dadzie15 (Member 7, Database)
**Date:** 6 December 2026
**Design:** `docs/database/DB_DESIGN.md` §6 and §7
**Builds on:** the team's `2026_12_01_100002` (`payments.verified_at`), `100003` (installment plans, plan items, student schedules) and `100004` (payment reviews). #18 keeps those as they are and adds what the issue still needs.
**Unblocks:** #42, #43, #44, #47, #33

## 1. The model

```mermaid
erDiagram
    courses ||--o{ installment_plans : "has"
    installment_plans ||--|{ installment_plan_items : "periods"
    installment_plans ||--o{ student_installments : "issued from"
    enrollments ||--o{ student_installments : "schedule"
    enrollments ||--o{ payments : "enrollment_id (new)"
    payments ||--o{ payment_reviews : "verification"
    payments ||--o{ payment_allocations : "pays (new)"
    student_installments ||--o{ payment_allocations : "paid by (new)"
    users ||--o{ restrictions : "user_id (new)"
    enrollments |o--o{ restrictions : "enrollment_id"
    student_installments |o--o{ restrictions : "cause"
```

| Table | Status | What it holds |
|---|---|---|
| `installment_plans` | Team (`100003`) | Plan per course: total, currency, `installment_count`, **`grace_days`**, status, version |
| `installment_plan_items` | Team | The installment periods: `sequence`, `amount_minor`, `due_on` |
| `student_installments` | Team + **`status` added** | The student's schedule: amount due, due date, `grace_ends_on`, plan version, and now `status` (`upcoming`, `due`, `overdue`, `paid`, `waived`, `superseded`) |
| `payments` | Existing + **`enrollment_id` added**, later **`agreed_total_minor`** (section 7) | Transactions; verification state = `status`, `verified_at` and `payment_reviews` |
| `payment_reviews` | Team (`100004`) | Admin verification decisions |
| `payment_allocations` | **New** | Which installment each payment paid, and how much. Append-only; corrections are negative rows with `reverses_id` |
| `restrictions` | **New** | Restriction records with history (section 4) |

Migrations: `2026_12_06_000001` to `000006`. No existing column is changed or removed.

## 2. How the acceptance criteria are met

| #18 criterion | How |
|---|---|
| Installment plan, installment period, student schedule, transaction and restriction tables exist and are migrated | `installment_plans`, `installment_plan_items`, `student_installments` (team), `payments` + `payment_allocations`, `restrictions` |
| Grace period is configurable and stored against the plan | `installment_plans.grace_days` (team). Copied to each schedule row as `grace_ends_on` when issued, so later plan edits don't move an issued deadline |
| An outstanding balance can be derived for any student from the schema alone | Query in section 3, run on rehearsal data and matched against the model method |
| Restriction records preserve full history and support override and release with attribution | Rows are released, never deleted (`restrict` FKs); `restricted_by`, `released_by`, `release_type` (`admin_override` / `condition_met`), `release_condition`, notes (section 4) |
| FR: schedule records amount due, amount paid, due date and status | `amount_minor`, paid = `SUM(payment_allocations.amount_minor)`, `due_on`, `status` |
| FR: a restriction never deletes enrolment, submission, grade or payment history | A restriction is its own row; enrolments, payments and allocations it points at are `restrict` on delete (tested) |
| Tech: money never floating point | All new money columns are integer minor units (`amount_minor`). Older columns are `decimal(10,2)`, which is exact. See section 5 for the one `float` cast left in code |

## 3. Outstanding balance from the schema alone

Per enrolment: if it has a current schedule, the unpaid part of each current installment; otherwise the course fee less successful payments. Per student, sum over their enrolments.

```sql
SELECT e.student_id,
       SUM(CASE WHEN EXISTS (SELECT 1 FROM student_installments si
                             WHERE si.enrollment_id = e.id AND si.superseded_at IS NULL)
           THEN (SELECT COALESCE(SUM(GREATEST(si.amount_minor -
                        (SELECT COALESCE(SUM(pa.amount_minor), 0) FROM payment_allocations pa
                         WHERE pa.student_installment_id = si.id), 0)), 0)
                 FROM student_installments si
                 WHERE si.enrollment_id = e.id AND si.superseded_at IS NULL
                   AND si.status NOT IN ('waived', 'superseded'))
           ELSE GREATEST(ROUND(e.total_price * 100) -
                 (SELECT COALESCE(SUM(COALESCE(p.amount_minor, ROUND(p.amount * 100))), 0)
                  FROM payments p WHERE p.enrollment_id = e.id AND p.status = 'successful'), 0)
       END) AS outstanding_minor
FROM enrollments e
GROUP BY e.student_id;
```

In code: `$enrollment->outstandingMinor()`, `$installment->paidMinor()` and `outstandingMinor()`.

## 4. Restriction records

| Column | Meaning |
|---|---|
| `user_id`, `scope` (`account`/`enrollment`), `enrollment_id` | Who and what is restricted |
| `reason` (`overdue_installment`, `manual`, `policy`, `legacy_flag`), `student_installment_id`, `note` | The cause |
| `restricted_at`, `restricted_by` | When it was applied, and the admin who applied it (empty = the system) |
| `release_condition` (`overdue_settled`, `fully_settled`, `admin_only`) | What releases it |
| `released_at`, `released_by`, `release_type`, `release_note` | When and how it ended. An admin override sets `released_by` and `admin_override` |

Active = `released_at` empty. `users.status` and `enrollments.access_locked` remain the flags the app checks; whoever sets or clears a flag (#33, #47) also writes or releases a row here. Existing flags were recorded by `000002` as `legacy_flag` rows.

## 5. Decisions and follow-ups

1. **Paid amounts are stored as allocations.** The team's code works out what is paid from successful payments. The issue asks for payments linked to installments, so `payment_allocations` records it. `000005` filled it for existing schedules: successful payments, oldest first, fill current installments in sequence order; anything left over stays unallocated. **#44 must write an allocation when it confirms a payment**, and the schedule screen should then read allocations.
2. **Installment status is stored** and must be kept current: #44 sets `paid`, the nightly job (#46/#47) moves rows to `due` and `overdue`.
3. **Plans stay per course,** as the team built them. Per-cohort plans and due-date offsets from `DB_DESIGN.md` §6.1 are not added; raise them with #42 if needed.
4. **`Payment` still casts `amount` as `float`.** Storage is exact; the cast is in the code. Changing it alters the API's JSON, so it is left to #44.
5. **No ledger table** in #18. Allocations plus payments cover the acceptance criteria; a ledger can come with refunds and reversals.
6. **Schedules are generated with the enrolment** since #43 (no schema change). A replaced row now gets status `superseded` as well as `superseded_at`; other stored statuses still wait for #44 and #46. One current schedule per enrolment is held by the student row lock, not by a constraint: see `docs/implementation/PHASE_3_INSTALLMENT_SCHEDULES.md`.

## 6. Migration safety (#20)

| Migration | Class | Notes |
|---|---|---|
| `000001` restrictions, `000004` payment_allocations | Safe | New tables |
| `000002` backfill restrictions from flags | Data-changing (insert only) | Flags unchanged. Idempotent; stops if a locked enrolment has no record |
| `000003` payments.enrollment_id | Data-changing (fills new column) | From `enrollments.payment_id`, then the unique (student, course) pair. Amounts untouched |
| `000005` backfill payment allocations | Data-changing (insert only) | Only for enrolments with a schedule; idempotent; `down()` removes only `backfill` rows |
| `000006` student_installments.status | Data-changing (fills new column) | Derived from stored dates and allocations |

The PR needs **qd-required**. **Rehearsal (6 Dec 2026, cloud, MariaDB 10.11):** all 37 migrations from 2026 onwards: migrate, roll back 37 and migrate again compared equal. A second run with schedules, locked enrolments and suspended users checked every backfill. Evidence: `rehearsals/2026-12-06-18-mariadb-cloud.txt`.

## 7. The price a payment was started against (2026-12-07)

Added after #18 for the course pricing policy (`docs/implementation/PHASE_3_COURSE_PRICING_POLICY_DECISION.md`, decided by Member 5 because Member 1 was unavailable). **Proposed for the database owner's review; not run on any shared or production database.**

| Migration | Class | Notes |
|---|---|---|
| `2026_12_07_000005` payments.agreed_total_minor | Safe | Nullable unsigned integer, in the minor units of the payment's own currency. No backfill: what an older payment was started against was never stored (R5, never guess). `down()` drops the column and the recorded totals with it |

Written once, when the payment is started. Read at settlement to price an enrolment the payment creates. It is not part of the balance: a balance is still the enrolment's `total_price` less successful payments.

## 8. When the provider's amount or currency differs (#45)

No schema change. `payments.amount_minor` and `payments.currency` keep what was expected.

| Provider reports | `payments.status` | Counted in the balance |
|---|---|---|
| Less than expected, or another currency | `failed` | Nothing |
| More than expected | `successful` | The expected amount only. The excess is not credited, allocated or refunded automatically |

What the provider reported is stored in the `payment.verification_mismatch` audit entry (`security_audit_logs`), with a `flagged` row in `payment_reviews`. For Paystack, the provider response is also kept in `payments.paystack_response`. Behaviour and responses: `docs/API.md`.

## 7. Confirmed payments, credit and refunds (#44)

**Allocation rule.** Successful payments of the enrolment's student for its course, in the schedule's currency, oldest first (`verified_at`, else `created_at`, then id), each less any refund recorded against it, fill the current installments in sequence order. A payment that does not match an installment amount simply spills into the next one. The same rule is used by `InstallmentSchedule::allocate()`, `PaymentInstallments` and `PaymentAllocator`, so the screens and the stored record agree.

**Stored allocations.** `App\Services\Payments\PaymentAllocator::sync()` compares the rule's result with `payment_allocations` and appends only the difference: positive `payment` rows for money newly allocated, negative `correction` rows (with `reverses_id`) for money taken back by a refund or a replaced schedule. It runs after every confirmation, recorded refund, schedule issue and admin enrolment, under the student's payment lock, and a second run writes nothing. `php artisan payments:sync-allocations` fills allocations for payments confirmed before #44; run it once after deploying.

**Only confirmed money counts.** Pending and failed payments never touch the balance or allocations. Confirming the same reference twice recomputes the same totals and writes no new allocation.

**Overpayment = credit.** When successful payments exceed the agreed total, `balance_due` is 0, `amount_paid` keeps the real total, and the difference is credit: `credit` in `GET /api/courses/{id}/balance-summary`, `credit_enrolments` / `credit_minor` in `GET /api/admin/payments/outstanding`, and a `flagged` payment review (*Paid more than the agreed total.*). Credit is not allocated to any installment.

**Refunds** (`payment_refunds`, append-only). A refund is made in the provider's dashboard and recorded with `POST /api/admin/payments/{id}/refunds` (`amount_minor`, `reason`, optional `provider_reference`, admin only, audited as `payment.refund_recorded`). Nothing is sent to the provider and the payment row is never changed: what it still contributes is `amount - SUM(refunds)` (`Payment::netMinor()`). Recording one recomputes the enrolment's `amount_paid`, `balance_due` and `payment_status` (its agreed total never changes) and reverses the refunded money from the newest allocations. Refused: a payment that is not successful (409), more than is left of the payment (422), a provider reference already recorded (422).

**Aggregate.** The outstanding report sums `enrollments.balance_due`, which every confirmation and refund keeps current, so it always equals the sum of the individual balances (tested).
