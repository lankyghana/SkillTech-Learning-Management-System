# Frontend Handoff: API Contracts for Member 6

**Project:** SkillTech Cohort Enrollment & Learning Management Platform
**From:** Member 5 (coordination)
**Date:** 2026-11-28
**Status:** Assigned in writing. Not yet sent or acknowledged. No frontend file was changed.
**Main report:** [PHASE_2_4_DEPLOYMENT_READINESS.md](PHASE_2_4_DEPLOYMENT_READINESS.md)

## 1. Before you start

- The new backend behaviour is **not committed and not deployed**. Develop against a local backend that has these changes.
- The live site serves the committed bundle in `backend/public/app/`. `vite.config.ts` empties that folder on every build. Build into another folder (`npx vite build --outDir <temporary folder>`) and check it before replacing the bundle. Nobody has confirmed that the current source builds.
- `pages/instructor/Assignments.tsx` imports `dompurify`, which is not in `package.json`. It resolves today only because `jspdf` installs it as an optional dependency. Declare it.
- Source references below are from reading the code. Nothing was run in a browser.

## 2. Work items

| ID | Item | Priority |
|---|---|---|
| F1 | Student file submissions | High |
| F2 | Instructor assignment creation | High |
| F3 | Leftover sign-in token blocks guest checkout | High |
| F4 | Instructor view of submissions and grading errors | Medium |
| F5 | Expired download links | Medium |
| F6 | Course thumbnails | Medium |
| F7 | Deactivate and reactivate accounts | Medium |
| F8 | Access-restricted and conflict messages | Medium |
| F9 | Retests and cleanup | Medium |

## 3. Rules for every request

- Send the bearer token (both existing clients already do).
- Errors are JSON: `{ message, code?, errors?: { field: [text] } }`. Show the server's `message`, or the first field error. The services currently show axios text such as "Request failed with status code 403".
- **Multipart:** `apiClient` defaults to `Content-Type: application/json`. When sending `FormData`, pass `headers: { 'Content-Type': 'multipart/form-data' }`, as `services/uploads.ts` does. Without it, the installed axios (1.13.2) converts the form to JSON and the file is lost.

| Status | Meaning |
|---|---|
| 401 | Signed out or token revoked (also what a deactivated user sees). Already redirects to login |
| 403 with `code: ACCOUNT_RESTRICTED` | The account is restricted. Show the message; do not retry |
| 403 with `next_step: "select-course"` | Enrollment incomplete. Already redirects |
| 413 | Request larger than the server accepts. The body may not be JSON |
| 422 | Validation failure, see `errors` |
| 429 | Rate limit (general API: 60 per minute). Respect `Retry-After` |

## 4. F1: Student file submissions

**Today:** `AssignmentView.tsx` first sends a chosen file to `/api/uploads`, which students may not use (403, also in the committed backend), so the submission is never sent. The screen is also built to pass `file_url`, which the new backend refuses. Every failure shows "Failed to submit".

### Read: `GET /api/student/assignments/{id}`

```
{ id, title, instructions, due_at, course_id, course: { id, title },
  attachment_url,                     // signed link, or null when blocked
  file_access: { allowed, reason },   // use this to disable the form early
  my_submission: null | {
    id, body, submitted_at, created_at, is_graded,
    submission_files: [ { id, original_name, mime_type, file_size, download_url } ]
  } }
```

403 `{ message: "Unauthorized" }` means the student is not enrolled in that course.

### Write: `POST /api/student/assignments/{id}/submissions`

`multipart/form-data` with `body` (text), `file`, or both. Never send `file_url`.

| Rule | Value |
|---|---|
| Files per request | 1 |
| Files per submission | 10. Files are only added, never replaced |
| Size | 10 MB (10,485,760 bytes) per file |
| Types | pdf, doc, docx, ppt, pptx, xls, xlsx, zip, txt, png, jpg, jpeg, webp |
| Content | Must match the extension (checked by the server) |
| Resubmission | Allowed until graded. Empty text keeps the earlier text |
| Due date | The server does not refuse late work |

201 returns the submission with `submission_files`. It does not include `is_graded`.

| Response | `code` | Show |
|---|---|---|
| 403 | `OUTSTANDING_BALANCE` | Balance is overdue. **No `course_id` in this response**, so no automatic redirect: link to `/pay-balance/{assignment.course_id}` |
| 403 | `ACCESS_RESTRICTED` | Restricted: contact an administrator |
| 403 | `ACCOUNT_RESTRICTED` | The server message |
| 403 | `COURSE_NOT_STARTED`, `ENROLLMENT_INCOMPLETE`, `NOT_ENROLLED` | A matching message |
| 422 | `SUBMISSION_ALREADY_GRADED` | Server message; lock the form |
| 422 | none | `errors.body`, `errors.file` or `errors.file_url` |

**Acceptance:**

- Text-only submission still works.
- A file submission appears with its name and a working download.
- Size, type and the 10-file limit are checked before sending, and server errors are still shown.
- Upload progress is shown (`onUploadProgress`).
- The form is disabled when `is_graded` is true or `file_access.allowed` is false.
- Success is shown and the assignment is reloaded.

## 5. F2: Instructor assignment creation

**Today:** `NewAssignment.tsx` sends no `course_id`. The server accepts the assignment, but **no student ever sees it**. Also, `assignmentsService.createAssignment` returns `{ error }` instead of throwing and the page ignores it, so a refused request looks successful.

### Course list for the selector

`GET /api/courses?instructor_id={signed-in user id}`

- Without the filter the endpoint returns every instructor's published courses. The "Your Courses" page does this today; filter it too.
- Unpublished courses are never returned to instructors.
- An instructor owns only courses they created. No screen or API assigns an instructor to an existing course (open decision D14).

### Create: `POST /api/assignments`

| Field | Rule |
|---|---|
| `title` | Required, up to 255 characters |
| `course_id` | Send always. The server will require it only after D9 |
| `instructions` | Optional text |
| `due_at` | Optional. Send `new Date(value).toISOString()`; the server stores UTC. The current local value is read as UTC |
| `attachment_url` | Optional. First `POST /api/uploads` with `file` and `course_id`, then send the returned `reference` (not `url`) |

Responses: 201 assignment; 403 `Unauthorized` (not the instructor's course); 422 `errors`. The server decides ownership; the selector is only a convenience.

**Existing assignments without a course** can be repaired by their creator or an administrator with `PUT /api/assignments/{id}` and `course_id`.

**Acceptance:** a course must be chosen; errors stay on the form; the new assignment appears for a student enrolled in that course and not for others.

## 6. F3: Leftover sign-in token (new in this release)

If the browser still holds another account's token, guest checkout now gets 403. Clear `auth_token` when registration or course selection starts for a new student. Also show a "sign out first" message when payment verification returns 403 because another account is signed in.

## 7. F4: Instructor submissions and grading

`GET /api/assignments/{id}/submissions` returns each submission with `user`, `grade`, `submission_files` (with `download_url`) and `grade_outdated` (true when the work was resubmitted after grading).

- Show the files and the outdated flag.
- `GradeSubmissionModal.tsx` closes as if saved when grading fails, because `gradeSubmission` returns `{ error }`. Show the error.

## 8. F5: Expired download links

File links (`file_url` for stored resources, `download_url`, `attachment_url`, links inside lesson content) expire after **10 minutes**. Opening an expired one shows raw JSON: 403 `{ code: "DOWNLOAD_LINK_INVALID" }`.

- On click, reload the owning data (resource list, assignment, submissions) and open the fresh link. Open the new tab before the asynchronous call so that pop-up blockers allow it, and clear its `opener`.
- Reloading when the page regains focus is an acceptable simpler alternative.
- Do not store these links. External links are returned unchanged and do not expire this way.
- Test a long video: seeking may fail after expiry.

The lifetime and sharing policy (D7) is **not yet agreed** by Members 3 and 6.

## 9. F6: Course thumbnails

| Screen | How it sends | Accepts | Change |
|---|---|---|---|
| `pages/admin/CreateEditCourse.tsx` | `thumbnail` file to the course endpoint | png, jpg, jpeg, webp, gif; 5 MB | `accept=".png,.jpg,.jpeg,.webp,.gif"`; show `errors.thumbnail` |
| `components/instructor/CourseForm.tsx` | `POST /api/uploads` without a course | png, jpg, jpeg, webp; 5 MB (**no GIF**) | `accept=".png,.jpg,.jpeg,.webp"`; show `errors.file` |

**Existing defect:** `POST /api/courses` ignores `thumbnail_url`, so a thumbnail chosen while an instructor creates a course is lost. Send the file as `thumbnail` in a multipart request instead (for updates: `POST` with `_method=PUT`).

This replaces the GIF advice in the Phase 2.3 report for the instructor form.

## 10. F7: Deactivate and reactivate (`pages/admin/UserManagement.tsx`)

`GET /api/users` already returns `status`. An account is restricted when the status is not empty, `pending` or `active`.

| Call | Success | Refusals |
|---|---|---|
| `POST /api/users/{id}/deactivate` | 200 `{ message, user }` | 400: own account or protected administrator |
| `POST /api/users/{id}/reactivate` | 200 `{ message, user }` | 409 `STATUS_NOT_REACTIVATABLE`: show the message |

**Acceptance:** status visible; confirm before deactivating; list refreshes. Deletion refusals (409 `USER_HAS_RECORDS`) already show their message.

## 11. F8: Messages

| Where | Code | Change |
|---|---|---|
| Course dashboard, resource, session and course pages | `ACCESS_RESTRICTED`, `INSTALLMENT_RESTRICTED`, `ACCOUNT_RESTRICTED` | Show the server message. Since the merge with `main`, the course dashboard refuses a restricted student, and `CourseDashboard.tsx` shows "Course not found or you are not enrolled" for any refusal |
| `pages/admin/CourseManagement.tsx` | 409 `COURSE_HAS_RECORDS` (`records` has counts) | Show the message and suggest archiving |
| Onboarding and payment pages | `ACCOUNT_RESTRICTED`, `ALREADY_ENROLLED`, `PAYMENT_PENDING` | Suitable message; offer retry for pending payments |

Instructor course deletion needs no change: no page calls it, and the server returns 403.

Private files linked in module and lesson descriptions are signed by the server. Those in course and session descriptions are not (a backend gap, no frontend action).

## 12. F9: Retests and cleanup

- Pay balance and enrollment success, end to end, with Paystack test mode.
- Admin curriculum editor: load, save, reload; file links must still open.
- Resource download from the current Resources page.
- Delete `pages/auth/AdminRegister.tsx`. It is not routed in `App.tsx`, and registration no longer creates administrators.
- The two API clients read different variables (`VITE_API_BASE_URL` and `VITE_API_URL`), and the workflows set only the second. Leave both unset for a same-origin build, or align them for a separate frontend host.

## 13. Please reply with

1. Acknowledgement and target dates for F1 to F3.
2. Your view on D5 (public images), D7 (signed links) and D9 (require a course).
3. Where the frontend is deployed from, if anywhere other than the committed bundle.
