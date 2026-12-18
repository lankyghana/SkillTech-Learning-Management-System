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
| In the catalogue (`GET /api/courses`, `?enrollable=true`) | No | Yes |
| Course page by link (`GET /api/courses/{slug}`) | `404` for everyone except an administrator | Yes |
| Any new payment for the course (`POST /api/payments/initiate`), including a balance payment by an enrolled student | Refused (`422`) | Yes |
| Enrolled by an administrator (`POST /api/enrollments`) | Refused, `422 COURSE_NOT_AVAILABLE` | Yes |

**Unpublishing removes the course from the catalogue and stops new sign-ups. It deletes nothing.** Every enrolment, payment, grade and certificate stays, students who are already enrolled keep their access to the course, and they can still read their balance, schedule and payment history. The Unpublish confirmation says so. Publishing again puts the course back in the catalogue with its enrolments untouched.

**One consequence to know before unpublishing a course that is running:** no payment can be started for it while it is unpublished, so an enrolled student cannot pay an instalment or their balance until it is published again. An instalment that falls due in the meantime still becomes overdue by the usual rule ([OVERDUE_DETECTION.md](./OVERDUE_DETECTION.md)). Archive or unpublish a running course only if that is intended. Whether a balance payment by an existing enrolment should be allowed on an unpublished course is an open decision; today it is not.

To end a student's access to a course, change their enrolment (withdraw it) or restrict their access; unpublishing a course does neither.

## Free courses

An administrator marks a course **Free** with a checkbox on the course form (`is_free`, administrators only; an instructor gets `403 ADMIN_ONLY_FIELDS`). A free course has no price: tagging it sets the price to 0, and a price above 0 on a tagged course is refused with `422`.

**The tag is explicit on purpose.** A price of 0 is also what a course has before anyone has set one, so a price of 0 never makes a course free. An untagged course with no price still cannot be enrolled in (`422 COURSE_NOT_FREE`, and `422` from the payment route).

For a student, a free course skips the payment page. On the course choice screen the quote reports `is_free: true` and the button reads "Enrol for free". It calls `POST /api/enrollment/free` with the course and the enrolment intent. Like the payment routes it needs no session, because a new student has an intent and nothing else; the intent names the student, and a signed-in caller can only use their own. **Enrolling creates no session** (only a confirmed payment does): the screen sends the student to Sign in with a notice, and signing in takes them to the course. The server, in one transaction:

- creates an active, fully paid enrolment with all amounts 0 and no payment record;
- activates the student's account and completes their enrolment intent;
- alerts the instructor, queues the confirmation email, and writes `enrollment.free_enrolled`.

Repeating the request is safe: it returns the existing enrolment (`200`) and writes nothing more. An intent that does not exist is `404 INTENT_NOT_FOUND`; one that is already used cannot start a new enrolment (`422 INTENT_NOT_AVAILABLE`). The course must be published (`422 COURSE_NOT_AVAILABLE`); a withdrawn student is not re-enrolled silently (`422 ENROLLMENT_WITHDRAWN`); a restricted student is refused (`403 ACCOUNT_RESTRICTED`). `POST /api/payments/initiate` on a free course answers `422 COURSE_IS_FREE`.

Adding the tag needs the `courses.is_free` column from migration `2026_12_14_000001_add_is_free_to_courses_table`. That migration is **not approved and has not been run in production**. Courses that already exist stay not free until an administrator tags them.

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

## Description formatting

A course description is written in a rich-text editor (administrators on the course form, instructors on their course details) and shown formatted on the published course page and the student's course screen. It supports two heading levels, bold, italics, bullet lists and numbered lists, and nothing else.

It is stored as HTML in `courses.description`, limited to `h2`, `h3`, `p`, `br`, `strong`, `em`, `ul`, `ol` and `li`, with no attributes on any of them. A description with no tags in it is plain text from before the editor and is stored as written.

Cleaning happens in three places, so no one of them is relied on alone:

- **On save.** `App\Support\RichText::sanitize`, called from `Course::setDescriptionAttribute`, rebuilds the markup from that list. Scripts, styles, frames, forms, images, links, event handlers and comments are removed; unknown tags lose their wrapper and keep their text. This covers every way a description can be written, not only the two controller endpoints.
- **On the form.** The editor only offers the formats above, and drops anything else that is pasted in.
- **On display.** `RichText` (`src/components/ui/RichText.tsx`) runs DOMPurify with the same tag list and no attributes before putting a description on the page. It is the only place a description becomes markup. Plain text is escaped.

A description is refused (422) when it has no visible text, so the `<p></p>` an empty editor produces does not count, and when it is over 12,000 characters including tags. Cards, the hero line and the course picker show `short_description`, or a plain-text excerpt of the description when there is none.

Descriptions saved before this change are not rewritten. They are plain text, or they are cleaned when displayed, and the next save of the course cleans the stored copy.

Tests: `RichTextTest` (unit) and `CourseDescriptionTest` for the server; `richText.test.ts`, `RichTextEditor.test.tsx`, `CourseDetails.test.tsx` and `CreateEditCourse.test.tsx` for the screens.

## Course length

An administrator sets a course's length on its curriculum screen as a number and a unit: minutes, hours, weeks or months (`duration_value` and `duration_unit`, validated by `POST /api/admin/courses/{id}/curriculum`). Weeks and months also set the older `duration_weeks` count (a month counts as 4 weeks). Minutes and hours leave `duration_weeks` at 0, because it is a count of weeks, so every screen that shows a length reads the value and unit first and falls back to the weeks count only for a course that was never given a unit.

The curriculum can be saved with no modules (`modules: []`), which removes every module. The `modules` field must still be sent: a request that leaves it out is refused with `422`, so a malformed request cannot empty a curriculum.

## Lesson content and video

A lesson has formatted text and, optionally, one YouTube video.

**Text.** The lesson editor (instructor curriculum screen and the administrator's curriculum screen) is the same rich-text editor as the course description, with a link button added: headings, bold, italics, bullet and numbered lists, links. Only those formats are stored. `App\Support\RichText::sanitizeLesson` rebuilds the HTML from an allow-list on every write path (the instructor lesson routes and the administrator's save-everything route), and `RichText` / `toDisplayHtml(value, { links: true })` sanitise again with DOMPurify on every render. A link keeps only its address, which must be `http(s):`, `mailto:` or a path on this site (such as a course file), and is always written with `target="_blank" rel="noopener noreferrer"`. A `javascript:`, `data:` or protocol-relative address is dropped and the words stay. A course description still has no links. Lesson text from before the editor existed (plain text, or HTML with tags outside this list) is shown as it is, but only the allowed formats survive the next time that lesson is saved.

**Video.** `video_url` and `video_title` on `course_lessons` (migration `2026_12_18_000003_add_video_to_course_lessons_table`; both nullable). An instructor pastes any usual YouTube link (watch page, `youtu.be`, embed, shorts, with or without extra parameters, with or without `https://`). `App\Support\YouTube` reduces it to the 11-character video id and stores `https://www.youtube.com/watch?v=ID`; anything that is not YouTube is refused with `422` on `video_url`. The page builds the player address (`youtube-nocookie.com/embed/ID`) from the id alone, so a stored value is never embedded as an arbitrary address. The title is what students see above the player. Removing the video means clearing the link; the title is then cleared too.

**Who receives it.** The video is part of the paid content. `GET /api/courses/{id}/curriculum` returns `video_url` and `video_title` only where it returns `content`, that is, to people whose `content_access.allowed` is true; guests and students who may not read the course get `null`. A YouTube link cannot be hidden from someone who has it, so an unlisted video is the way to keep it from the public.

**Where students read it.** `/dashboard/courses/{id}/lessons/{lessonId}` shows the lesson title and summary, the video, the text, a "Mark as complete" button (the same completion as the outline's tick box) and links to the lessons either side. Each lesson in the course outline links to it. A student who may not read the course sees the reason instead of the content.
