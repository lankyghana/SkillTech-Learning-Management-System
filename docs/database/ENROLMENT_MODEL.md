# Enrolment Model: Students, Courses, Cohorts and Instructors

**Issue:** #17 (DATA-04) Model enrolment relationships between students, courses and cohorts
**Owner:** Dadzie15 (Member 7, Database)
**Date:** 4 December 2026
**Design:** `docs/database/DB_DESIGN.md` §4.1, §4.2 and §8
**Builds on:** the team's `2026_12_01_100001_add_status_to_enrollments_table` (enrolment status and dates) and `2026_12_01_100006_extend_announcements` (audience and publication). #17 keeps those as they are and only adds the cohort and instructor-assignment pieces.
**Unblocks:** #34 (cohort management), #36 (enrolment management), #37 (instructor assignment), #40 (announcements)

## 1. What #17 adds

```mermaid
erDiagram
    cohorts ||--o{ cohort_course : offers
    courses ||--o{ cohort_course : "runs in"
    users ||--o{ enrollments : "student_id"
    courses ||--o{ enrollments : "course_id"
    cohorts |o--o{ enrollments : "cohort_id (optional)"
    courses ||--o{ course_instructors : "staffed by"
    users ||--o{ course_instructors : "instructor_id"
    cohorts |o--o{ announcements : "cohort_id (optional)"
```

| Table | Change | Delete rules |
|---|---|---|
| `cohorts` | **New**: `code` (unique), `name`, `description`, `starts_on`, `ends_on`, `status` (`draft`/`active`/`archived`, default `draft`), `archived_at` | Referenced with `restrict`, so a cohort with enrolments or announcements is archived, never deleted |
| `cohort_course` | **New** pivot: `cohort_id`, `course_id`, `created_at`; primary key on the pair | `cascade` on both (configuration only) |
| `course_instructors` | **New**: `course_id`, `instructor_id`, `role` (`lead`/`assistant`), `starts_on`, `ends_on` (empty = open-ended), `capabilities` (json), `assigned_by` | `restrict` on course and instructor; `set null` on `assigned_by` |
| `enrollments` | **Added** `cohort_id` (nullable) and index `(cohort_id, status)` | `cohort_id` → cohorts `restrict` |
| `announcements` | **Added** `cohort_id` (nullable) and index `(cohort_id, status)` | `cohort_id` → cohorts `restrict` |

Migrations: `2026_12_05_000001` to `000006`. No existing column is changed or removed.

## 2. How the acceptance criteria are met

| #17 criterion | How |
|---|---|
| Cohort, enrolment and instructor-assignment tables and relationships exist and are migrated | The 6 migrations above; new models `Cohort` and `CourseInstructor`; relationships added to `Enrollment`, `Course`, `User` and `Announcement` |
| An enrolment can be resolved to its cohort, and a cohort to its enrolments | `$enrollment->cohort` and `$cohort->enrollments` (tested) |
| Instructor assignment supports a start and end of the assignment period | `course_instructors.starts_on` / `ends_on`; `CourseInstructor::current()` and `isCurrent()`; `$course->currentInstructors` and `$user->taughtCourses` return only assignments in their period (tested: ending an assignment removes the course from the instructor's current list but keeps the history row; an assignment starting next week is not current yet) |
| Existing enrolment records remain valid after migration | Rehearsed (section 5): every row count, total and status breakdown identical after migrate, rollback and migrate again. Every enrolment keeps its student, course, status, payment status and amounts |

## 3. Relationships (Eloquent)

| Model | Relationship | Returns |
|---|---|---|
| `Cohort` (new) | `courses()` | courses offered in the cohort (attach with `['created_at' => now()]`) |
| | `enrollments()` | enrolments in the cohort |
| | `announcements()` | cohort announcements |
| | `active()` scope, `archive()` | |
| `CourseInstructor` (new) | `course()`, `instructor()`, `assignedBy()`; `current()` scope; `isCurrent()` | |
| `Enrollment` | `cohort()` (added) | |
| `Announcement` | `cohort()` (added) | |
| `Course` | `cohorts()` | cohorts the course runs in |
| | `instructorAssignments()` | every assignment, past and present |
| | `currentInstructors()` | instructors assigned today, with pivot `role`, `starts_on`, `ends_on` |
| `User` | `enrollments()` | the student's enrolments |
| | `enrolledCourses()` | courses with an **active** enrolment (`Enrollment::STATUS_ACTIVE`) |
| | `courseAssignments()` | the instructor's assignments, past and present |
| | `taughtCourses()` | courses the instructor is assigned to today |

Allowed values follow the team's convention of string constants on the model: `Cohort::STATUSES`, `CourseInstructor::ROLES`. `Announcement::AUDIENCE_COHORT` is defined but **not yet added to `Announcement::AUDIENCES`**, so the API cannot create cohort announcements until #40 makes the feed show them.

## 4. Decisions

1. **`cohort_id` on existing enrolments stays empty.** Nothing in today's data says which intake a student belonged to, so the migration does not guess. Administrators assign cohorts through #36; new enrolments should set it once cohorts exist.
2. **Enrolment status is the team's.** `status`, `activated_at`, `withdrawn_at` and `completed_at` come from `2026_12_01_100001`; #17 does not change them.
3. **Instructor assignments.** Every existing course gets one current `lead` assignment for its `courses.instructor_id`, starting on the course's creation date. `courses.instructor_id` stays as the "lead instructor" shortcut until all code reads `course_instructors`. Assignments are ended by setting `ends_on`, never deleted.
4. **Cohorts are archived, not deleted,** once anything points at them (tested: deleting a cohort with an enrolment is refused by the database).
5. **Not in #17** (`DB_DESIGN.md` §4): lesson progress and content publication (#55, #68), enrolment money in minor units (#18).

**Since #34 (cohort management):** the application now writes these tables, with no schema change. `cohorts` and `cohort_course` are managed through `/api/admin/cohorts`, which also sets and clears `enrollments.cohort_id` (this replaces "through #36" in decision 1 for existing enrolments). The rules the database does not enforce are enforced there, with the cohort row locked: an enrolment joins only a cohort that offers its course and only one cohort; a course is not removed while an enrolment of the cohort is for it; an archived cohort does not change; no cohort is deleted. Code that writes `cohort_id` elsewhere (#36) must keep the same rules. See `docs/implementation/PHASE_3_COHORT_MANAGEMENT.md`.

## 5. Migration safety (#20)

| Migration | Class | Notes |
|---|---|---|
| `000001` cohorts, `000002` cohort_course, `000003` course_instructors | Safe | New tables |
| `000004` backfill course_instructors | Data-changing (insert only) | Idempotent; stops if any course is left unassigned. In the register, `MIGRATION_SAFETY.md` §7 |
| `000005` enrollments.cohort_id, `000006` announcements.cohort_id | Safe | Nullable column, foreign key and index. `down()` drops the foreign key before the index (MySQL needs this) |

The PR needs the **qd-required** label because of `000004`.

**Rehearsal (4 Dec 2026, cloud, MariaDB 10.11):** `RehearsalSeeder` was loaded on the November 2025 schema, then all 31 migrations from 2026 onwards ran (the team's `2026_12_01` migrations included). Migrate, roll back 31, and migrate again all compared equal. 8 of 8 courses got a lead assignment; every enrolment kept its status and amounts with `cohort_id` empty. The relationship checks in section 2 were run on the same data. Evidence: `rehearsals/2026-12-04-17-mariadb-cloud.txt`.
