# Phase 3: Course Pricing Policy Decision

| | |
|---|---|
| **Status** | **Decided. Implemented in code, not deployed. The migration has not run on any shared or production database.** |
| **Decided by** | **Member 5 (Admin Portal backend and frontend), because Member 1 was unavailable.** Member 5 stated they are authorised to make this business decision for this implementation. |
| **Date** | 2026-12-07 |
| **Open to review by** | Member 1, on return |
| **Read by** | Backend engineers, reviewers, and whoever deploys |
| **Related** | [PHASE_3_ADMIN_PORTAL_FUNCTIONALITY_AUDIT.md](PHASE_3_ADMIN_PORTAL_FUNCTIONALITY_AUDIT.md), sections 12 and 13 |

## 1. The approved policy

1. New enrolments use the course price and currency applicable when the enrolment is created.
2. Existing enrolments retain their originally agreed total price and currency.
3. Course price increases do not automatically increase existing enrolment balances.
4. Course price decreases do not automatically decrease existing enrolment balances.
5. Payments initiated before a course price change retain their original pricing context through settlement.
6. Existing installment schedules are not silently modified by course price or installment plan changes.
7. Any adjustment to an existing student's agreed price goes through a separate, explicit and auditable administrative process.
8. Legacy enrolments with a total price of 0 are investigated. They are not automatically turned into paid or unpaid enrolments.

**How rules 1 and 5 fit together.** For an enrolment that a payment creates, "the price applicable when the enrolment is created" is the price that payment was started against.

## 2. How each rule is enforced

| Rule | Mechanism | Test (`tests/Feature/Admin/CoursePricingPolicyTest` unless said) |
|---|---|---|
| 1 | Administrator enrolment reads the course under the course lock. A payment started after an edit records the new total. | `test_a_new_enrolment_after_a_price_increase_takes_the_new_price` |
| 2, 3, 4 | `enrollments.total_price` is written when the enrolment is created and by nothing afterwards (settlement no longer writes it at all). Balance and "full" payments charge the stored `balance_due`. Currency is held by the existing `COURSE_CURRENCY_LOCKED` and `PLATFORM_CURRENCY_LOCKED` rules. | `test_an_existing_enrolment_keeps_its_agreed_total_and_balance` (increase and decrease) |
| 5 | `payments.agreed_total_minor` records the total at initiation; settlement prices a new enrolment with it. A price or currency edit made while the provider is being asked stops the payment (`BALANCE_CHANGED`). | `…confirmed_after_a_price_change…` (4 cases), `test_verification_by_the_student_applies_the_payments_price_too`, `test_a_price_edit_while_the_provider_is_asked_stops_an_enrolment_fee_too`, and on MySQL `CourseLockConcurrencyTest` |
| 6 | A schedule is a copy of the plan taken at issue. Nothing rewrites it on a price edit, plan edit or payment. Issuing now locks the plan, so it cannot copy a version being replaced or retired. | `test_an_issued_schedule_is_unchanged_by_price_edits_plan_edits_and_payments`; MySQL plan tests |
| 7 | No application path changes an agreed total. **The adjustment process itself is not built** (section 5). | `test_the_agreed_total_cannot_be_changed_through_the_enrolment_endpoints` |
| 8 | Settlement records the money on a 0-total enrolment but leaves its balance and payment status alone and flags the payment. New payments against it are refused. A read-only report lists such enrolments. | the four zero-total tests |

## 3. The payment's price context

**Column:** `payments.agreed_total_minor` (nullable, unsigned), in the minor units of the payment's own `currency`. Migration `2026_12_07_000005_add_agreed_total_to_payments_table.php`. Additive; no row is backfilled, because what an older payment was started against was never stored.

**What is recorded:** the enrolment's agreed total if the student already has one, otherwise the course price, both read under the course lock.

**How settlement uses it** (`App\Support\Payments\PriceContext`):

| At confirmation | Total used | Also |
|---|---|---|
| An enrolment exists, with a price | its stored total, always | flagged if the payment was started against a different total |
| An enrolment exists, total 0 | none: balance and payment status untouched | flagged |
| No enrolment; total recorded | the recorded total | |
| No enrolment; nothing recorded; `payment_type` is `full` | the payment's own amount (the server has always charged the whole price for a `full` payment with no enrolment) | flagged if that is not the course price now |
| No enrolment; nothing recorded; any other type | the course price at confirmation. **This is the one case where a newer price can apply** (section 4, d) | flagged once the column exists |

A **flag** is a `flagged` payment review with no reviewer plus a `payment.price_review_required` audit entry, once per payment and kind. It shows as "Flagged" on the Payments list and detail screens. It reprices nothing. **The reconciliation report does not list these flags** (it lists withdrawn-enrolment payments only) and the list has no "flagged" filter, so today they are found by looking at the list or the audit log.

## 4. Consequences worth knowing

These follow from the rules or from how the system already works. Any of them can be changed by a later decision.

- **a. An administrator enrols a student who has a payment in flight.** The administrator's enrolment is its own agreement, at the price of the day (rule 1), and stands (rule 2). When the earlier payment is confirmed it is applied to that enrolment and flagged if the totals differ. The student may then owe more (or less) than they saw at checkout.
- **b. Several checkouts, different prices.** A new attempt marks the earlier one failed, but the provider can still confirm it. **The first confirmation fixes the price**; a later one at another total is flagged.
- **c. A checkout's price does not expire.** A link started months ago, confirmed now, still gets the old total. The system has no expiry rule; adding one is a business decision.
- **d. Payments started before the migration runs.** An enrolment-fee payment among them has no stored total, so its enrolment takes the course price at confirmation. Until the migration runs this applies to **every** enrolment-fee payment, and nothing is flagged. See section 7.
- **e. After a price change, an enrolment at the old price cannot be given a new schedule.** A plan must add up to the course fee to be created or issued (`PLAN_OUT_OF_SYNC`), and a plan at the new fee does not match the old total (`PLAN_FEE_MISMATCH`). This existing protection was kept. Schedules already issued are unaffected. If old-price enrolments need schedules after a change, the rule "a plan must match the course fee" would have to give way to "a plan must match the enrolment's total".
- **f. The same applies to automatic schedules** (#43). An enrolment created at the old price after the fee changed gets no schedule; the audit log records why ([PHASE_3_INSTALLMENT_SCHEDULES.md](PHASE_3_INSTALLMENT_SCHEDULES.md), section 2).

## 5. The adjustment process (rule 7): not built

No endpoint, screen or table changes an agreed total, so today **an agreed price cannot be changed at all through the application**. That satisfies "never silently", not "can be adjusted". When it is built it must:

- be its own admin action with a reason, and decide who may approve it;
- record old total, new total, who and when, append-only, and write an audit entry;
- run under the student and course locks, in the documented order;
- never edit or delete a confirmed payment;
- say explicitly what happens to an issued schedule, and to money already paid above a lowered total (credit or refund).

## 6. Legacy enrolments with a total of 0 (rule 8)

`total_price` is `NOT NULL DEFAULT 0` and was backfilled from the course price when it was added (`2026_01_06_000001`). So a 0 means the course had no price at that moment, or a row was written without one. It is not always wrong.

**Behaviour now:**

- A confirmed payment on such an enrolment is added to `amount_paid`. `total_price`, `balance_due`, `payment_status` and the deadline are not touched. The payment is flagged. The enrolment's lifecycle status moves from pending to active as it did before, since the student has paid.
- Starting a new payment against it is refused (`422 ENROLLMENT_PRICE_UNDER_REVIEW`) when the course has a price or a balance is shown.
- Free-course enrolments are unaffected.

**Report (read-only, prints ids only):**

```bash
php artisan enrollments:zero-total-report          # summary and table
php artisan enrollments:zero-total-report --json   # everything
```

It gives the count, payment and lifecycle statuses, payments per status and currency, and whether schedules were issued.

**Findings so far:**

| Database | Result |
|---|---|
| Local development copy (50 users, 6 courses, 62 enrolments, 124 payments; run on a copy of the file) | **0** zero-total enrolments. That database has no lifecycle status column and no schedule table, so those two are reported as unknown. |
| Production | **Not examined.** No production access. This is development data and says nothing about production. |

Without shell access, the same question in SQL (read-only):

```sql
SELECT e.id, e.payment_status, e.amount_paid, e.balance_due, c.price,
       (SELECT COUNT(*) FROM payments p WHERE p.student_id = e.student_id AND p.course_id = e.course_id) AS payments,
       (SELECT COUNT(*) FROM payments p WHERE p.student_id = e.student_id AND p.course_id = e.course_id AND p.status = 'successful') AS confirmed
FROM enrollments e JOIN courses c ON c.id = e.course_id
WHERE e.total_price = 0;
```

Where the schedule table exists, also: `SELECT enrollment_id, COUNT(*) FROM student_installments WHERE enrollment_id IN (SELECT id FROM enrollments WHERE total_price = 0) GROUP BY enrollment_id;`

## 7. Deploying it

Nothing below has been done.

1. Get the database owner's approval and rehearse the migration on a copy of production data (`MIGRATION_SAFETY.md`, R6).
2. **Run the migration with, or before, the code.** The old code ignores the new column. The new code works without it, but rule 5 then holds only for "full" payments.
3. Before that, count the payments that can still reach case (d):

   ```sql
   SELECT p.status, COUNT(*) FROM payments p
   LEFT JOIN enrollments e ON e.student_id = p.student_id AND e.course_id = p.course_id
   WHERE p.status IN ('pending', 'failed') AND (p.payment_type IS NULL OR p.payment_type <> 'full') AND e.id IS NULL
   GROUP BY p.status;
   ```

   Failed ones are included because the provider can still confirm them. **Avoid changing course prices until this population is dealt with.**
4. **Review older `full` payments that are not at the course price.** If confirmed, each creates an enrolment priced at the payment's amount. That is right after a price change; anything else needs looking at first.

   ```sql
   SELECT p.id, p.status, p.amount, c.price FROM payments p
   JOIN courses c ON c.id = p.course_id
   LEFT JOIN enrollments e ON e.student_id = p.student_id AND e.course_id = p.course_id
   WHERE p.status IN ('pending', 'failed') AND p.payment_type = 'full' AND e.id IS NULL AND p.amount <> c.price;
   ```

5. Run the zero-total report and review what it lists.
6. Run the legacy currency check in the audit report, section 12.5. If the `platform_currency` row has no value, set the platform currency once through the settings screen or `PUT /api/platform-settings/currency`: courses without a currency of their own would otherwise follow a change of the server's `PLATFORM_CURRENCY` variable.

## 8. Options that were considered

| Option | Summary | Outcome |
|---|---|---|
| A. Existing enrolments keep their agreed price | what the code already did for existing enrolments | **Adopted** (rules 2 to 4), with the payment snapshot (rule 5) |
| B. Existing enrolments follow the latest price | retroactive balances, paid enrolments becoming unpaid, schedules no longer adding up | **Rejected** |
| C. A, plus an explicit audited adjustment process | | **Adopted as the policy** (rule 7); the process itself is still to be built |

An earlier version of the audit said a price edit re-priced existing enrolments at their next payment. That was wrong: they already kept their stored total.
