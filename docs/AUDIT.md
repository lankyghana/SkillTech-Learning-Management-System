# Audit log (SYS-07, ADM-23, #9)

Sensitive and administrative actions are recorded so they can be reviewed afterwards. Administrators read the log at **Admin → Audit log** (`/admin/audit-logs`). No one can change or delete an entry through the application.

## The record

Table `security_audit_logs`, written only by `App\Support\AuditTrail`.

| Need | Column |
| --- | --- |
| Actor | `actor_id`, `actor_email`. Empty when the system acted, or when a signed-out request was refused |
| Action | `event`, listed below |
| Subject (the person affected) | `subject_id`, `subject_email` |
| Target (the record changed) | `target_type`, `target_id` |
| Reason | `reason`, where the action asks for one |
| Before and after | `context.before`, `context.after`: the fields that matter, not whole records |
| Time | `created_at` |
| Origin | `source` (`api`, `console`, `seeder`), `ip_address` |

Emails are copied into the entry, so it still reads after an account is deleted. Credentials are never stored: password changes are recorded as "changed", payment keys by field name only, and anything that looks like a secret is redacted.

An entry for a change is written in the same transaction as the change, so neither is kept without the other. Refusals (`admin.access_refused` and the like) are the exception: failing to write one does not alter the refusal.

## Audited actions

### Accounts and roles

| Event | Recorded when |
| --- | --- |
| `user.registered` | Someone registers. They are both actor and subject |
| `user.created` | An administrator creates an account |
| `user.updated` | An administrator edits an account |
| `user.role_changed` | A role changes, by any of the user endpoints |
| `user.deactivated`, `user.reactivated` | With the administrator's reason |
| `user.deleted` | |

Changes to administrator accounts are also recorded under `admin.`, so they can be reviewed on their own: `admin.created`, `admin.promoted` (console and seeder), `admin.invited`, `admin.invitation_revoked`, `admin.invitation_not_delivered`, `admin.activated` (the point at which an invited person gets the administrator role), `admin.activation_refused`, `admin.demoted`, `admin.password_changed`, `admin.password_reset`, `admin.email_changed`, `admin.deactivated`, `admin.reactivated`, `admin.deleted`.

Refused attempts: `admin.change_refused` (a protected account, or a role the actor may not give: `reason` is `ROLE_GRANT_NOT_ALLOWED`) and `admin.access_refused` (see [RBAC](./RBAC.md)).

### Restrictions

| Event | Recorded when | Actor and reason |
| --- | --- | --- |
| `restriction.applied` | A restriction record is created | The administrator, or empty for the system |
| `restriction.overridden` | An administrator lifts it | The administrator and their reason; refused without a reason |
| `restriction.released` | Its release condition is met, or a payment lifts an overdue balance (#48) | The system; the trigger is in `after.release_trigger` |

These are written by the `Restriction` model itself, so any feature that applies or releases one is audited without doing anything more. Write restrictions through the model: a query-builder insert or update would skip the audit.

What produces them today (release rules: [RESTRICTION_RELEASE.md](./RESTRICTION_RELEASE.md)): a confirmed payment, or the hourly check, gives `restriction.released`; reactivating an account that has an open restriction record gives `restriction.overridden`. An administrator applies one with `POST /api/admin/restrictions` (`restriction.applied`, with the reason they typed) and lifts one with `POST /api/admin/restrictions/{id}/release` (`restriction.overridden`, reason required); see [RESTRICTION_POLICY.md](./RESTRICTION_POLICY.md). Automatic restrictions are #47. The pause for an overdue balance is worked out on each request from the payment deadline, so there is no moment of application to record. Rows copied from older flags by migration `2026_12_06_000002` have no entry.

### Notices and announcements

`notice.created`, `notice.updated`, `notice.published`, `notice.unpublished`, `notice.resolved`, `notice.archived`, `notice.deleted`, `announcement.created`, `announcement.updated`, `announcement.published`, `announcement.unpublished`, `announcement.archived`.

Changing the wording of an announcement that was already live records `before.content` and `after.content`, cut at 500 characters (#40).

`notification.sent`: an administrator writes to one account (#7).

### Courses and teaching

| Event | Recorded when |
| --- | --- |
| `course.created`, `course.updated`, `course.deleted` | |
| `course.published`, `course.unpublished` | Publication changes, beside the entry for the change itself. Publishing a course as it is created counts |
| `course.curriculum_replaced` | |
| `course.material.added`, `course.material.updated`, `course.material.replaced`, `course.material.removed`, `course.material.reordered` | |
| `quiz.created`, `quiz.updated`, `quiz.published`, `quiz.unpublished`, `quiz.archived`, `quiz.deleted`, `quiz.question.added`, `quiz.question.updated`, `quiz.question.removed`, `quiz.question.reordered` | Quiz authoring (#72); before and after hold the quiz's settings, status, marks and question count |
| `course.module.added`, `course.module.updated`, `course.module.removed`, `course.module.reordered` | Removing archives the module and its lessons; the entry lists the lesson ids |
| `course.lesson.added`, `course.lesson.updated`, `course.lesson.removed`, `course.lesson.reordered` | Lesson text is not copied; `course.lesson.updated` names the fields that changed |
| `course_instructor.assigned`, `course_instructor.updated`, `course_instructor.ended` | |
| `certificate.issued` | The first time only |
| `session.created`, `session.updated` | A live session is scheduled, or changed (rescheduled, edited, cancelled or marked live or completed). The entry holds the title, time, duration, status and link before and after |

### Cohorts and enrolments

`cohort.created`, `cohort.updated`, `cohort.activated`, `cohort.archived`, `cohort.course_added`, `cohort.course_removed`, `enrollment.created`, `enrollment.status_changed`, `enrollment.deleted`, `enrollment.cohort_changed`, `enrollment.installments_issued`, `enrollment.installments_not_generated`.

`enrollment.free_enrolled` is written when a student enrols in a course tagged free (`POST /api/enrollment/free`). The actor is the student, so it is not a staff route; the entry holds the course and the enrolment, and a repeat request writes nothing.

`enrollment.discount_enrolled` is written instead when a discount code takes the whole price off a paid course and the student is enrolled without paying. It also holds the code, the original total and the discount.

### Payments and configuration

| Event | Recorded when |
| --- | --- |
| `discount_code.created`, `discount_code.updated`, `discount_code.activated`, `discount_code.deactivated` | An administrator changes a discount code. Codes are never deleted. Before and after values are kept |
| `installment_plan.created`, `installment_plan.updated`, `installment_plan.activated`, `installment_plan.deactivated` | |
| `payment.reviewed`, `payment.flagged` | An administrator reviews a payment |
| `payment.reverify_requested`, `payment.reverified` | |
| `payment.refund_recorded` | An administrator records a refund already made in the payment provider (#44). The refunded total and the enrolment's paid amount, balance and payment status before and after are kept |
| `payment.price_review_required`, `payment.received_on_withdrawn_enrollment`, `payment.verification_mismatch` | The system flags a payment for a person |
| `assignment.published`, `assignment.closed`, `assignment.archived` | An assignment changes who can see it or hand work in. Reopening a closed assignment is `assignment.published` again |
| `quiz.attempt_marked` | An instructor marks questions of a quiz attempt, or corrects marks. The attempt's score before and after are kept |
| `quiz.results_released` | An instructor releases the results of a quiz that is set to be released by its instructor |
| `settings.payment_gateway_updated` | The active gateway or its keys change |
| `settings.updated` | Currency, enrolment fee or another platform setting changes |

## Not audited

| Action | Why |
| --- | --- |
| Creating, editing and deleting assignments | Day-to-day teaching. An assignment with submissions cannot be deleted. Moving it between draft, published, closed and archived is audited |
| Grading and releasing grades (single or for a whole assignment) | Grades keep their own history in `grade_revisions`, including when they were released |
| File uploads (`POST /api/uploads`) | The record that uses the file is what matters |
| Sign-in, sign-out, own profile changes, students' own submissions and payments | Not administrative changes. Payments have their own records |

## Reading

Administrators only (`admin.manage`); students and instructors get `403`, signed-out requests `401`.

| Method and path | Does |
| --- | --- |
| `GET /api/admin/audit-logs` | Newest first. Filters: `event`, `category` (the part before the first dot), `actor_id`, `subject_id`, `target_type`, `target_id`, `source`, `from`, `to`, `q` (event, emails, reason, target id). Paged with `page`, `per_page` |
| `GET /api/admin/audit-logs/{id}` | One entry |
| `GET /api/admin/audit-logs/events` | The event names that exist, for a filter |

## Append-only

There are no routes that write, change or delete an entry, and the `SecurityAuditLog` model refuses updates and deletes, including mass ones.

This is enforced by the application, **not by the database**: someone with database access, or code that bypasses the model, could still alter rows. A MySQL trigger, or an application database user without `UPDATE` and `DELETE` on this table, would close that ([DB_DESIGN](./database/DB_DESIGN.md) calls it optional). It is not done here because the production host's database privileges have not been confirmed, and a migration that fails for lack of them would block the ones after it.

Nothing prunes or archives entries. Retention is a separate decision.

## Adding an action

Call `AuditTrail::log()` inside the transaction that makes the change, add the event here, and add the route to `tests/Feature/Admin/AuditCoverageTest.php`. That test fails when a staff route that changes something is not accounted for.
