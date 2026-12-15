# Payment overview and student payment history (administrators)

What an administrator sees of the platform's money, and how each figure can be traced to the transactions behind it (#38). Overdue rules are in [OVERDUE_DETECTION.md](./OVERDUE_DETECTION.md); the routes are in [API_CONTRACT.md](./API_CONTRACT.md).

## The overview

`GET /api/admin/payments/overview` (admin only). One entry per currency; currencies are never added together.

| Figure | Is | Trace it to |
| --- | --- | --- |
| `collected_minor`, `collected_count` | every **successful** payment | `/admin/payments?status=successful&currency=…`, the same figure as the totals on the payments list |
| `outstanding_minor`, `outstanding_enrolments` | `balance_due` on every enrolment that is not withdrawn | the Outstanding balances view and `GET /api/admin/payments/outstanding` |
| `overdue_installments`, `overdue_minor` | installments with something unpaid, past **due date plus grace** | the Overdue installments view and `GET /api/admin/payments/overdue-installments` |

The overview calls the same code as those three reports. It has no arithmetic of its own, so it cannot drift from them. Pending and failed payments are never counted as collected.

`overdue_truncated` is true when the overdue report stopped at its 2,000-enrolment limit, so the overdue figure may be low. The screen says so.

Overdue follows the rule in `InstallmentSchedule`: an installment is overdue the day **after** its grace period ends (`grace_ends_on`, fixed when the schedule was issued). The overview's count is the overdue report's count.

The Outstanding view also shows "past their pay-by date", which uses each **enrolment's** own deadline. That is a different thing from an overdue installment and is labelled as such.

## One student's history

`GET /api/users/{id}/payments`, or the Payments page with `?student_id=` (reached from the student's account page and from the overdue list). Every transaction for that student is listed, whatever its status, with its reference, amount, currency, status, dates and provider check. Totals cover the whole history, not only the page. An unknown student is a 404.

## The installment a payment settled

Each payment in the admin API carries `installments`: the installment(s) it settled, with the amount applied to each. It is **derived, not stored**:

1. Take the enrolment's current schedule (not a superseded one) and its successful payments in the schedule's currency.
2. Apply the payments oldest first (`verified_at`, else `created_at`), each filling the earliest installment that still has something unpaid.

So the parts across all payments add up to exactly what the schedule reports as paid for each installment (a test checks this). A payment that is not successful settles nothing (`[]`); a payment in another currency is skipped, never converted; money beyond the end of the schedule is not attributed. An enrolment with no schedule has `[]` everywhere.

**Why derived:** the `payment_allocations` table exists for an append-only ledger, but today only the backfill migration writes to it. Confirmed payments do not. Reading it would show nothing for new payments, so the overview uses the same oldest-first rule the overdue report already uses. If live payments start writing allocations, this can read them instead.

## Who may see it

Administrators only (`admin.manage`). A student reads their own payments from `GET /api/student/payments`; an instructor has no payment routes. A student, an instructor and a signed-out caller are all refused on the overview, the platform list and every student's history, including their own through the administrator route. Reading changes nothing and writes no audit entry.
