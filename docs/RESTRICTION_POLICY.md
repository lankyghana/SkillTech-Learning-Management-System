# Restriction policy

What a restriction blocks, what it never blocks, and how an administrator applies and lifts one (#33). Release rules for automatic restrictions are in [RESTRICTION_RELEASE.md](./RESTRICTION_RELEASE.md); audit events are in [AUDIT.md](./AUDIT.md).

## The rule

A restricted student can still **sign in, see their payment information, read notices and make payments**. A restriction blocks only the learning functions listed below. It never deletes the account, an enrolment, a submission, a grade, a payment or an instalment, and lifting it restores access with all of that as it was.

This is enforced on the server (`EnrollmentAccessService`, `CourseAccess` and the `enrollment.content.access` middleware), not only in the screens.

## Two causes, one effect

| Cause | How it starts | How it ends | Code on a blocked call |
| --- | --- | --- | --- |
| Administrator's hold | `POST /api/admin/restrictions` sets `enrollments.access_locked` and writes a restriction record | `POST /api/admin/restrictions/{id}/release`, with a reason | `ACCESS_RESTRICTED` |
| Overdue balance | Worked out on each request: a balance is due and the payment deadline has passed | Paying the balance, or an administrator moving the payment deadline on the enrolment | `OUTSTANDING_BALANCE` |

Paying never lifts an administrator's hold. Only an administrator can.

A suspended or deactivated account is not a restriction: it cannot sign in at all. That is handled by activate/deactivate (#30).

## Blocked while restricted

Each answers `403` with the code above. Tested for both causes in `RestrictionPolicyTest`.

| Function | Route |
| --- | --- |
| Course resources | `GET /api/courses/{id}/resources` |
| Live sessions (list and detail) | `GET /api/courses/{id}/sessions`, `GET /api/sessions/{id}` |
| Course dashboard | `GET /api/student/courses/{id}/dashboard` |
| Lesson content | withheld from `GET /api/courses/{slug}/curriculum` (`content_access` says why); the call itself still answers `200` |
| Mark a lesson complete or not complete | `PUT`/`DELETE /api/student/courses/{id}/lessons/{lesson}/completion` |
| Submit an assignment | `POST /api/student/assignments/{id}/submissions` |
| Start a quiz attempt | `POST /api/student/quizzes/{id}/attempts` |

## Still allowed while restricted

Each answers `200`. Tested for both causes.

Sign in and `GET /api/user`; the dashboard; the course and enrolment lists; `GET /api/enrollment-status/{course}`; instalments, payments and the balance summary; `GET /api/student/restrictions`; **`POST /api/payments/initiate`** (including paying the balance); notices and announcements; results; certificates; notifications; the assignment list and brief; the quiz list and detail.

## Decisions for the owner to confirm

These follow what the code already did. Say if any should change.

1. **Assignment briefs and quiz lists stay readable.** A restricted student can see what is due but cannot submit or start.
2. **A quiz attempt already in progress can still be read and submitted.** Only starting a new one is blocked, so a restriction landing mid-attempt does not forfeit the work.
3. **A restricted student's own submissions, grades and results stay visible.**
4. **Lifting a restriction does not extend any deadline.** If the cause was an overdue balance and the balance is unpaid, the block returns until the balance is paid or the deadline is moved.

## Applying and lifting

| Action | Who | Needs | Recorded |
| --- | --- | --- | --- |
| Apply to one enrolment | administrator | `enrollment_id`, `reason` (3 to 500 characters), optional `category` (`manual` or `policy`) | `restriction.applied`: actor, student, reason |
| Apply to every live enrolment of a student | administrator | `student_id`, `reason` | one entry per enrolment |
| Lift ("override" or "remove") | administrator | `reason` (3 to 500 characters) | `restriction.overridden`: actor, student, reason |

- Withdrawn enrolments are skipped when applying to a student, and refused when named (`ENROLLMENT_WITHDRAWN`).
- An enrolment with a hold already in force is refused (`ALREADY_RESTRICTED`, `409`).
- Only a student can be restricted (`NOT_A_STUDENT`, `422`).
- A record is lifted once (`ALREADY_RELEASED`, `409`). It stays in the list as history, with who lifted it, when and why; `Restriction::delete()` throws.
- Lifting an automatic record (overdue instalment) clears no hold: the administrator's flag stays set while another administrator hold remains on the enrolment.
- An account-wide record cannot be lifted here (`ACCOUNT_RESTRICTION`); reactivate the account instead.
- The student and instructor roles, and signed-out callers, are refused on every route with nothing changed.
- Applying and lifting take the student's payment lock, so a payment arriving at the same moment cannot interleave with them.

## Not yet in production

The `restrictions` table's migration is unapproved and not run in production, and neither is any of this code. Nothing here has been deployed.
