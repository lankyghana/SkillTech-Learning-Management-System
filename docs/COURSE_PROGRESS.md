# Lesson completion and course progress (#55)

A student's progress in a course is a recorded fact: which lessons they have completed. The
percentage is worked out from those records, in one place, and every screen shows that figure.

## The definition

```
progress_percentage = completed lessons / lessons in the course, as a whole number, rounded down
```

- **Lessons in the course** are the ones the student can see now: the lesson is published and not
  archived, and its module is published and not archived (the same rule as the course outline).
- **Completed** is a recorded completion by this student of one of those lessons.
- **Rounded down**, so `100` means every lesson is done, never 199 of 200.
- A course with no lessons has `0`.
- Nothing is stored for the percentage. It is read from the records on every request, so it cannot
  disagree with them. The code is `App\Services\CourseProgress`; nothing else computes progress.

### What changes the figure

| Event | Effect for students already enrolled |
|---|---|
| Student completes or un-completes a lesson | Their figure changes at once. |
| A lesson is added and published | The total grows; a student who had finished everything is no longer at 100%. |
| A lesson or module is unpublished or archived | It stops counting, finished or not. The completion record is kept. |
| It is published or restored again | It counts again, with any completion the student had. |
| A lesson is permanently deleted | Its completions go with it (database cascade). |

## The record

Table `lesson_completions`: `student_id`, `course_id`, `lesson_id`, `completed_at` (plus the usual
timestamps). One row per student per lesson, enforced by a unique index, so completing twice cannot
double count. Completing again keeps the first `completed_at`.

Migration `2026_12_12_000001_create_lesson_completions_table.php`. Until it has run, progress reads
`0` everywhere and the completion routes answer `503`; the rest of the site is unaffected.

## API

| Route | Purpose |
|---|---|
| `PUT /api/student/courses/{courseId}/lessons/{lessonId}/completion` | Marks the lesson complete for the signed-in student. |
| `DELETE /api/student/courses/{courseId}/lessons/{lessonId}/completion` | Marks it not complete. |

Both return `{ data: { lesson_id, completed, completed_at, progress: { progress_percentage, completed_lessons, total_lessons } } }`
and can be repeated: the same request twice leaves the same state.

The figure is returned, as `progress_percentage`, `completed_lessons` and `total_lessons`, by:

- `GET /api/student/dashboard`: each entry of `enrollments`.
- `GET /api/student/courses`: each course.
- `GET /api/student/courses/{courseId}/dashboard`: `enrollment`. Each lesson in `modules[].lessons[]` also has `completed`.

## Who may do what

- Always about the signed-in student: there is no student in the path, so another student's record
  cannot be named, read or changed. Each student's calls only ever touch their own rows.
- The student must be enrolled and not withdrawn (`404` otherwise), and the lesson must be a visible
  lesson of that course (`404` otherwise).
- The course content rules run first, so a course that has not started, or is locked for an unpaid
  balance or a manual restriction, refuses completions as it refuses its content (`403`).
- Instructors and administrators are not students and cannot use these routes.

## Screens

The course page's outline has a toggle per lesson (`aria-pressed`, "Mark … complete"). After each
change it shows the figure the server returned. The dashboard and "My courses" show the same figure.

## Tests

`backend/tests/Feature/LessonProgressTest.php` (persistence across sign-out and sign-in; the same
value on three screens; adding, hiding and archiving a lesson; per-student privacy; refusals) and
`src/__tests__/pages/student/CourseDashboard.test.tsx`.

## Not built here

Instructor-side progress (#65) and the lesson-by-lesson resume point (#51) read from this record.
The instructor dashboard does not show student progress yet.
