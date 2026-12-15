# Overdue installment detection (#46)

One rule decides whether an installment is overdue, and a scheduled job keeps that decision in the database.

## The rule

An installment is **overdue** when all of these hold:

- something on it is still unpaid;
- today is **after** its grace period ends, that is after `due_on` plus the grace days (`grace_ends_on`).

So for an installment due on 6 January with 5 days of grace:

| Day | State |
| --- | --- |
| 5 January | `upcoming` |
| 6 January (the due date) | `due` |
| 11 January (the last day of grace) | `due` |
| 12 January (the first day after grace) | `overdue` |

An installment that is paid is `paid` whatever the date. A part payment does not make it paid. Only successful payments in the schedule's currency count, applied to the installments oldest first. A `waived` installment (an administrator's decision) and a `superseded` one (replaced by a newer schedule) are never changed by the job. Withdrawn enrolments are skipped.

The grace days are not a constant. They come from the plan an administrator creates (`grace_days`) or, when the plan gives none, the platform setting "Default installment grace days" (Settings, payment group). They are fixed into `grace_ends_on` when a schedule is issued, so changing a plan later does not move an issued schedule.

The rule lives in one place: `App\Services\Admin\InstallmentSchedule`. The student's schedule, the administrators' overdue report, the dashboard figure, the payment reminders (#49) and this job all use it.

## The job

`php artisan installments:detect-overdue` runs **daily at 00:05** (the application's timezone, UTC unless configured), before the 07:00 payment reminders. It:

1. works out the state of every current installment of every enrolment that is not withdrawn;
2. writes `student_installments.status` only where it differs from what is stored;
3. prints how many installments became overdue, stopped being overdue and are overdue in total.

`--dry-run` prints the same counts and writes nothing.

A confirmed payment also brings that enrolment's installments up to date at once, so a student who has just paid is not left marked overdue until the next night. If that fails, it is reported and the nightly run corrects it; it never affects the payment.

### Running it twice

A second run on the same day finds nothing to change and writes nothing. The job creates **no notice, notification or restriction**. The payment reminders (#49) record what they have sent under a unique key and send each stage once, and automatic restrictions (#47) must do the same. Running any of them twice, in either order, produces no duplicates.

One enrolment that fails is reported and the others still run; the command then exits with `1`.

## Where overdue shows

| Where | What |
| --- | --- |
| `GET /api/student/enrollments/{enrollment}/installments` | `overdue`, `days_overdue` on each installment, and `data.overdue { installments, outstanding_minor }` |
| `GET /api/student/enrollments` | `overdue_installments` on each enrolment |
| `GET /api/enrollments/{enrollment}/installments` | `overdue`, `days_overdue` on each installment |
| `GET /api/enrollments`, `GET /api/enrollments/{enrollment}` | `overdue_installments`; the list filter `installments=overdue` |
| `GET /api/admin/payments/overdue-installments` | Each overdue installment, with totals per currency |
| `GET /api/admin/metrics` | `attention.overdue_installments.total` |

The counts on the enrolment endpoints read the stored state the job keeps. The others compute it from the rule when asked. They agree once the job has run for the day; between midnight and 00:05 the stored counts still show yesterday's state.

## Deploying

1. Run the migration `2026_12_06_000006_add_status_to_student_installments_table` if it has not been run. Until it has, the job and the payment hook do nothing.
2. See what the first run would change: `php artisan installments:detect-overdue --dry-run`.
3. Make sure the server's cron runs the scheduler every minute (on cPanel, under Cron Jobs), with the real path:

```
* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
```

Without that entry the job never runs and the stored state goes stale, although the screens that compute it on request stay correct.

The task is registered with `Schedule::call()` rather than `command()` because the production host disables `proc_open`. It uses `withoutOverlapping(60)` so a killed run cannot block the next day. `ScheduleTest` pins its name and time.
