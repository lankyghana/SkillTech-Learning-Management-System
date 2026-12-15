# Instructor portal

What an instructor can do, and the rules the server enforces for each part (epic #2: #69 to #77). Course scope and the things an instructor must never see are in [INSTRUCTOR_BOUNDARY.md](./INSTRUCTOR_BOUNDARY.md). Routes are listed in [API_CONTRACT.md](./API_CONTRACT.md), audit events in [AUDIT.md](./AUDIT.md), notification types in [NOTIFICATIONS.md](./NOTIFICATIONS.md).

Every instructor route is limited to courses the instructor is assigned to today (`CoursePolicy::teach`). An administrator is not limited. Nothing here returns a payment, balance, instalment, restriction or gateway field.

## Assignments (#69)

| Status | Meaning |
| --- | --- |
| `draft` | Instructor only. Students cannot see it or open it (404). |
| `published` | Students see it and can submit, inside the opening and due dates. |
| `closed` | Students still see it and their own work and feedback, but nothing new is taken. Reopening is publishing again. |
| `archived` | Final. Hidden from lists. A student who already handed work in can still open it. |

- A new assignment is a draft. `publish: true` on create publishes it at once, and needs a course.
- Moves: draft to published; published and closed in both directions; draft, published or closed to archived. A repeat of the current state does nothing. Anything else is `ASSIGNMENT_STATE_INVALID` (422).
- An archived assignment cannot be edited (`ASSIGNMENT_ARCHIVED`, 409). `max_marks` cannot change once any grade exists (`ASSIGNMENT_HAS_GRADES`, 409). An instructor cannot move an assignment to another course once anyone has handed work in (`ASSIGNMENT_HAS_SUBMISSIONS`, 409).
- **Editing and deleting (#185).** Each assignment on the list has an Edit link (not for an archived one) that opens `/instructor/assignments/:id/edit`, the same form as a new assignment filled in. The form shows what the server would refuse, from the `submissions_count` and `graded_count` that `GET /api/assignments/{id}` returns: the course is locked once work is handed in, the maximum marks once any is marked, each with the reason beside the field. Clearing a date sends `null`. Delete asks for confirmation and is offered only while nothing has been handed in; otherwise the list says why and suggests archiving. The server refuses a delete with submissions (`ASSIGNMENT_HAS_SUBMISSIONS`, 409) and the page shows its message.
- Submissions are refused with `ASSIGNMENT_NOT_OPEN`, `ASSIGNMENT_PAST_DUE` or `ASSIGNMENT_CLOSED` (422). `allow_late` lets work in after the due date. `submission_type` (`text`, `file`, `text_and_file`) is enforced.
- The first publication tells the course's students (`assignment.published`).
- `GET /api/assignments/{id}/missing` lists enrolled students who have handed nothing in. It reports `past_deadline` and never says "overdue", which would collide with the payment vocabulary.

## Submissions and grading (#70, #71)

- Submissions show who, when, whether late, text, files (private signed links) and whether they are graded and released.
- Marks are 0 to the assignment's `max_marks`. The grade's maximum is always the assignment's, whatever the client sends.
- A grade is invisible to the student until released. Release one (`POST /api/submissions/{id}/grade/release`), release all, or tick "release" while saving. Releasing an ungraded submission is a 422.
- Changing a grade after release keeps it released, tells the student ("Your grade was updated") and marks it `amended` on their results.

## Quiz assessment (#73)

- `GET /api/quizzes/{id}/attempts` lists attempts (needs marking first). `GET /api/quiz-attempts/{id}` shows every answer, with the answer key, to the instructor only.
- `POST /api/quiz-attempts/{id}/marks` marks manual questions only (essays, short answers without a key), each between 0 and the question's marks. The whole request is validated before anything is saved. When nothing is left to mark the score is final and the attempt is `graded`.
- Auto-marked quizzes settle at submission. A grade row is written for either kind. It is credited to the marker, or to the quiz author when no one marked it, because `grades.graded_by` cannot be empty and no migration was written for this.
- `POST /api/quizzes/{id}/results/release` is for quizzes set to release results manually. Any other setting answers `RESULTS_RELEASE_AUTOMATIC` (409). Releasing while some attempts are unmarked is allowed; the screen warns.

## Roster (#74)

`GET /api/instructor/courses/{id}/students?q=&per_page=`: name, email, photo, enrolment date and status, lesson progress, and assignment standing (total, submitted, late, missing, awaiting grade). Members are students with an `active` or `completed` enrolment. Pending and withdrawn ones are not listed. Search is by name or email.

## Announcements (#75)

Course announcements reuse the administrator machinery (drafts, scheduling, delivery as notifications, withdrawal). The audience is fixed to the course and the course never changes after writing. `audience`, `course_id`, `cohort_id`, `status` and `author_id` in a request are rejected. An instructor manages only their own announcements (someone else's is a 404), and only while still assigned to the course. The author is not notified of their own announcement. An administrator's own broadcast still reaches them, as before.

## Notifications (#76)

Instructors are told about: new submissions (`submission.received`), quiz attempts waiting to be marked (`quiz.awaiting_review`), new students (`enrollment.created`), plus announcements. Course-bound types are shown only while the instructor is still assigned to that course. To keep large classes from burying the inbox, one unread notification per type and subject is kept and its count and wording are updated (`Notifier::sendGrouped`); the email goes out once.

## Profile (#77)

An instructor may change `full_name`, `phone`, `bio` and their photo, and their password through the usual route. `role`, `status`, `email`, `password` and anything about courses or cohorts are rejected with 422. Students see name, photo and bio on the public course page (`instructors` on `GET /api/courses/{slugOrId}`), never email or phone.

## Known gaps

- `allow_resubmission`, `allowed_file_types` and `max_file_kb` are not exposed. Work can be resubmitted until it is graded, as before.
- `quiz.published` (#60) is still not raised.
- Pending enrolments are left out of the roster, notifications and announcements.
- No migration was written, so none is waiting for production approval.
- Checked by automated tests only: no browser walk-through, ESLint cannot run locally, and the MySQL-only concurrency suites were skipped.
