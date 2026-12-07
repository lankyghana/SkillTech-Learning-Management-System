# API Documentation

This document provides details on the custom API endpoints used in the Cohort Enrollment Platform, served by the Laravel backend.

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

### `POST /api/verify-paystack`

This endpoint verifies a Paystack payment transaction and creates a course enrollment for the user.

**Method:** `POST`

**Authentication:** Required.

**Request Body:**

```json
{
  "reference": "string",
  "course_id": "string",
  "amount": "number"
}
```

- `reference` (string, required): The payment reference ID returned by Paystack after a transaction.
- `course_id` (string, required): The ID of the course the user is enrolling in.
- `amount` (number, required): The amount paid for the course. This should match the course price.

**Responses:**

- **200 OK:** The payment was successfully verified and the enrollment was created.
  ```json
  {
    "message": "Enrollment successful",
    "enrollment": { ... }
  }
  ```

- **400 Bad Request:** The request body is invalid or missing required fields.
  ```json
  {
    "error": "Invalid request body"
  }
  ```

- **401 Unauthorized:** The user is not authenticated.
  ```json
  {
    "error": "Unauthenticated."
  }
  ```

- **402 Payment Required:** The payment verification with Paystack failed.
  ```json
  {
    "error": "Payment verification failed"
  }
  ```

- **500 Internal Server Error:** An unexpected error occurred on the server.
  ```json
  {
    "error": "Internal server error"
  }
  ```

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

The platform does not record lesson progress or quizzes yet, so the dashboard has no progress or quiz figures; they can be added with #55 and #72/#73.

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

## Student installment schedule (#43)

`GET /api/student/enrollments/{enrollment}/installments` (students only, `portal.student` + `financial.read.self`). The student's own schedule for one enrolment, with the enrolment's total, paid amount and balance in minor units; `installments` is `[]` when none was issued. Another student's enrolment, an unknown id or a withdrawn enrolment is `404`. Shape, statuses and how schedules are generated: [implementation/PHASE_3_INSTALLMENT_SCHEDULES.md](implementation/PHASE_3_INSTALLMENT_SCHEDULES.md).

## Course information and learning materials (#67)

All of these need `teaching.manage` and are limited to administrators and the instructors currently assigned to the course (`CoursePolicy::teach`); any other course returns `403`.

**Course fields.** `PUT /api/courses/{id}` accepts `title`, `short_description`, `description` and the thumbnail from an instructor. `price`, `price_minor`, `currency`, `start_date`, `end_date`, `duration_weeks`, `status` and `published` are administrator-only: if an instructor sends any of them the request is refused with `403`, `code: ADMIN_ONLY_FIELDS` and the `fields` it named, and nothing is saved. Assigned instructors can edit draft courses too.

**Materials.** Stored in `resources`, now with `published` (new materials start as drafts), `position`, `original_name` and `size_bytes`.

| Method and path | Does |
| --- | --- |
| `GET /api/courses/{courseId}/materials` | Every material, drafts included, in order. |
| `POST /api/courses/{courseId}/materials` | Multipart: `title`, optional `description` and `published`, and either `file` or `url` (http/https). Added at the end. `201`. |
| `PUT /api/courses/{courseId}/materials/{id}` | `title`, `description`, `published`. |
| `POST /api/courses/{courseId}/materials/{id}/file` | Replace the file, keeping title, place and publication. |
| `DELETE /api/courses/{courseId}/materials/{id}` | Remove it. The stored file stays on the private disk, since lesson text may link to it. `204`. |
| `PUT /api/courses/{courseId}/materials/order` | `ids`: every material of the course exactly once, in the new order. |

Each material is returned as `id`, `course_id`, `title`, `description`, `type` (`file` or `link`), `published`, `position`, `file_name`, `file_extension`, `size_bytes`, `url` (a short-lived signed download link for files) and `updated_at`.

Files use the shared course-material rules (`UploadRules::COURSE_MATERIAL`: pdf, doc, docx, ppt, pptx, xls, xlsx, zip, png, jpg, jpeg, webp, mp4; content checked; at most 10 MB) and are stored privately under `course-files/{courseId}/` with a random name. Students get only published materials from `GET /api/courses/{courseId}/resources`, in the instructor's order, and `GET /api/resources/{id}/download` returns `404` for a draft unless the caller teaches the course. Every change is recorded in the audit log (`course.material.added`, `.updated`, `.replaced`, `.removed`, `.reordered`).
