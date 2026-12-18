# API integration contract (#6)

The agreement between the three portals (Student, Instructor, Admin) and the Laravel API. The portals call the API only as written here, and the backend answers only as written here, so that frontend and backend work can proceed in parallel without drift.

[API.md](./API.md) holds the detail of each endpoint (parameters, response fields, rules). This document holds what is common to all of them, and which endpoints belong to which family. [RBAC.md](./RBAC.md) holds who may call what.

## How the contract is kept

It is checked by tests that run with the rest of the backend suite in CI:

| Check | What it fails on |
| --- | --- |
| `FrontendRouteContractTest` | A request made by the frontend (`apiClient.get('/api/...')`, `api.post(...)` and the like, anywhere in `src/` except tests) whose method and path match no route in `backend/routes/api.php`. |
| | A route written in this document that does not exist, or a file in `src/services/` that this document does not name. |
| `ApiErrorShapeTest` | An error that is not `{ message, code?, errors? }`, or that discloses how the server failed. |
| `RbacMatrixTest` | A route missing from the permission matrix ([RBAC.md](./RBAC.md)). |

To add an endpoint: add the route and its permission, add the frontend call, and add the route to the table below. If a frontend call is written so that the check cannot read its path (a path built by a helper that is not in the same file, for example), write the path as a literal, or list the call in `UNREADABLE` in the test with a reason.

## Rules for every request

- **Base URL.** Same origin. The frontend never hard-codes a host. `src/services/apiClient.ts` takes paths that start with `/api/`; `src/lib/api.ts` (used by sign-in, registration and checkout) has `/api` as its base, so its paths start after it. Both reach the same routes.
- **Authentication.** `Authorization: Bearer <token>` from `POST /api/login`. A route that needs a sign-in answers `401` without one. Details: [AUTHENTICATION.md](./AUTHENTICATION.md).
- **Format.** Requests send and accept JSON (`Accept: application/json`). A file upload is `multipart/form-data`. PHP does not read a multipart `PUT`, so such an update is sent as `POST` with `_method=PUT`; the server routes it as the `PUT`. (The course editor does this.)
- **Identifiers.** Courses, enrolments, payments, quizzes and most other records have UUIDs. Users have integer ids.
- **Time.** ISO 8601 with an offset (`2027-01-06T09:00:00+00:00`). Dates without a time are `YYYY-MM-DD`.
- **Money.** Whole numbers in minor units (pesewas), named `*_minor`, with a `currency` code. Older fields in major units (`amount`, `balance_due`) are kept where a screen already reads them. Amounts in different currencies are never added together.
- **Permissions.** Every route has a permission in `backend/config/rbac.php`, and a student, instructor or administrator without it gets `403`.

## Responses

- A single record: `{ "data": { ... } }`.
- A list that is not paged: `{ "data": [ ... ] }`.
- A **paged list** (admin screens): `{ "data": [ ... ], "current_page", "per_page", "total", "last_page", "from", "to" }`. Reports add `totals`.
- A created record is `201`. A successful action with nothing to return is `200`.

### Paging, searching and sorting

Parameters are the same on every list that supports them:

| Parameter | Meaning |
| --- | --- |
| `page` | 1 or more. |
| `per_page` | 1 to 100. The default is 25. |
| `search` | Text matched against the names the screen shows. |
| `sort`, `direction` | A column the endpoint allows, and `asc` or `desc`. Anything else is `422`. |
| other filters | Named in the endpoint's own section of [API.md](./API.md). An unknown value is `422`. |

### Known older shapes

These predate the rule above and stay, because screens read them. A new endpoint must not copy them.

| Route | Shape |
| --- | --- |
| `GET /api/user` | The user itself, not wrapped. |
| `POST /api/login` | `{ "user", "token" }`, or `{ "message", "next_step", "enrollment_intent_id" }`. |
| `GET /api/student/enrollments` | A bare array. |
| `GET /api/courses` | A bare array of courses. With `per_page` (or `pageSize`), up to 100, Laravel's own page: `data`, `current_page`, `last_page`, `per_page`, `total`, and link fields. |

The administrator endpoints use Laravel API Resources (`app/Http/Resources/Admin`). The student and instructor endpoints return arrays built by the controller to the shape given for each in [API.md](./API.md); moving them to Resources is not part of this contract.

## Errors

Every error from `/api/*` is JSON:

```json
{ "message": "Text the screen can show.", "code": "MACHINE_READABLE", "errors": { "field": ["What is wrong."] } }
```

- `message` is always present and always a string. Show it, or the first field error. Never show axios text such as "Request failed with status code 403".
- `code` is present where the client acts on the kind of error. It is a string in upper case.
- `errors` is present for `422` only: field name to a list of messages.
- Other keys may add detail (`retry_after`, `next_step`) but never replace these. No error shows a stack trace, a file or a cause. (`APP_DEBUG` must be `false` in production. `.env.example` has it on for development.)

| Status | Meaning | Client behaviour |
| --- | --- | --- |
| `401` | Signed out, session ended or token revoked. | The client signs out and goes to the sign-in page. |
| `403` | Not allowed. `code`: `FORBIDDEN`, `ROLE_MISMATCH`, `ACCOUNT_RESTRICTED`, `ACCESS_RESTRICTED`, `OUTSTANDING_BALANCE`, `COURSE_NOT_STARTED` and others below. | Show the message. `OUTSTANDING_BALANCE` goes to payment, `ACCESS_RESTRICTED` to the access page. |
| `404` | Not found, or not yours. `code`: `NOT_FOUND`. Another user's record is deliberately the same answer. | Show "not found". |
| `405` | Wrong method. | A programming error; the drift check prevents it. |
| `409` | The record changed or is in a state that refuses this. | Reload and show the message. |
| `413` | Request larger than the server accepts. The body may not be JSON. | Show a size message. |
| `422` | Validation. `errors` by field. | Show beside the fields. |
| `429` | Too many requests. `Retry-After` header; sign-in adds `retry_after`. | Wait. |
| `500` | Unexpected. The message does not say why. | Show a general message. |

Error codes in use: `ACCESS_RESTRICTED`, `ACCOUNT_CHANGED`, `ACCOUNT_MISMATCH`, `ACCOUNT_RESTRICTED`, `ADMIN_ACTIVATION_REQUIRED`, `ADMIN_ONLY_FIELDS`, `ALREADY_ENROLLED`, `ALREADY_VERIFIED`, `ASSIGNMENT_HAS_SUBMISSIONS`, `ATTEMPTS_EXHAUSTED`, `BALANCE_CHANGED`, `COURSE_HAS_RECORDS`, `COURSE_NOT_STARTED`, `DOWNLOAD_LINK_INVALID`, `EMAIL_NOT_SENT`, `EMAIL_VERIFICATION_UNAVAILABLE`, `EMAIL_VERIFIED`, `ENROLLMENT_PRICE_UNDER_REVIEW`, `ENROLLMENT_WITHDRAWN`, `FORBIDDEN`, `GATEWAY_NOT_AVAILABLE`, `GATEWAY_UNAVAILABLE`, `INSTALLMENT_RESTRICTED`, `INVALID_ACTIVATION`, `INVALID_RESET_LINK`, `INVALID_VERIFICATION_LINK`, `INVITATION_NOT_SENT`, `MAIL_UNAVAILABLE`, `NOT_FOUND`, `OUTSTANDING_BALANCE`, `PASSWORD_RESET_UNAVAILABLE`, `PAYMENT_PENDING`, `QUIZ_CLOSED`, `QUIZ_NOT_OPEN`, `ROLE_MISMATCH`, `SELF_DEACTIVATION`, `STATUS_NOT_REACTIVATABLE`, `SUBMISSION_ALREADY_GRADED`, `TOO_MANY_ATTEMPTS`, `USER_HAS_RECORDS`, `VERIFICATION_SENT`, `VERIFY_LINK_USED`. Each is described next to the endpoint that returns it.

## Endpoint families

A route written as `METHOD /api/path` in the tables is checked against `backend/routes/api.php`. The list is representative of each family, not every route: the complete list is `php artisan route:list --path=api`, and the permission of each is in `backend/config/rbac.php`.

### Authentication and account

Portals: all. Services: `src/lib/api.ts`, the sign-in, registration, reset and verification pages and `authStore`. Detail: [AUTHENTICATION.md](./AUTHENTICATION.md), "Sign-in, sign-out and the current user" in [API.md](./API.md).

| Route | Permission |
| --- | --- |
| `POST /api/register`, `POST /api/login` | public |
| `POST /api/logout`, `GET /api/user`, `POST /api/user/profile`, `POST /api/user/password` | `account.self` |
| `POST /api/password/reset-request`, `POST /api/password/reset` | public |
| `POST /api/email/verify`, `POST /api/email/verification-notification` | public |
| `POST /api/admin-invitations/accept`, `GET /api/admin/check` | public |

### Courses and curriculum

Portals: public catalogue, instructor, student, admin. Services: `instructor.ts`, `instructorCourses.ts`, `curriculum.ts`, `courseMaterials.ts`, `studentCourse.ts`, `instructorDashboard.ts`, `uploads.ts`.

| Route | Permission |
| --- | --- |
| `GET /api/courses`, `GET /api/courses/{slugOrId}`, `GET /api/courses/{id}/curriculum` | public |
| `POST /api/courses`, `PUT /api/courses/{id}` | `teaching.manage` |
| `DELETE /api/courses/{id}` | `admin.manage` |
| `GET /api/courses/{courseId}/modules`, `POST /api/courses/{courseId}/modules`, `PUT /api/courses/{courseId}/lessons/{lessonId}` | `teaching.manage` |
| `GET /api/courses/{courseId}/materials`, `POST /api/courses/{courseId}/materials` | `teaching.manage` |
| `GET /api/courses/{courseId}/resources` | `course.resources.read` |
| `GET /api/student/courses`, `GET /api/student/courses/{courseId}/dashboard`, `GET /api/student/dashboard` | `portal.student` |
| `PUT /api/student/courses/{courseId}/lessons/{lessonId}/completion`, `DELETE /api/student/courses/{courseId}/lessons/{lessonId}/completion` | `portal.student`, `course.content.read` |
| `GET /api/instructor/courses`, `GET /api/instructor/courses/{id}`, `GET /api/instructor/courses/{id}/students`, `GET /api/instructor/dashboard` | `portal.instructor` |
| `POST /api/uploads` | `teaching.manage` |
| `GET /api/admin/courses`, `GET /api/admin/courses/{id}` | `admin.manage` |

### Enrolments and cohorts

Portals: student, admin. Services: `adminApi.ts`, `studentFees.ts`. Detail: [API.md](./API.md), cohorts (#34), enrolments (#36).

| Route | Permission |
| --- | --- |
| `GET /api/student/enrollments`, `GET /api/enrollment-status/{courseId}` | `enrollment.read.self` |
| `POST /api/enrollment/quote` | public |
| `POST /api/enrollment/free` | public (like the payment routes: the enrolment intent names the student) |
| `GET /api/enrollments`, `POST /api/enrollments`, `GET /api/enrollments/{enrollment}`, `PUT /api/enrollments/{enrollment}`, `DELETE /api/enrollments/{enrollment}` | `admin.manage` |
| `GET /api/admin/cohorts`, `POST /api/admin/cohorts`, `POST /api/admin/cohorts/{id}/enrollments` | `admin.manage` |
| `GET /api/admin/users`, `GET /api/admin/users/{id}`, `GET /api/users`, `POST /api/users/{id}/deactivate` | `admin.manage` |
| `GET /api/admin/instructors`, `POST /api/admin/courses/{courseId}/instructors`, `POST /api/admin/course-instructors/{id}/end` | `admin.manage` (`instructorAssignments.ts`) |

### Payments, installments and balances

Portals: student, admin. Services: `studentFees.ts`, `adminApi.ts`. Detail: [STUDENT_FEES.md](./STUDENT_FEES.md), [ADMIN_PAYMENTS.md](./ADMIN_PAYMENTS.md), [OVERDUE_DETECTION.md](./OVERDUE_DETECTION.md), [PAYMENT_SETUP.md](./PAYMENT_SETUP.md).

| Route | Permission |
| --- | --- |
| `POST /api/payments/initiate`, `POST /api/payments/verify`, `POST /api/webhooks/paystack` | public (the webhook is checked by signature) |
| `GET /api/student/payments`, `GET /api/courses/{courseId}/balance-summary`, `GET /api/student/enrollments/{enrollment}/installments` | `financial.read.self` |
| `GET /api/admin/payments`, `GET /api/admin/payments/{id}`, `POST /api/admin/payments/{id}/reverify`, `GET /api/admin/payments/overdue-installments`, `GET /api/admin/payments/outstanding` | `admin.manage` |
| `GET /api/admin/payments/overview`, `GET /api/users/{id}/payments` (each payment carries `installments`, the installment it settled) | `admin.manage` |
| `GET /api/admin/installment-plans`, `POST /api/admin/installment-plans`, `POST /api/enrollments/{enrollment}/installments` | `admin.manage` |
| `GET /api/admin/discount-codes`, `GET /api/admin/discount-codes/suggest`, `POST /api/admin/discount-codes`, `GET /api/admin/discount-codes/{id}`, `PUT /api/admin/discount-codes/{id}`, `POST /api/admin/discount-codes/{id}/activate`, `POST /api/admin/discount-codes/{id}/deactivate`, `GET /api/admin/discount-codes/{id}/redemptions` (codes are never deleted; `discountCodes.ts`) | `admin.manage` |
| `GET /api/platform-settings`, `PUT /api/platform-settings/currency`, `GET /api/payment-gateway` | public / `admin.manage` |

### Restrictions

Portals: student, admin. Services: `studentRestrictions.ts`, `adminApi.ts`. A restricted student can read everything in this family and can pay; course content answers `403` with `ACCESS_RESTRICTED` or `OUTSTANDING_BALANCE`. The exact blocked list is in [RESTRICTION_POLICY.md](./RESTRICTION_POLICY.md).

| Route | Permission |
| --- | --- |
| `GET /api/student/restrictions` | `financial.read.self` |
| `GET /api/admin/restrictions` (`status`, `category`, `scope`, `student_id`, `enrollment_id`, `search`), `GET /api/admin/restrictions/{id}` | `admin.manage` |
| `POST /api/admin/restrictions` (`enrollment_id` or `student_id`, `reason`, optional `category`), `POST /api/admin/restrictions/{id}/release` (`reason`) | `admin.manage` |
| `POST /api/users/{id}/deactivate`, `POST /api/users/{id}/reactivate` | `admin.manage` |

### Assignments, submissions and grades

Portals: instructor, student. Services: `assignments.ts`, `studentResults.ts`, `instructorAnnouncements.ts`, `instructorRoster.ts`. Detail: [INSTRUCTOR_PORTAL.md](./INSTRUCTOR_PORTAL.md).

| Route | Permission |
| --- | --- |
| `GET /api/courses/{courseId}/announcements`, `POST /api/courses/{courseId}/announcements`, `PUT /api/announcements/{id}`, `POST /api/announcements/{id}/publish`, `POST /api/announcements/{id}/unpublish`, `POST /api/announcements/{id}/archive` | `teaching.manage` |
| `GET /api/assignments`, `POST /api/assignments`, `PUT /api/assignments/{id}`, `GET /api/assignments/{id}/submissions` | `teaching.manage` |
| `POST /api/assignments/{id}/publish`, `POST /api/assignments/{id}/close`, `POST /api/assignments/{id}/archive` | `teaching.manage` |
| `GET /api/assignments/{id}/missing`, `POST /api/assignments/{id}/grades/release` | `teaching.manage` |
| `POST /api/submissions/{id}/grade`, `POST /api/submissions/{id}/grade/release` | `teaching.manage` |
| `GET /api/student/assignments`, `GET /api/student/assignments/{id}`, `POST /api/student/assignments/{assignmentId}/submissions` | `assignment.read.self`, `submission.create.self` |
| `GET /api/student/submissions/{id}` | `submission.read.self` |
| `GET /api/student/results` | `assignment.read.self` (released grades only) |

### Quizzes

Portals: instructor, student. Services: `instructorQuizzes.ts`, `studentQuizzes.ts`. Detail: [QUIZ_AUTHORING.md](./QUIZ_AUTHORING.md), [QUIZ_PARTICIPATION.md](./QUIZ_PARTICIPATION.md).

| Route | Permission |
| --- | --- |
| `GET /api/courses/{courseId}/quizzes`, `POST /api/courses/{courseId}/quizzes` | `teaching.manage` |
| `GET /api/quizzes/{id}`, `PUT /api/quizzes/{id}`, `POST /api/quizzes/{id}/publish`, `POST /api/quizzes/{id}/questions` | `teaching.manage` |
| `GET /api/quizzes/{id}/attempts`, `GET /api/quiz-attempts/{id}`, `POST /api/quiz-attempts/{id}/marks`, `POST /api/quizzes/{id}/results/release` | `teaching.manage` |
| `GET /api/student/quizzes`, `GET /api/student/quizzes/{id}`, `POST /api/student/quizzes/{id}/attempts` | `quiz.take.self` |
| `GET /api/student/quiz-attempts/{id}`, `PUT /api/student/quiz-attempts/{id}/answers`, `POST /api/student/quiz-attempts/{id}/submit` | `quiz.take.self` |

### Notices, announcements and notifications

Portals: all. Services: `studentNotices.ts`, `studentAnnouncements.ts`, `notifications.ts`, `adminApi.ts`. Detail: [NOTIFICATIONS.md](./NOTIFICATIONS.md), [NOTICES.md](./NOTICES.md).

| Route | Permission |
| --- | --- |
| `GET /api/student/notices` (`?state=resolved` for history) | `notice.read.self` |
| `GET /api/student/announcements` | `portal.student` |
| `GET /api/admin/notices`, `POST /api/admin/notices`, `POST /api/admin/notices/{id}/publish` | `admin.manage` |
| `PUT /api/admin/notices/{id}`, `POST /api/admin/notices/{id}/unpublish`, `POST /api/admin/notices/{id}/resolve`, `POST /api/admin/notices/{id}/archive` | `admin.manage` |
| `GET /api/admin/announcements`, `POST /api/admin/announcements`, `POST /api/admin/announcements/{id}/publish` | `admin.manage` |
| `GET /api/notifications`, `GET /api/notifications/unread-count`, `POST /api/notifications/read-all`, `POST /api/notifications/{id}/read`, `DELETE /api/notifications/{id}` | `notification.self` |
| `POST /api/admin/notifications` | `admin.manage` |

### Live sessions and certificates

Services: `sessions.ts`, `certificates.ts` (the certificate link comes from the list, so its path is not written in the frontend).

| Route | Permission |
| --- | --- |
| `GET /api/courses/{courseId}/sessions`, `GET /api/sessions/{sessionId}` | `course.content.read` |
| `GET /api/admin/sessions`, `POST /api/admin/sessions`, `PUT /api/admin/sessions/{id}`, `GET /api/admin/session-courses` | `admin.manage` |
| `GET /api/student/certificates`, `GET /api/student/certificates/{id}/pdf` | `certificate.read.self` |
| `GET /api/admin/certificates`, `POST /api/admin/certificates/issue`, `GET /api/admin/certificates/{id}/pdf` | `admin.manage` |

### Administration and audit

Portal: admin. Service: `adminApi.ts`. Detail: [AUDIT.md](./AUDIT.md).

| Route | Permission |
| --- | --- |
| `GET /api/admin/metrics`, `GET /api/admin/roles` | `admin.manage` |
| `GET /api/admin/audit-logs`, `GET /api/admin/audit-logs/events`, `GET /api/admin/audit-logs/{id}` | `admin.manage` |
| `GET /api/admin/settings`, `PUT /api/admin/settings` | `admin.manage` |

### The shared client

`apiClient.ts` makes no request of its own. It is the client every service above uses (token, CSRF cookie, 401 handling).
