# Instructor access boundary review (#78)

An instructor may work only on courses they are currently assigned to, holds no administrative permission, and receives no student financial data. This page is the endpoint inventory and the record of the review. [RBAC.md](./RBAC.md) describes the permission model behind it.

The inventory is also in [`backend/config/rbac.php`](../backend/config/rbac.php) under `instructor_boundary`. [`InstructorBoundaryTest`](../backend/tests/Feature/InstructorBoundaryTest.php) fails when a route an instructor can pass is missing from it, is missing from this page, or has no test.

"Currently assigned" means a `course_instructors` period that includes today (`App\Support\InstructorScope`).

## Routes limited to assigned courses

A request about any other course is refused with 403. The three listings (dashboard, courses, assignments) answer 200 and leave the course out.

| Route | Scope check |
| --- | --- |
| `GET api/instructor/dashboard` | `InstructorCourses::for` (`InstructorScope::courseIds`) |
| `GET api/instructor/courses` | `InstructorCourses::for` (`InstructorScope::courseIds`) |
| `GET api/instructor/courses/{id}` | `InstructorScope::teaches` |
| `GET api/instructor/courses/{id}/students` | `InstructorScope::teaches`; enrolment dates and status only, never payment fields |
| `PUT api/courses/{id}` | `CoursePolicy::update`; `CourseFields` refuses administrator-only fields |
| `POST api/uploads` | `CoursePolicy::teach` for course files; without a course, public images only |
| `GET api/courses/{courseId}/materials` | `CoursePolicy::teach` |
| `POST api/courses/{courseId}/materials` | `CoursePolicy::teach`; links to stored files must stay in the course |
| `PUT api/courses/{courseId}/materials/order` | `CoursePolicy::teach` |
| `PUT api/courses/{courseId}/materials/{materialId}` | `CoursePolicy::teach`; material must belong to the course |
| `POST api/courses/{courseId}/materials/{materialId}/file` | `CoursePolicy::teach`; material must belong to the course |
| `DELETE api/courses/{courseId}/materials/{materialId}` | `CoursePolicy::teach`; material must belong to the course |
| `GET api/courses/{courseId}/modules` | `CoursePolicy::teach` |
| `POST api/courses/{courseId}/modules` | `CoursePolicy::teach` |
| `PUT api/courses/{courseId}/modules/order` | `CoursePolicy::teach`; every module of the course, once |
| `PUT api/courses/{courseId}/modules/{moduleId}` | `CoursePolicy::teach`; module must belong to the course |
| `DELETE api/courses/{courseId}/modules/{moduleId}` | `CoursePolicy::teach`; module must belong to the course |
| `POST api/courses/{courseId}/modules/{moduleId}/lessons` | `CoursePolicy::teach`; module must belong to the course; file links must stay in the course |
| `PUT api/courses/{courseId}/modules/{moduleId}/lessons/order` | `CoursePolicy::teach`; module must belong to the course |
| `PUT api/courses/{courseId}/lessons/{lessonId}` | `CoursePolicy::teach`; lesson must belong to the course; file links must stay in the course |
| `DELETE api/courses/{courseId}/lessons/{lessonId}` | `CoursePolicy::teach`; lesson must belong to the course |
| `GET api/courses/{courseId}/resources` | `CoursePolicy::teach` |
| `GET api/courses/{courseId}/quizzes` | `CoursePolicy::teach` |
| `POST api/courses/{courseId}/quizzes` | `CoursePolicy::teach`; only assigned courses can receive quizzes |
| `GET api/quizzes/{id}` | `CoursePolicy::teach` on the quiz course |
| `PUT api/quizzes/{id}` | `CoursePolicy::teach` on the quiz course; module must belong to the course; scoring fields locked once attempted |
| `DELETE api/quizzes/{id}` | `CoursePolicy::teach` on the quiz course; archived, not erased, once attempted |
| `POST api/quizzes/{id}/publish` | `CoursePolicy::teach` on the quiz course |
| `POST api/quizzes/{id}/unpublish` | `CoursePolicy::teach` on the quiz course; refused once attempted |
| `POST api/quizzes/{id}/questions` | `CoursePolicy::teach` on the quiz course; refused once attempted |
| `PUT api/quizzes/{id}/questions/order` | `CoursePolicy::teach` on the quiz course; every question of the quiz, once |
| `PUT api/quizzes/{id}/questions/{questionId}` | `CoursePolicy::teach` on the quiz course; question must belong to the quiz; scoring fields locked once attempted |
| `DELETE api/quizzes/{id}/questions/{questionId}` | `CoursePolicy::teach` on the quiz course; question must belong to the quiz; refused once attempted |
| `GET api/courses/{courseId}/announcements` | `CoursePolicy::teach`; the caller's own announcements only |
| `POST api/courses/{courseId}/announcements` | `CoursePolicy::teach`; audience fixed to the course |
| `PUT api/announcements/{id}` | Own announcement of a course still taught; audience and course cannot change |
| `POST api/announcements/{id}/publish` | Own announcement of a course still taught |
| `POST api/announcements/{id}/unpublish` | Own announcement of a course still taught |
| `POST api/announcements/{id}/archive` | Own announcement of a course still taught |
| `GET api/assignments` | `InstructorScope::courseIds`, plus own assignments without a course |
| `POST api/assignments` | `CoursePolicy::teach` on the chosen course |
| `GET api/assignments/{id}` | `AssignmentPolicy::view` |
| `PUT api/assignments/{id}` | `AssignmentPolicy::update`; `CoursePolicy::teach` on a new course |
| `DELETE api/assignments/{id}` | `AssignmentPolicy::delete` |
| `GET api/assignments/{id}/submissions` | `AssignmentPolicy::grade` |
| `POST api/submissions/{id}/grade` | `SubmissionPolicy::grade` (`AssignmentPolicy::grade`) |
| `POST api/assignments/{id}/publish` | `AssignmentPolicy::update` |
| `POST api/assignments/{id}/close` | `AssignmentPolicy::update` |
| `POST api/assignments/{id}/archive` | `AssignmentPolicy::update` |
| `GET api/assignments/{id}/missing` | `AssignmentPolicy::grade` |
| `POST api/assignments/{id}/grades/release` | `AssignmentPolicy::grade` |
| `POST api/submissions/{id}/grade/release` | `SubmissionPolicy::grade` (`AssignmentPolicy::grade`) |
| `GET api/quizzes/{id}/attempts` | `CoursePolicy::teach` on the quiz course |
| `POST api/quizzes/{id}/results/release` | `CoursePolicy::teach` on the quiz course; only quizzes released by their instructor |
| `GET api/quiz-attempts/{id}` | `CoursePolicy::teach` on the quiz course of the attempt |
| `POST api/quiz-attempts/{id}/marks` | `CoursePolicy::teach` on the quiz course of the attempt; manual questions of that attempt only; marks within each question |
| `GET api/resources/{resourceId}/download` | `CourseAccess::contentAccess` (`CoursePolicy::teach`) |
| `GET api/course-files/{courseId}/legacy/{path}` | `CourseAccess::contentAccess` (`CoursePolicy::teach`) |
| `GET api/course-files/{courseId}/{name}` | `CourseAccess::contentAccess` (`CoursePolicy::teach`) |
| `GET api/submission-files/{fileId}/download` | `AssignmentPolicy::grade` |

## Routes on the instructor's own records

| Route | Scope check |
| --- | --- |
| `POST api/logout` | The token that sent the request |
| `GET api/user` | The signed-in account |
| `POST api/user/profile` | The signed-in account |
| `POST api/user/password` | The signed-in account; the current password is required |
| `GET api/notifications` | `NotificationController::own` |
| `GET api/notifications/unread-count` | `NotificationController::own` |
| `POST api/notifications/read-all` | `NotificationController::own` |
| `POST api/notifications/{id}/read` | `NotificationController::own` |
| `DELETE api/notifications/{id}` | `NotificationController::own` |
| `POST api/courses` | `CoursePolicy::create`; an instructor gets an unpriced draft |

## Public routes

The routes under `public_routes` in `config/rbac.php` answer anyone and give an instructor nothing extra, with one exception: `GET api/courses/{id}/curriculum` reads the bearer token and returns lesson content only to people entitled to that course.

## How each requirement is proved

| Requirement | Test |
| --- | --- |
| The inventory is complete | `InstructorBoundaryTest::test_the_inventory_lists_every_route_an_instructor_can_pass` |
| Unassigned courses are refused (never assigned, ended, not yet started), and nothing changes | `test_an_unassigned_instructor_is_refused_by_every_course_route`, with `test_the_same_requests_succeed_for_the_assigned_instructor` as the control |
| Another course's record cannot be reached through an assigned course | `test_a_record_of_another_course_cannot_be_reached_through_an_assigned_course` |
| No financial data in any instructor-reachable response | `test_no_instructor_reachable_response_contains_student_financial_data` |
| Every administrative and student-only endpoint refuses an instructor token | `RoleRefusalTest::test_every_route_refuses_a_role_that_lacks_its_permission` ("instructor"), with `RbacMatrixTest` keeping the matrix equal to the real routes |

The financial test plants a balance, a payment and a restriction on a student of the course, then checks every response body for those values and for key names that would carry them. A course's own list price and currency are not student financial data: the public catalogue shows them.

## Findings of this review

All four were reproduced by a failing test before being fixed.

| Finding | Fix |
| --- | --- |
| A course an instructor created was published at once, with the price they chose. | It is saved as a draft with no price; an administrator prices and publishes it. |
| An instructor could take an assignment out of its course and keep reading the students' work after their assignment ended. | Instructors cannot remove an assignment's course, or move an assignment that has submissions. |
| Work on an assignment without a course stayed open to whoever created it. | Student work is read and graded only through a course the instructor is assigned to. |
| A material "link" pointing at this application's storage was served through the instructor's own course. | Instructors may link only this course's uploads, or older uploads no other course uses. |

## Added with modules and lessons (#68)

The nine curriculum routes were reviewed when they joined the inventory. One gap, reproduced by a failing test and fixed: lesson text could link an older upload of another course, which then downloaded through the instructor's own course (`test_lesson_text_cannot_borrow_a_file_from_another_course`).

## Not covered

- Existing production data was not examined. Courses published by instructors, assignments without a course, and material links created before these fixes are unchanged. The last of these would still download.
- Announcements and administrator messages are free text. The tests cannot tell whether an administrator typed financial details into one.
- Checks ran on SQLite, and nothing was checked in a browser.
- Routes added later by other work must be added to the inventory; the tests fail until they are.

## Sign-off

| Role | Name | Date | Decision |
| --- | --- | --- | --- |
| Quality & Debt Lead | | | Pending |
