# Student fees screen (#61)

`/dashboard/payments` ("Fees and payments", sidebar "Payments") shows each enrolled course's fee, what has been paid, the outstanding balance, the installment schedule and the payments made. It adds no backend endpoint: it reads four that already exist and shows what they say.

| Needs | Endpoint | Permission |
| --- | --- | --- |
| Enrolments and course titles | `GET /api/student/enrollments` | `portal.student`, `enrollment.read.self` |
| Fee, paid, balance and schedule | `GET /api/student/enrollments/{id}/installments` (#43) | `portal.student`, `financial.read.self` |
| Payment deadline, whether access is paused | `GET /api/courses/{courseId}/balance-summary` | `portal.student`, `financial.read.self` |
| Payments, with status | `GET /api/student/payments` | `portal.student`, `financial.read.self` |

## What is shown, and where it comes from

- **Course fee, paid so far, outstanding balance:** the enrolment's own `total_price`, `amount_paid` and `balance_due`, which the payment code keeps current. The screen never works a balance out from the schedule or the payment list, so it cannot disagree with the server.
- **Installments:** number, due date, amount due, amount paid and status exactly as returned. Amounts are minor units divided by 100 for display only.
- **Overdue:** `status` is `overdue` only after the installment's grace period (`grace_ends_on`, fixed when the schedule was issued) has ended. An installment past its due date but inside its grace shows as **Due** with "Grace period until...". Overdue rows are red, labelled, and counted in a notice above the table.
- **No schedule:** the screen says the balance is paid in one go and shows the payment deadline.
- **Payments:** every payment of the student for the course, with `Paid`, `Not completed` (pending) or `Failed`. Only paid ones count towards the balance.
- **Several courses:** the top line adds up what is owed per currency; amounts in different currencies are never added together.

## Restricted students (the critical payment rule)

None of these endpoints sits behind the course-content check, so an overdue balance or an administrator's hold never blocks them, and the screen reads nothing that does. A paused course shows "Learning access to this course is paused. You can still pay from here." and keeps its pay button. `StudentFeesScreenTest` proves, for a manually restricted student, an overdue one and both: course content is refused (`403`) while the enrolments, schedule, payments, balance summary and restrictions load, and a balance payment can be started.

## Paying

"Pay remaining balance" opens the existing pay-balance screen (`/pay-balance/{courseId}`) and remembers `/dashboard/payments` to return to. A payment always settles the whole remaining balance; payments are applied to the installments oldest first, so there is no way to pay one installment alone.

## Privacy

Every endpoint looks the enrolment up by the signed-in student: another student's enrolment, schedule or course balance is `404`, and the payment list is the student's own.

## Known limits

- The schedule's paid amounts are worked out from successful payments each time (`InstallmentSchedule`). The `payment_allocations` table from #18 is not written by any code yet, so nothing reads it; when #44 starts writing it, the endpoint is the one place to change.
- If a payment is recorded against the enrolment without being a successful payment (an administrator's correction, say), the balance and the installments' paid amounts can differ. The balance shown is always the enrolment's.
