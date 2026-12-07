# Phase 3: Course Pricing Policy Decision

| | |
|---|---|
| **Status** | **Decision required. Nothing in this document has been implemented.** |
| **Date** | 2026-12-07 |
| **Prepared by** | Member 5 (Admin Portal backend and frontend) |
| **Decision owner** | Member 1 |
| **Read by** | Laravel backend engineers who will build whichever option is chosen |
| **Related** | [PHASE_3_ADMIN_PORTAL_FUNCTIONALITY_AUDIT.md](PHASE_3_ADMIN_PORTAL_FUNCTIONALITY_AUDIT.md), section "Financial integrity hardening" |

## 1. The question

When an administrator changes a course's price, what should happen to the students who are already enrolled in it, and to payments that have been started but not yet confirmed?

The code has an answer today. It was never written down as a policy, and nobody has approved it. Until Member 1 decides, the pricing behaviour is **unchanged**: this work added locking around it, and no price snapshot, schedule change, balance change or migration was made on the assumption of any option.

## 2. Current behaviour (read from the code, not from older documents)

An earlier version of the audit said that a price edit re-prices existing enrolments at their next payment. **That was wrong** and has been corrected. The facts:

| Question | Answer | Where |
|---|---|---|
| What does an existing enrolment owe? | The `balance_due` stored on the enrolment row. | `PaymentController::planPayment`, the `$existingEnrollment` branch |
| What price does the enrolment have? | The `enrollments.total_price` stored when the enrolment was created. | `PaymentController::fulfillPayment`, `$totalPrice = $existing && isset($existing->total_price) ? $existing->total_price : $course->price` |
| Is it re-read from the course at the next payment? | **No**, when the stored value is set. | same line |
| What price does a **new** enrolment get? | The course price at the moment it is created: by an administrator (`EnrollmentAdministration::enrol`, `$price = (float) $course->price`) or by the first confirmed payment (`fulfillPayment`, no existing row). | those two places |
| What do students and admins see? | The enrolment's own `total_price` (`BalanceController`, `EnrollmentAccessService`, `StudentRestrictionsController`, `Enrollment::outstandingMinor`). The course price is only a fallback when it is NULL. | those files |
| What does a price edit do to existing enrolments? | Nothing to the enrolment rows. It only makes an installment plan for that course out of step, so a plan cannot be activated or issued until it is edited (`PLAN_OUT_OF_SYNC`, `PLAN_FEE_MISMATCH`). | `InstallmentPlans::reconciles`, `issue` |
| Is the price edit guarded? | No. `CourseController::update` accepts `price` and `price_minor` at any time. Only the **currency** is locked once money exists (`COURSE_CURRENCY_LOCKED`). | `CourseController::update` |

So, in effect, today's behaviour for **existing enrolments is Option A** below. For a student who has not enrolled yet, the price is whatever the course says when they first pay or are enrolled.

## 3. Risks in the current behaviour

These are real, and none is fixed by locking.

1. **The gap between starting a payment and its first confirmation (new enrolments).** A student starts a payment at 100. The price is edited to 140. The payment is confirmed. The enrolment is created at **140**, with 100 paid and **40 owing**. The student agreed to 100. Reproduced on MySQL by `CourseLockConcurrencyTest` (the stress test accepts either order and checks that the books balance; one run created exactly this row). The course lock does not change it: the edit and the confirmation are two separate, correct transactions.
2. **Legacy enrolments with a total of 0.** `total_price` was added with default 0 and backfilled from the course price (`2026_01_06_000001_add_balance_fields_to_enrollments_table.php`). `fulfillPayment` treats `isset(0)` as set. A row left at 0 on a priced course is settled as "paid in full" by any confirmed payment. NULL rows fall back to the current course price. **Whether any such rows exist in production is not known**; see the read-only check in section 9.
3. **A price edit is silent.** An administrator is not told how many enrolments keep the old price, or that plans for the course will stop reconciling.
4. **Price decreases.** An existing enrolment that agreed to 100 stays at 100 when the course drops to 80. That is a business question, not a defect, but it is not stated anywhere.
5. **Nothing records the price a payment was started at.** The payment row has the amount and currency, not the course price it was derived from, so risk 1 cannot be detected after the fact except by comparing totals.

## 4. What this work changed (and did not)

- **Changed:** a shared lock on the course row while a payment is planned and recorded, an enrolment is created, a payment is confirmed and a schedule is issued; an exclusive lock while the course is edited. Price and currency are now read as one consistent pair. See the audit report, "Locking strategy".
- **Not changed:** which price an enrolment, a new enrolment or a payment gets. The existing test `test_an_existing_enrolment_keeps_its_agreed_price_through_a_price_edit_and_its_next_payment` pins today's behaviour, and `test_only_a_new_enrolment_takes_the_course_price_as_it_is_then` pins the other half.
- **Not done:** no snapshot column, no migration, no schedule or balance change, no change to the payment flow.

## 5. The options

### Option A. Existing enrolments keep their agreed price

An enrolment's `total_price` is a contract fixed when it is created. A later price edit affects only enrolments created after it.

- **Behaviour change:** none to existing enrolments. Optionally close risk 1 (below).
- **Database:** none required. Optional, additive: `payments.course_price_minor` (nullable), written at initiation, so a new enrolment created by confirmation takes the price the payer was shown. Rows without it keep today's behaviour.
- **API:** `PUT /api/courses/{id}` could report `existing_enrolments_keep_price: <count>` when `price` changes, and could be refused or confirmed when plans for the course would go out of step. Additive.
- **Installment plans and schedules:** unaffected. Issued schedules still match the enrolment's total.
- **Reports:** unaffected. Totals stay consistent with what students were told.

### Option B. Existing enrolments follow the latest course price

`total_price` becomes the current course price, for everyone, at every read or on every edit.

- **Behaviour change:** large and retroactive. A paid-in-full enrolment can become "owing" after an increase. A decrease leaves some students overpaid, with no refund or credit process.
- **Database:** stop trusting `enrollments.total_price`, or recompute it for every enrolment of the course on each edit. `balance_due`, `payment_status`, `access_locked` and the dues derived from them all move.
- **Installment plans and schedules:** every issued schedule would stop adding up to the enrolment. That conflicts with the safeguard that editing plans must not modify already-issued schedules.
- **Confirmed payments:** untouched in the table, but what they "settle" changes after the fact.
- **Not recommended.** It trades a stated risk for several unstated ones.

### Option C. Only new enrolments use the new price; existing ones change only by an approved adjustment

Option A as the rule, plus an explicit, audited way to change one enrolment's agreed price when the business really wants to.

- **Behaviour change:** none to existing enrolments until someone uses the process.
- **Database (additive):** an append-only `enrollment_price_adjustments` table: enrolment, old and new total in minor units, reason, who requested, who approved, when. The enrolment's `total_price` is updated in the same transaction, under the student lock and the course lock (already in place).
- **API:** a new admin endpoint, with its own approval rule (for example a second administrator). It must refuse while a schedule is issued unless the schedule is reissued in the same step, and must never touch a confirmed payment.
- **Installment plans and schedules:** the adjustment endpoint decides explicitly what happens to an issued schedule; it is never changed silently.
- **Costs:** a new table, a new endpoint, a new screen, and a policy for decreases (credit or refund), which is a business decision outside this document.

## 6. Recommendation

**Option C, delivered in two stages.**

1. **Stage 1 (Option A, plus the payment price snapshot).** Formalise what the code already does, make a price edit visible to the administrator, and make a payment carry the price it was started at so that risk 1 cannot create an unexpected balance. This needs one additive nullable column and no change to existing rows.
2. **Stage 2 (the adjustment process).** Only if the business has a real case for changing an agreed price. Until then nobody can change an agreed price, which is the safe default for money already confirmed.

Why:

- It keeps every confirmed payment and every issued schedule exactly as they are. No student sees a total change that they did not agree to.
- It matches the current behaviour, so approving it changes nothing in production on the day.
- It is the only option that never re-currencies, re-prices or re-balances financial records silently. Option B cannot say that.
- It leaves the harder policy question (decreases, refunds) to a separate decision, instead of burying it in a code change.

## 7. Migration implications

| Option | Schema | Existing data | Risk to production |
|---|---|---|---|
| A (as is) | none | none | none |
| A + payment snapshot (stage 1) | one nullable column on `payments`, additive and online on MySQL | none; old rows stay NULL and behave as today | low; but the cPanel hand-deploy and the unrun-migrations situation still apply (the audit's P0-2) |
| C stage 2 | one new table | none | low |
| B | none or a large recompute | rewrites `total_price`, `balance_due`, `payment_status` for every enrolment of an edited course | high; needs a dry run, a backup and a reconciliation report first |

**No migration has been written, applied or proposed as a file.** Nothing here has touched production or its database.

## 8. Approval required from Member 1

| # | Decision | Needed because |
|---|---|---|
| 1 | Which option: A, B or C. | Sections 5 and 6. |
| 2 | Confirm that an existing enrolment keeps its agreed price, **including when the course price goes down**. | Risk 4. |
| 3 | For a payment started before a price edit and confirmed after it (a new enrolment): does the student pay the price they were shown (snapshot) or the price at confirmation (today)? | Risk 1. |
| 4 | Should a price edit be refused, or require a confirmation, while an installment plan for the course is active? | The plan stops reconciling. |
| 5 | What is done about legacy enrolments whose total is 0 or NULL, if any exist? | Risk 2 and the check below. |
| 6 | Whether stage 2 (an adjustment process) is wanted, and who may approve one. | Option C. |

Sign-off: Member 1 ______________________   Date ______________   Option ______

## 9. Read-only data checks for whoever has database access

These only read. They were **not** run: this work had no access to the production database.

```sql
-- Enrolments that would be settled as "paid in full" by any payment, or priced from the course today.
SELECT SUM(e.total_price IS NULL) AS null_total,
       SUM(e.total_price = 0 AND c.price > 0) AS zero_total_on_priced_course
FROM enrollments e JOIN courses c ON c.id = e.course_id;

-- Enrolments whose agreed price differs from the course price now (they are the ones a price edit leaves behind).
SELECT COUNT(*) AS differs FROM enrollments e JOIN courses c ON c.id = e.course_id
WHERE e.total_price IS NOT NULL AND e.total_price <> c.price;

-- Pending payments whose amount differs from the course price now (risk 1 candidates).
SELECT COUNT(*) FROM payments p JOIN courses c ON c.id = p.course_id
WHERE p.status = 'pending' AND p.payment_type = 'full' AND p.amount_minor <> ROUND(c.price * 100);
```
