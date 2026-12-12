# API Documentation

This document provides details on the custom API endpoints used in the Cohort Enrollment Platform, served by the Laravel backend.

What is common to every endpoint (request rules, response and error shapes, paging, and which endpoints belong to which family) is the [API integration contract](./API_CONTRACT.md). A test fails the build when the frontend calls a route the backend does not have.

## Authentication

Authentication is handled via Laravel Sanctum. The client must send a bearer token in the `Authorization` header for protected routes.

`Authorization: Bearer <api-token>`

## Authorization

Protected API operations use server-side role permissions and resource policies. Students can access only their own enrollment, payment, submission, and grade records; instructors can manage only their courses and cannot read student financial records; administrative operations are restricted to admins. See the [permissions matrix](./RBAC.md) for the complete, test-checked role model.

The machine-checkable route-to-permission mapping lives in `backend/config/rbac.php` and is verified by `backend/tests/Feature/RbacMatrixTest.php`.

Authorization denials return HTTP 403:

```json
{
  "code": "FORBIDDEN",
  "message": "Forbidden."
}
```

An instructor who requests another instructor's course, assignment or submission receives this 403. Requests for a missing resource, or by a student for another student's record, return HTTP 404 so the existence of another student's data is not disclosed:

```json
{
  "code": "NOT_FOUND",
  "message": "Resource not found."
}
```

## Endpoints

### Student grades and results (#59)

`GET /api/student/results` requires an authenticated student with `portal.student` and `assignment.read.self`. It returns an array of courses with results. Only the signed-in student's released grades from courses they are enrolled in are included. Assignment results require `grades.released_at`; quiz results require both a released grade and the quiz's configured results release condition to have been met. Releasing the grade or quiz makes it appear on the next request.

```json
[
  {
    "course_id": "uuid",
    "course_title": "Web Development",
    "results": [
      {
        "id": "uuid",
        "type": "assignment",
        "title": "Accessible page",
        "score": "82.00",
        "max_score": "100.00",
        "feedback": "Good reasoning.",
        "released_at": "2026-12-08T12:00:00.000000Z"
      }
    ]
  }
]
```

Quiz results use `type: "quiz"` and include `questions` with the question prompt, earned and possible score, correctness (when marked), and per-question feedback. A course with no released results is omitted; no released results returns `[]`. Student assignment detail (`GET /api/student/assignments/{id}`) and submission detail (`GET /api/student/submissions/{id}`) also omit an unreleased grade. A student requesting another student's submission receives `404`.

### Payment verification (#45)

A payment is confirmed only when the server has asked the provider about it. Nothing sent by the browser or in a webhook body sets an amount, a currency or a status, and there is no manual confirmation.

| Path | Method and route | Who |
| --- | --- | --- |
| Browser return | `POST /api/payments/verify` | The paying student, signed in or holding the single-use `state` token |
| Provider webhook | `POST /api/webhooks/paystack` | Paystack, signed with `x-paystack-signature` (HMAC SHA-512 of the body) |
| Administrator check | `POST /api/admin/payments/{id}/reverify` | `admin.manage`, with a `reason` |

All three use `App\Support\Payments\PaymentSettlement`.

#### `POST /api/payments/verify`

**Authentication:** the route is public. With a bearer token, the signed-in user must be the student who owns the payment. Without one, `state` (from the checkout return address) is required; payments created before `state` existed need `enrollment_intent_id` instead. Limited to 10 requests a minute per user, or per address when signed out.

**Request body:**

| Field | Rules |
| --- | --- |
| `reference` | Required, string, at most 255. The payment reference. |
| `state` | Optional, string, at most 255. |
| `enrollment_intent_id` | Optional UUID of an existing enrollment intent. |

No course or amount is accepted: both come from the stored payment.

**200:**

```json
{ "user": { "id": 1, "role": "student", "…": "…" }, "token": "…", "course": { "id": "…", "start_date": "2026-01-12T00:00:00.000000Z" } }
```

`token` is `null` for a signed-in caller, for a student whose account is not `active`, and for one whose account changed while the payment was being checked.

**Errors:**

| Status | `code` | When |
| --- | --- | --- |
| 402 | `PAYMENT_PENDING` | The provider has not completed the payment. Nothing changed. |
| 402 | none | Failed at the provider, or the amount or currency did not match (see below). The `message` says which. |
| 403 | `ACCOUNT_MISMATCH` | Signed in as someone other than the payer. |
| 403 | `FORBIDDEN` | Unknown reference, missing or wrong `state`, or the payer is not a student. |
| 404 | | The payment's course no longer exists. |
| 409 | `VERIFY_LINK_USED` | A signed-out caller used a `state` link that has already signed someone in. |
| 422 | | Invalid request body. |
| 429 | | Too many requests. |
| 501 | | The payment gateway is unsupported or not configured. |
| 502 | | The provider could not be reached. Nothing changed. |

#### `POST /api/webhooks/paystack`

Only `charge.success` is acted on, and only its reference is read. `200` when settled, or when the payment was already confirmed; `400` for a failed or mismatched payment, a bad payload or an unconfigured gateway; `401` for a bad signature; `404` for an unknown reference; `409` while the provider still reports it unfinished; `502` when it could not be processed. Paystack delivers again after a non-2xx answer.

#### When the provider reports a different amount or currency

| What the provider reports | Payment | Credited |
| --- | --- | --- |
| Another currency (checked first) | `failed` | Nothing. Nothing is converted. |
| Less than expected | `failed` | Nothing. |
| More than expected | `successful` | The expected amount only. The difference is not credited and not refunded automatically. |

The payment's expected amount and currency, and the enrolment's agreed total, are never changed. Each case writes a `payment.verification_mismatch` audit entry and a flagged review on the payment, once per payment and set of reported values, however many times it is delivered. A confirmed payment is not examined again, so nothing about it changes. A response that names no currency is accepted if the amount is sufficient.

`GET /api/admin/payments/reconciliation` lists these under `verification_mismatches`: `total`, and `payments`, each with `mismatches` (`kind` as `amount_below_expected`, `amount_above_expected` or `currency_differs`, `expected_amount_minor`, `expected_currency`, `provider_amount_minor`, `provider_currency`, `recorded_at`). The list is built from the audit entries, so a case stays listed after it has been reviewed.

### Sign-in, sign-out and the current user (#3)

One set of routes serves the student, instructor and administrator portals. A token is sent as `Authorization: Bearer <token>`. Behaviour, lifetimes and the restricted-account rules are in [AUTHENTICATION.md](./AUTHENTICATION.md).

| Route | Body | Answers |
| --- | --- | --- |
| `POST /api/register` | `name`, `email`, `phone`, `password` | `201` with `next_step` and `enrollment_intent_id`; no token. Always creates a `student`: a `role` in the request is ignored. `422`, `429`. |
| `POST /api/login` | `email`, `password`, `login_as` (`student`, `instructor` or `admin`) | `200` with `user` and `token`; or `next_step: select-course` and no token for a student who has not finished enrolling. `401` for a wrong password or an unknown address, with the same body. `403 ROLE_MISMATCH` when `login_as` is not the account's role, `403 ACCOUNT_RESTRICTED`, `409 ACCOUNT_CHANGED`, `429 TOO_MANY_ATTEMPTS`. A student whose course access is paused can still sign in. |
| `GET /api/user` | none | The signed-in account, including `role`, which the portals route by. `401` without a valid token. |
| `POST /api/logout` | none | `200`. Deletes the presented token, so it then answers `401` everywhere. Other sessions of the account are unaffected. Allowed for a restricted or unpaid account. |
| `POST /api/password/reset-request` | `email` | `200` with the same message for every address. |
| `POST /api/password/reset` | `email`, `token`, `password`, `password_confirmation` | `200`, or `422` for an invalid or used link. Ends every session of the account. |

Email verification is below. Password change for a signed-in user is `POST /api/user/password`.

### Email verification (#3)

Public routes; behaviour and configuration are described in [AUTHENTICATION.md](./AUTHENTICATION.md).

| Route | Body | Answers |
| --- | --- | --- |
| `POST /api/email/verification-notification` | Signed out: `{ "email" }`. Signed in: none. | Signed out: `200` with the same message for every address. Signed in: `200 VERIFICATION_SENT` or `ALREADY_VERIFIED`, `403 ACCOUNT_RESTRICTED`, `502 EMAIL_NOT_SENT`. Either: `422`, `429`, `503 EMAIL_VERIFICATION_UNAVAILABLE`. |
| `POST /api/email/verify` | `{ "email", "token" }` | `200 EMAIL_VERIFIED` or `ALREADY_VERIFIED`, `422 INVALID_VERIFICATION_LINK`, `429`. |

`POST /api/register` adds `email_verification`: `requested` or `unavailable`.

### Deactivating and reactivating an account (#30)

`POST /api/users/{id}/deactivate` and `POST /api/users/{id}/reactivate` (`admin.manage`). Both require `reason` (string, 3 to 500 characters); a request without it is refused with `422`. **This is a change: earlier clients sent no body.**

- Deactivation sets `status` to `suspended` (a different restriction already on the account is kept), ends every session, and withdraws unused password reset, email verification and administrator invitation links. Nothing is deleted.
- Reactivation undoes `suspended` only (`409 STATUS_NOT_REACTIVATABLE` otherwise). A student without a completed enrolment returns to `pending`. The role is unchanged. An account restriction already on record in `restrictions` is released; deactivation does not create one (#33).
- Refusals: `400 SELF_DEACTIVATION`, `400 PROTECTED_ADMIN`, `403` for an actor who is no longer an active administrator, and `409 LAST_ADMIN` for a change that would leave none.
- Each change is audited as `user.deactivated` or `user.reactivated` with the administrator, the account, the reason and the time.

`GET /api/users/{id}` includes `is_protected`.

`GET /api/admin/roles` (`admin.manage`) lists the roles, lowest authority first: `{ "data": [{ "role", "rank", "permissions": [...], "can_grant": [...], "users": { "total", "active" } }] }`. A role an actor may not give is refused with `403` and `code: ROLE_GRANT_NOT_ALLOWED`. Rules: [RBAC.md](./RBAC.md), "Role assignment".

### Instructor assignments (#37)

Administrators assign instructors to courses for a period. All five endpoints require `admin.manage`; anyone else receives `403`. An assignment is **current** from `starts_on` up to and including `ends_on` (open-ended when `ends_on` is `null`), and only a current assignment lets an instructor work on the course. Assignments are ended, never deleted, and every change is written to the audit log.

Each assignment is returned as:

```json
{
  "id": "uuid",
  "course_id": "uuid",
  "instructor": { "id": 12, "name": "Efua Darko", "email": "efua@example.com", "avatar_url": null },
  "role": "lead",
  "starts_on": "2026-09-14",
  "ends_on": "2026-12-31",
  "status": "current",
  "assigned_by": { "id": 1, "name": "Admin" },
  "created_at": "2026-09-01T10:00:00+00:00",
  "updated_at": "2026-09-01T10:00:00+00:00"
}
```

- `role`: `lead` or `assistant`.
- `status` (as of today): `upcoming`, `current`, `ended`, or `cancelled` (ended before it gave a full day of access; its `ends_on` is the day before `starts_on`).

| Method and path | Purpose |
| --- | --- |
| `GET /api/admin/instructors` | Instructor accounts that can be assigned (not restricted): `{ "data": [{ id, name, email, avatar_url }] }`. |
| `GET /api/admin/courses/{courseId}/instructors` | Every assignment of the course, newest period first: `{ "data": [assignment, ...] }`. |
| `POST /api/admin/courses/{courseId}/instructors` | Assign. Body: `instructor_id` (required), `starts_on` (required, `YYYY-MM-DD`), `ends_on` (optional, on or after `starts_on`), `role` (optional, default `lead`), `reason` (optional, recorded). Returns `201 { "data": assignment }`. |
| `PUT /api/admin/course-instructors/{id}` | Change `role`, `starts_on` or `ends_on` (send `null` to make it open-ended), with an optional `reason`. The course and instructor cannot change. Returns `{ "data": assignment }`. |
| `POST /api/admin/course-instructors/{id}/end` | End now, with an optional `reason`. A current assignment gives no access from today (`ends_on` becomes yesterday); an upcoming one is cancelled. Returns `{ "data": assignment }`. |

Refusals use `{ "message", "code" }`:

| Status | `code` | When |
| --- | --- | --- |
| 422 | `NOT_AN_INSTRUCTOR` | The user is not an instructor account. |
| 409 | `INSTRUCTOR_ACCOUNT_RESTRICTED` | The instructor account is restricted. |
| 422 | `INVALID_ASSIGNMENT_PERIOD` | The end date is before the start date. |
| 409 | `ASSIGNMENT_OVERLAP` | The instructor already holds an assignment to this course for part of that period (`conflicting_assignment_id`). |
| 409 | `ASSIGNMENT_ALREADY_STARTED` | Moving the start date of an assignment that is already current. |
| 409 | `ASSIGNMENT_ENDED` | Changing or ending an assignment that has ended or was cancelled. |

`GET /api/admin/courses` also returns each course's `current_instructors` (`id`, `name`, `full_name`, `email`, `avatar_url`, and `pivot` with `role`, `starts_on`, `ends_on`).

### Cohort management (#34)

All endpoints require `admin.manage`; anyone else receives `403`. A cohort is `draft` (as created), `active` or `archived`. Draft can be activated; draft and active can be archived. There is no delete and no way back from `archived`, and an archived cohort cannot be changed. Every change is written to the audit log.

A cohort is returned as `id`, `code`, `name`, `description`, `starts_on`, `ends_on` (`null` = open-ended), `status`, `archived_at`, `courses_count`, `enrollments_count`. A single cohort also carries `courses`: `[{ id, title, status, enrollments_count }]`, where the count is this cohort's enrolments for that course.

| Method and path | Purpose |
| --- | --- |
| `GET /api/admin/cohorts` | Paged list, newest start first. Query: `status` (`draft`, `active`, `archived` or `all`; **without it, draft and active only**), `search` (code or name), `page`, `per_page` (at most 100). |
| `POST /api/admin/cohorts` | Create a draft. Body: `code`, `name`, `starts_on` (`YYYY-MM-DD`); optional `ends_on`, `description`. `201 { "data": cohort }`. |
| `GET /api/admin/cohorts/{id}` | `{ "data": cohort }`. Archived cohorts are returned too. |
| `PUT /api/admin/cohorts/{id}` | Change any of `code`, `name`, `description`, `starts_on`, `ends_on`; send only what changes. `status` and `archived_at` are refused with `422`. |
| `POST /api/admin/cohorts/{id}/activate` | Draft to active. |
| `POST /api/admin/cohorts/{id}/archive` | Body: `reason` (3 to 500 characters). |
| `POST /api/admin/cohorts/{id}/courses` | Body: `course_id`. Adds a course. `201`. |
| `DELETE /api/admin/cohorts/{id}/courses/{courseId}` | Removes a course that none of the cohort's enrolments is for. |
| `POST /api/admin/cohorts/{id}/enrollments` | Body: `enrollment_ids` (1 to 100), `reason`. All are added or none. `201 { "added": n }`. |
| `POST /api/admin/cohorts/{id}/enrollments/{enrollmentId}/remove` | Body: `reason`. Takes the enrolment out of the cohort; the enrolment itself stays. |

`code` is stored in upper case, is unique, has at most 32 characters, and is letters and numbers separated by single hyphens or underscores. An enrolment joins only a cohort that offers its course and belongs to one cohort at a time. Adding or removing it changes `cohort_id` only: status, price, balance, payments and installments are not touched.

Refusals use `{ "message", "code" }`:

| Status | `code` | When |
| --- | --- | --- |
| 422 | `INVALID_COHORT_PERIOD` | The end date would be before the start date. |
| 409 | `DUPLICATE_COHORT_CODE` | Two requests took the same code at once (a code already in use is normally a `422` validation error). |
| 409 | `INVALID_STATE` | Activating a cohort that is not a draft, or archiving an archived one. |
| 409 | `COHORT_ARCHIVED` | Changing an archived cohort. |
| 409 | `ALREADY_IN_COHORT` | The course or enrolment is already in this cohort. |
| 409 | `ENROLLMENT_IN_ANOTHER_COHORT` | The enrolment belongs to a different cohort (`enrollment_id`). |
| 422 | `COURSE_NOT_IN_COHORT` | The enrolment is for a course the cohort does not offer (`enrollment_id`). |
| 422 | `ENROLLMENT_NOT_FOUND` | One of the enrolment ids does not exist. |
| 409 | `COHORT_COURSE_HAS_ENROLLMENTS` | Removing a course that enrolments in the cohort are for, whatever their status (`enrollments_count`). |
| 404 | `NOT_IN_COHORT` | Removing a course or enrolment that is not in the cohort. |

Audit events: `cohort.created`, `cohort.updated`, `cohort.activated`, `cohort.archived`, `cohort.course_added`, `cohort.course_removed`, and one `enrollment.cohort_changed` per enrolment, with the student as its subject.

The administrator enrolment endpoints now return `cohort` (`{ id, code, name, status }` or `null`), and `GET /api/enrollments` accepts `cohort_id` (a cohort id, or `none` for enrolments without a cohort).


## Audit log (#9)

`GET /api/admin/audit-logs`, `/{id}` and `/events` (administrators only, read only). The audited actions, the record and the filters are in [AUDIT.md](./AUDIT.md).

## Finding users (#29)

Administrators only (`admin.manage`). Both are read only; accounts are changed through `/api/users`.

| Method and path | Does |
| --- | --- |
| `GET /api/admin/users` | Newest first. `search` matches part of the name, full name or email; `role` (`student`, `instructor`, `admin`) and `status` (`active`, `pending`, `suspended`) can be combined. Paged with `page`, `per_page` (default 25, at most 100). `counts` holds the number of accounts of each role, ignoring the filters |
| `GET /api/admin/users/{id}` | The profile with `enrollments` (course, cohort, payment and access state), `notices` (placed on this account and live now) and `restrictions` (records not yet released) |

`GET /api/users` is unchanged and still returns an unpaginated array.

## Instructor courses (#66)

Only instructors (`portal.instructor`). Both endpoints use `InstructorScope`, so the list is exactly the courses the instructor holds a current assignment for (drafts included), and it changes as soon as an assignment starts, is re-dated or ends.

| Method and path | Purpose |
| --- | --- |
| `GET /api/instructor/courses` | `{ "data": [course, ...] }`, ordered by title. |
| `GET /api/instructor/courses/{id}` | `{ "data": course }` with `description`, `price`, `currency` and `max_students` added. `403` when the instructor does not teach the course today, `404` when it does not exist. |

```json
{
  "id": "9b1d…",
  "title": "Web Development Foundations",
  "slug": "web-development-foundations",
  "short_description": "Build sites",
  "thumbnail_url": null,
  "status": "published",
  "start_date": "2026-09-14T00:00:00+00:00",
  "end_date": null,
  "modules_count": 4,
  "students_count": 42,
  "assignment": { "role": "lead", "starts_on": "2026-09-14", "ends_on": "2026-12-18" }
}
```

`students_count` counts active enrolments. `GET /api/assignments` lists, for an instructor, the assignments of these courses (plus their own course-less ones), and `GET /api/courses?instructor_id=` filters the catalogue by current assignment rather than by who created the course.

## Instructor dashboard (#65)

`GET /api/instructor/dashboard` (instructors only, `portal.instructor`). Everything in it is limited to the courses the instructor teaches today (`InstructorScope`), so a course whose assignment has ended drops out at once.

| Key | Contents |
| --- | --- |
| `courses` | The same list as `GET /api/instructor/courses`, each with `students_count` (active enrolments). |
| `stats` | `courses`, `students` (distinct students with an active enrolment in those courses), `waiting_to_grade` (submissions without a grade), `submitted_today`, `due_this_week` (assignments due in the next 7 days). |
| `submissions_this_week` | Seven `{ date, count }` entries, Sunday to Saturday of the current week. |
| `marking` | `{ marked, waiting }` for submissions made this week. |
| `next_session` | The running or next `scheduled`/`live` session (`id`, `title`, `course_id`, `course_title`, `scheduled_at`, `duration_minutes`, `status`, `meeting_link`), or `null`. |
| `deadlines` | Up to 5 upcoming assignments, soonest first (`id`, `title`, `course_id`, `course_title`, `due_at`, `submissions_count`). |
| `grading_queue` | Up to 5 ungraded submissions, oldest first (`submission_id`, `assignment_id`, `assignment_title`, `course_title`, `student { id, name, avatar_url }`, `submitted_at`, `late_by_minutes`, 0 when on time). These are the items that need the instructor's action. |

Lesson progress is now recorded (#55, see `docs/COURSE_PROGRESS.md`), but this dashboard does not show student progress or quiz figures yet; they can be added with #65 and #73.

## Administrator dashboard (#28)

`GET /api/admin/metrics` (administrators only, `admin.manage`) returns everything the dashboard shows in one response. `today` (`YYYY-MM-DD`, the viewer's date, default the server's) sets the month and week periods. A part marked "or `null`" is `null` when the server could not read it; the rest still loads.

| Key | Contents |
| --- | --- |
| `counts.users` | `total`, `student`, `instructor`, `admin`. Every account, whatever its status. |
| `counts.courses` | `total`, `published`, `draft`, `archived`. Published means the flag or the status says so. |
| `counts.cohorts` | `total`, `draft`, `active`, `archived`, or `null`. |
| `counts.enrollments` | Every enrolment except failed and withdrawn ones. |
| `collections` | Successful payments by currency for `this_month`, `last_month` (up to the same day) and seven `weeks` (Monday to Sunday), or `null`. |
| `outstanding` | As `GET /api/admin/payments/outstanding`, or `null`. |
| `attention` | `overdue_installments { total, truncated }` and `reconciliation { total }`, each or `null`. |
| `recent_activity` | The four newest audit entries, or `null`. |

The earlier keys (`metrics`, `trend`, `top_courses`, `recent_enrollments`) are unchanged, except that `metrics.total_courses` now follows the same rule as `counts.courses.published`. `months` (1 to 24) still sets the length of `trend`.

## Student restrictions (#63)

`GET /api/student/restrictions` (students only, `portal.student` + `financial.read.self`). Lists the student's current (not withdrawn) enrolments whose learning access is paused, by course title.

```json
{ "data": { "restricted": true, "restrictions": [ { "course_id": "…", "course_title": "Web Development", "cause": "overdue_balance", "…": "…" } ] } }
```

| Field | Meaning |
| --- | --- |
| `cause` | `admin_hold` when an administrator locked the enrolment (`access_locked`), otherwise `overdue_balance`. A hold wins when both apply. |
| `overdue`, `admin_hold` | Each rule on its own (same checks as `EnrollmentAccessService::isOverdue` / `isManuallyRestricted`). |
| `can_pay_to_release` | `true` only for an overdue balance without a hold: paying it releases access as soon as the payment is verified. |
| `currency`, `total_price`, `amount_paid`, `balance_due` | The enrolment's money figures. |
| `payment_deadline`, `paused_since`, `days_overdue` | When the balance was due; `paused_since` is that deadline when overdue, else `null`. |

The same rules return `403` with `OUTSTANDING_BALANCE` (sent to `/pay-balance/:courseId`) or `ACCESS_RESTRICTED` (sent to `/dashboard/access`) from course content. Account-wide restriction (`ACCOUNT_RESTRICTED`) is not listed here yet; separating it from course restrictions is #33.

## Student notices (#62)

`GET /api/student/notices` (students only, `portal.student` + `notice.read.self`). The notices an administrator placed on the signed-in account that are visible now, newest first. Readable while a course is paused.

```json
{ "data": [ { "id": "…", "title": "Bring your ID", "body": "…", "category": "account", "published_at": "…", "expires_at": null } ] }
```

- Listed: `audience: student` notices for this account in the `live` phase. Draft, scheduled, expired, unpublished and archived notices are not.
- There is no separate "resolved" state yet (#32): unpublishing or archiving a notice takes it off the list.
- Course-wide and all-student notices are not returned.
- `body` is plain text and must be shown as text, never as markup.
- A deactivated account, or a student with no current enrolment, cannot use the portal, so cannot read notices.

## Student installment schedule (#43)

`GET /api/student/enrollments/{enrollment}/installments` (students only, `portal.student` + `financial.read.self`). The student's own schedule for one enrolment, with the enrolment's total, paid amount and balance in minor units; `installments` is `[]` when none was issued. Each installment also has `overdue` (boolean) and `days_overdue` (whole days since its grace period ended, `0` unless overdue), and `data.overdue` totals them: `{ installments, outstanding_minor }`. `GET /api/student/enrollments` adds `overdue_installments` to each enrolment. How overdue is decided and kept: [OVERDUE_DETECTION.md](OVERDUE_DETECTION.md). Another student's enrolment, an unknown id or a withdrawn enrolment is `404`. Shape, statuses and how schedules are generated: [implementation/PHASE_3_INSTALLMENT_SCHEDULES.md](implementation/PHASE_3_INSTALLMENT_SCHEDULES.md).

## Course information and learning materials (#67)

All of these need `teaching.manage` and are limited to administrators and the instructors currently assigned to the course (`CoursePolicy::teach`); any other course returns `403`.

**Course fields.** `PUT /api/courses/{id}` accepts `title`, `short_description`, `description` and the thumbnail from an instructor. `price`, `price_minor`, `currency`, `start_date`, `end_date`, `duration_weeks`, `status` and `published` are administrator-only: if an instructor sends any of them the request is refused with `403`, `code: ADMIN_ONLY_FIELDS` and the `fields` it named, and nothing is saved. Assigned instructors can edit draft courses too.

**Publication and visibility.** An administrator manages every course. `status` (`draft`, `published`, `archived`) and `published` must agree if both are sent (`422` otherwise); unpublishing removes a course from the catalogue and keeps every enrolment. Rules, the start-date override and the audit events: [COURSE_MANAGEMENT.md](./COURSE_MANAGEMENT.md).

**Creating a course.** A course an instructor creates with `POST /api/courses` is an unpublished draft with no price, in the platform currency: `price`, `price_minor`, `currency`, `status` and `published` are ignored, and an administrator sets them afterwards. `start_date` is still required.

**Changing an assignment's course.** `PUT /api/assignments/{id}` refuses an instructor who sends `course_id: null` for an assignment that has a course (`403`), and one who changes the course of an assignment with submissions (`409`, `code: ASSIGNMENT_HAS_SUBMISSIONS`). Submissions on an assignment without a course can be read only by an administrator.

**Materials.** Stored in `resources`, now with `published` (new materials start as drafts), `position`, `original_name` and `size_bytes`.

| Method and path | Does |
| --- | --- |
| `GET /api/courses/{courseId}/materials` | Every material, drafts included, in order. |
| `POST /api/courses/{courseId}/materials` | Multipart: `title`, optional `description` and `published`, and either `file` or `url` (http/https). Added at the end. `201`. An instructor's `url` may not point at a file stored by this application unless it is this course's upload or an older upload no other course uses (`422`). |
| `PUT /api/courses/{courseId}/materials/{id}` | `title`, `description`, `published`. |
| `POST /api/courses/{courseId}/materials/{id}/file` | Replace the file, keeping title, place and publication. |
| `DELETE /api/courses/{courseId}/materials/{id}` | Remove it. The stored file stays on the private disk, since lesson text may link to it. `204`. |
| `PUT /api/courses/{courseId}/materials/order` | `ids`: every material of the course exactly once, in the new order. |

Each material is returned as `id`, `course_id`, `title`, `description`, `type` (`file` or `link`), `published`, `position`, `file_name`, `file_extension`, `size_bytes`, `url` (a short-lived signed download link for files) and `updated_at`.

Files use the shared course-material rules (`UploadRules::COURSE_MATERIAL`: pdf, doc, docx, ppt, pptx, xls, xlsx, zip, png, jpg, jpeg, webp, mp4; content checked; at most 10 MB) and are stored privately under `course-files/{courseId}/` with a random name. Students get only published materials from `GET /api/courses/{courseId}/resources`, in the instructor's order, and `GET /api/resources/{id}/download` returns `404` for a draft unless the caller teaches the course. Every change is recorded in the audit log (`course.material.added`, `.updated`, `.replaced`, `.removed`, `.reordered`).

## Quiz authoring (#72)

All of these need `teaching.manage` and are limited to administrators and the instructors currently assigned to the quiz's course (`CoursePolicy::teach`); any other course returns `403`. Question types, configuration, publication and the rule for editing a quiz that has attempts: [QUIZ_AUTHORING.md](QUIZ_AUTHORING.md).

| Method and path | Does |
| --- | --- |
| `GET /api/courses/{courseId}/quizzes` | The course's quizzes, drafts included, archived ones left out. |
| `POST /api/courses/{courseId}/quizzes` | `title` plus any configuration. A draft. `201`. |
| `GET /api/quizzes/{id}` | The quiz with its questions, options, correct answers and model answers. |
| `PUT /api/quizzes/{id}` | Configuration: `title`, `instructions`, `module_id`, `opens_at`, `closes_at`, `duration_minutes`, `max_attempts`, `attempt_scoring`, `pass_marks`, `shuffle_questions`, `results_release`. |
| `DELETE /api/quizzes/{id}` | `{"data": {"outcome": "deleted" or "archived"}}`; archived when it has attempts. |
| `POST /api/quizzes/{id}/publish` and `/unpublish` | Show it to students or return it to draft. `422` with the reasons when it is incomplete or has attempts. |
| `POST /api/quizzes/{id}/questions` | `type`, `prompt`, `marks`, and by type `options`, `correct_answer`, `accepted_answers`, `case_sensitive`, `model_answer`. `201`. |
| `PUT /api/quizzes/{id}/questions/{questionId}` | The same fields (the type cannot change). With attempts only `prompt` and `model_answer`. |
| `DELETE /api/quizzes/{id}/questions/{questionId}` | Refused with attempts. |
| `PUT /api/quizzes/{id}/questions/order` | `ids`: every question exactly once. |

Every answer is `{"data": quiz}`, the quiz with `questions`, `questions_count`, `attempts_count`, `total_marks` and `locked`.

## Taking quizzes (#58)

Students only (`portal.student` and `quiz.take.self`), on published quizzes of courses they are enrolled in. A draft, archived or other course's quiz, and another student's attempt, are `404`. A course the student's access to is paused (payment, restriction, start date) is refused with that course's usual `403` and `code`. Timing, the interrupted-attempt rule and marking: [QUIZ_PARTICIPATION.md](QUIZ_PARTICIPATION.md).

| Method and path | Does |
| --- | --- |
| `GET /api/student/quizzes` | Published quizzes with `availability` (`upcoming`, `open`, `closed`), attempts used and remaining, `in_progress_attempt_id`, `can_start` and, when not, `blocked: {code, message}`. |
| `GET /api/student/quizzes/{id}` | The same plus `instructions` and the student's own `attempts`. |
| `POST /api/student/quizzes/{id}/attempts` | Starts an attempt (`201`), or returns the one in progress (`200`). `403` with `code` `QUIZ_NOT_OPEN`, `QUIZ_CLOSED` or `ATTEMPTS_EXHAUSTED`. |
| `GET /api/student/quiz-attempts/{id}` | The attempt. While in progress: `questions` (no correct answers), the `answers` saved so far, `expires_at`, `server_time` and `seconds_remaining`. If time is up it is submitted first. |
| `PUT /api/student/quiz-attempts/{id}/answers` | `answers`: a list of `{question_id, selected_option_ids}` or `{question_id, answer_text}`; each overwrites the earlier answer to that question. `409` with `code` `ATTEMPT_EXPIRED` (time is up; the attempt was submitted with what was saved) or `ATTEMPT_ENDED`. |
| `POST /api/student/quiz-attempts/{id}/submit` | Optional final `answers`, then submits. Safe to repeat. After the deadline the answers in the request are not saved. |

An attempt's `status` is `in_progress`, then `graded` (nothing left for an instructor to mark) or `awaiting_review`. `timed_out` says it ended by the clock. `result` (`score`, `total_marks`, `passed`) is present only on a graded attempt whose quiz's results are released.

## Announcements (#40)

`GET /api/student/announcements` (permission `portal.student`) returns up to 20 live announcements addressed to the signed-in student, newest first: `data[]` of `id`, `title`, `content` (plain text), `audience`, `audience_name` (the course or cohort name, or `null`) and `published_at`.

Administrators manage them under `/api/admin/announcements`: see the [admin API contracts](./implementation/PHASE_3_ADMIN_BACKEND_API_CONTRACTS.md), section 5.

## Notifications (#7)

`GET /api/notifications`, `GET /api/notifications/unread-count`, `POST /api/notifications/{id}/read`, `POST /api/notifications/read-all` and `DELETE /api/notifications/{id}` act on the signed-in account's own notifications in any role; `POST /api/admin/notifications` lets an administrator write to one account. Parameters, responses and the list of notification-raising events are in [NOTIFICATIONS.md](./NOTIFICATIONS.md).

## Modules and lessons (#68)

All of these need `teaching.manage` and are limited to administrators and the instructors currently assigned to the course (`CoursePolicy::teach`); any other course returns `403`. A module or lesson id from another course returns `404`. Every change returns the whole outline as `{ data: { course_id, modules } }`.

`course_modules` and `course_lessons` now have `published` and `deleted_at`. Existing rows were left published; modules and lessons created here start as drafts.

| Method and path | Does |
| --- | --- |
| `GET /api/courses/{courseId}/modules` | The outline, drafts included, in order. |
| `POST /api/courses/{courseId}/modules` | `title`, optional `description`. Added at the end as a draft. `201`. |
| `PUT /api/courses/{courseId}/modules/{id}` | `title`, `description`, `published`. |
| `DELETE /api/courses/{courseId}/modules/{id}` | Archive the module and its lessons (see below). |
| `PUT /api/courses/{courseId}/modules/order` | `ids`: every module of the course exactly once, in the new order. |
| `POST /api/courses/{courseId}/modules/{id}/lessons` | `title`, optional `description`, `content` and `published` (default false). Added at the end. `201`. |
| `PUT /api/courses/{courseId}/modules/{id}/lessons/order` | `ids`: every lesson of the module exactly once, in the new order. |
| `PUT /api/courses/{courseId}/lessons/{id}` | `title`, `description`, `content`, `published`. |
| `DELETE /api/courses/{courseId}/lessons/{id}` | Archive the lesson. |

Each module is returned as `id`, `title`, `description`, `published`, `position` and `lessons`; each lesson as `id`, `module_id`, `title`, `description`, `content`, `published`, `visible_to_students`, `position` and `updated_at`.

An instructor's lesson `content` may not link an older upload that belongs to another course (`422`).

**What students see.** A lesson reaches students only when both it and its module are published. `GET /api/courses/{id}/curriculum` leaves out draft modules and draft lessons for everyone except the people who teach the course, who also get a `published` field on each; `GET /api/student/courses/{id}/dashboard` lists published modules only. Both follow the instructor's order.

**Lesson completion and progress (#55).** `PUT` and `DELETE /api/student/courses/{courseId}/lessons/{lessonId}/completion` mark a lesson complete or not for the signed-in student (repeatable; `404` unless enrolled and the lesson is visible in the course; `503` before the migration has run). `GET /api/student/dashboard`, `GET /api/student/courses` and `GET /api/student/courses/{courseId}/dashboard` all return the same `progress_percentage`, `completed_lessons` and `total_lessons`; the last also marks each lesson `completed`. The definition and rules are in `docs/COURSE_PROGRESS.md`.

**Removal rule.** Removing a module or lesson never erases it. It is archived (soft deleted): it disappears for students and from the editor, but the row and its id stay, so progress recorded against it (#55) is kept. Removing a module archives its lessons too. The administrator's whole-curriculum save (`POST /api/admin/courses/{id}/curriculum`) follows the same rule for the rows it replaces, and keeps each module's and lesson's `published` value when it is sent (left out, it is published, as before).

Every change is recorded in the audit log (`course.module.added`, `.updated`, `.removed`, `.reordered`; `course.lesson.added`, `.updated`, `.removed`, `.reordered`). Lesson text is not copied into the log; `course.lesson.updated` names the fields that changed.
