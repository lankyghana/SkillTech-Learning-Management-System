# Individual installment schedules (#43)

**For:** backend and frontend developers, reviewers and whoever deploys.
**Code:** `App\Services\Admin\InstallmentPlans`, `App\Services\Admin\InstallmentSchedule`, `StudentInstallmentController`.
**Related:** [API contracts](PHASE_3_ADMIN_BACKEND_API_CONTRACTS.md) §2, [pricing policy](PHASE_3_COURSE_PRICING_POLICY_DECISION.md), [payment model](../database/PAYMENT_MODEL.md).

## 1. Plans and schedules

A **plan** is a course's template: ordered amounts, fixed due dates and grace days. A **schedule** is one enrolment's own copy of it (`student_installments`). After copying, nothing about the plan reaches the schedule.

**A course has at most one active plan** (decided for #43). Activating a second is refused with `409 COURSE_HAS_ACTIVE_PLAN`; deactivate the first.

## 2. When a schedule is generated

In the same database transaction that creates the enrolment:

| How the enrolment is created | Generated? | `issued_by` |
|---|---|---|
| Administrator enrols (`POST /api/enrollments`) | yes | the administrator |
| A confirmed payment creates it: webhook, browser callback or administrator re-verify | yes | empty (system) |
| A payment on an enrolment that already exists | no | |
| Reinstating a withdrawn enrolment | no (it keeps what it had) | |

Because the two appear together, a failure while generating leaves neither: an administrator's enrolment is not created, and a payment stays unconfirmed so the provider's retry applies it.

Enrolments that existed before this, or before the course had a plan, get **no** schedule automatically. An administrator issues one (`POST /api/enrollments/{id}/installments`).

### When there is a plan but no schedule is made

The enrolment is still created, nothing is repriced, and an `enrollment.installments_not_generated` audit entry gives `why`:

| `why` | Meaning |
|---|---|
| `PLAN_FEE_MISMATCH` | the plan does not add up to the enrolment's agreed total, for example the price and plan changed while a student was paying |
| `PLAN_OUT_OF_SYNC` | the plan does not add up to the course's current fee or currency (the price changed and the plan was not updated) |
| `SEVERAL_ACTIVE_PLANS` | only from data older than the one-plan rule; which plan was meant is not known |

A course with no active plan, and an enrolment with a total of 0, need no schedule and record nothing.

### Accepted exception (2026-12-07)

Making no schedule on a price mismatch is intentional: the installments could otherwise add up to something other than what the student agreed to pay. #43 is considered complete with this exception, subject to review and merge.

Nothing is generated later by itself. A schedule can be issued only when the plan matches **both** the current course fee and the enrolment's agreed total:

- **Enrolment priced at the current fee** (the plan had not been updated): correct the plan, then issue it.
- **Enrolment priced at an earlier fee** (the price changed while the student was paying): correcting the plan does not help, and an administrator cannot force it. It stays without a schedule unless the course fee returns to that amount.

## 3. Idempotency

- An enrolment is created once per student and course (database unique key), so it is generated once.
- Every writer of a schedule holds the student's row lock first, so two cannot write at once.
- Issuing the plan version an enrolment already has writes nothing and answers `200` (`201` means rows were written).
- Issuing a different plan or a newer version replaces the schedule once; old rows are kept with `superseded_at` and status `superseded`.

There is **no database constraint** for "one current schedule per enrolment" (MySQL has no partial unique index). The guarantee is the lock, proven by `tests/Concurrency/ScheduleConcurrencyTest`. Any new code that writes `student_installments` must take `StudentPaymentLock` first.

## 4. Editing, retiring and replacing a plan

Issued schedules never change. New enrolments copy whatever is active then: the new version after an edit, the replacement plan after a swap, nothing after retiring. A copy waits for an edit in progress and an edit waits for a copy in progress, so a schedule is always whole and from one version.

Lock order: student, platform currency, course, enrolment, plan. Activation takes the course (exclusive) and then the plan. Editing and retiring take the plan only.

## 5. Reading schedules

### Student

`GET /api/student/enrollments/{enrollment}/installments` (`portal.student` + `financial.read.self`). Enrolment ids come from `GET /api/student/enrollments`. It stays readable while course content is paused for an overdue balance.

```json
{ "data": {
  "enrollment_id": "uuid",
  "course": { "id": "uuid", "title": "Data Analysis" },
  "currency": "GHS",
  "total_minor": 100000, "paid_minor": 2000, "balance_minor": 98000,
  "installments": [ { "id": "uuid", "sequence": 1, "amount_minor": 40000, "paid_minor": 2000, "outstanding_minor": 38000,
                      "currency": "GHS", "due_on": "2027-01-06", "grace_ends_on": "2027-01-11", "status": "upcoming" } ] } }
```

`installments` is `[]` when no schedule was issued. `status` is `paid`, `upcoming`, `due` or `overdue`, worked out on each read from successful payments, oldest installment first. `404` for another student's enrolment, an unknown id or a withdrawn enrolment. A student whose only enrolment was withdrawn gets `403` from the portal gate instead.

### Administrator

- `GET /api/enrollments/{id}/installments`, and `installments` inside `GET /api/enrollments/{id}`.
- Across students: `GET /api/admin/payments/overdue-installments`. There is no endpoint listing every schedule.

## 6. Limits

- **Due dates are fixed calendar dates.** A student who enrols late gets installments that are already overdue, and they appear in the overdue report at once.
- **Schedules do not control access.** Course content is paused by the enrolment's `payment_deadline` (by default the course start), even if the schedule's next due date is later. Joining the two is #46 and #47.
- **The stored `status` column is not kept current** except for `superseded`. The API calculates status; do not read the column for it (#44, #46).
- A schedule is not generated for the cases in section 2, and no screen lists them: look for the audit event.

## 7. Deploying

No new migration. It needs the installment tables (`2026_12_01_100003`, `2026_12_06_000006`); without them enrolling works and no schedule is made. Before deploying, find courses with more than one active plan and retire all but one:

```sql
SELECT course_id, COUNT(*) FROM installment_plans WHERE status = 'active' GROUP BY course_id HAVING COUNT(*) > 1;
```
