# Administrative course management (#35)

What an administrator can do with courses, how publication works, and what it does for students.

## Authority

An administrator manages **every** course, whether or not they created it and whether or not they are assigned to it. An instructor works only on courses they currently hold an assignment for, and only on the teaching content ([API.md](./API.md), "Course fields"; [INSTRUCTOR_BOUNDARY.md](./INSTRUCTOR_BOUNDARY.md)).

| Action | Route | Who |
| --- | --- | --- |
| List every course, any state (`?status=draft`, `published` or `archived` to filter) | `GET /api/admin/courses` | Administrator |
| Read one course, any state | `GET /api/admin/courses/{id}` | Administrator |
| Create | `POST /api/courses` | Administrator (published or draft). An instructor's course is always an unpublished draft with no price. |
| Edit, publish, unpublish, archive | `PUT /api/courses/{id}` | Administrator on any course. An assigned instructor on teaching content only. |
| Delete | `DELETE /api/courses/{id}` | Administrator, and only a course with no enrolments, payments, certificates, submissions, announcements, notices, plans or messages (`409 COURSE_HAS_RECORDS`; archive it instead). |
| Assign instructors | `/api/admin/courses/{courseId}/instructors` | Administrator ([API.md](./API.md), instructor assignments) |

The Courses page (`/admin/courses`) has a **Publish** or **Unpublish** action on each row, **Edit**, **Instructors**, **Curriculum** and **Delete**.

## Publication is explicit

A course is in one of three states, given by `status`: `draft`, `published` or `archived`. `published` (true or false) is the same fact as `status === "published"` and is kept in step with it.

- Send either `status` or `published`, or both **if they agree**. `published: true` with `status: "draft"` (or `archived`) is refused with `422` and nothing changes.
- With `published` alone, `true` makes the course `published` and `false` makes it `draft`. To archive, send `status: "archived"`.
- Only an administrator may change either. An instructor who sends one gets `403 ADMIN_ONLY_FIELDS`.

## What it does for students

| | Draft or archived | Published |
| --- | --- | --- |
| In the catalogue (`GET /api/courses`, `?enrollable=true`, featured) | No | Yes |
| Course page by link (`GET /api/courses/{slug}`) | `404` for everyone except an administrator | Yes |
| Any new payment for the course (`POST /api/payments/initiate`), including a balance payment by an enrolled student | Refused (`422`) | Yes |
| Enrolled by an administrator (`POST /api/enrollments`) | Refused, `422 COURSE_NOT_AVAILABLE` | Yes |

**Unpublishing removes the course from the catalogue and stops new sign-ups. It deletes nothing.** Every enrolment, payment, grade and certificate stays, students who are already enrolled keep their access to the course, and they can still read their balance, schedule and payment history. The Unpublish confirmation says so. Publishing again puts the course back in the catalogue with its enrolments untouched.

**One consequence to know before unpublishing a course that is running:** no payment can be started for it while it is unpublished, so an enrolled student cannot pay an instalment or their balance until it is published again. An instalment that falls due in the meantime still becomes overdue by the usual rule ([OVERDUE_DETECTION.md](./OVERDUE_DETECTION.md)). Archive or unpublish a running course only if that is intended. Whether a balance payment by an existing enrolment should be allowed on an unpublished course is an open decision; today it is not.

To end a student's access to a course, change their enrolment (withdraw it) or restrict their access; unpublishing a course does neither.

## The start-date override

An administrator may set a course's start date to a date in the past, and may change it after the course has started, on `PUT /api/courses/{id}`. For anyone else the date must be in the future, and an instructor may not change the start date at all (`403 ADMIN_ONLY_FIELDS`).

Creating a course is the exception: `POST /api/courses` requires a start date after now **for everyone, administrators included**. To backdate a course, create it and then edit it.

## Audit

Every change is recorded in the audit log, in the same transaction as the change, so a course is never changed without its record ([AUDIT.md](./AUDIT.md)):

| Event | When |
| --- | --- |
| `course.created` | A course is created. |
| `course.updated` | Any field changes: `before`, `after` and the field names. Long text is recorded as changed, not copied. |
| `course.published`, `course.unpublished` | Beside `course.updated`, whenever the course becomes or stops being published, so publication can be searched for. Archiving is an unpublish. |
| `course.deleted` | A course is deleted, with what it was. |

A request that is refused (a contradictory status, a locked currency) changes nothing and writes no entry.

## Tests

`AdminCourseManagementTest` (authority over unassigned courses, explicit publication, catalogue visibility, enrolments kept, the start-date override, audit), `AuditCoverageTest`, `CourseLockTest`, `InstructorCoursesTest`, and `CourseManagement.test.tsx` for the Publish and Unpublish actions.
