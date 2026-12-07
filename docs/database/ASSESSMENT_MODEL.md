# Assessment Model: Assignments, Submissions, Quizzes and Grades

**Issue:** #19 (DATA-06) Define assignment, submission, quiz and grading data structures
**Owner:** Dadzie15 (Member 7, Database)
**Date:** 7 December 2026
**Design:** `docs/database/DB_DESIGN.md` §5
**Unblocks:** #57, #58, #59, #69, #71, #72, #73

## 1. The model

```mermaid
erDiagram
    courses ||--o{ assignments : has
    assignments ||--o{ submissions : receives
    submissions ||--o{ submission_files : attaches
    submissions |o--o| grades : "graded by"
    courses ||--o{ quizzes : has
    quizzes ||--|{ quiz_questions : contains
    quiz_questions ||--o{ quiz_question_options : offers
    quizzes ||--o{ quiz_attempts : "attempted in"
    quiz_attempts ||--|{ quiz_attempt_answers : records
    quiz_attempts |o--o| grades : "graded by"
    grades ||--o{ grade_revisions : history
```

| Table | Change |
|---|---|
| `assignments` | **Added** `max_marks`, `status` (`draft`/`published`/`closed`/`archived`), `opens_at`, `submission_type` (`text`/`file`/`text_and_file`), `allow_late`, `allow_resubmission`, `allowed_file_types`, `max_file_kb`, `published_at`, `closed_at` |
| `submissions`, `submission_files` | Unchanged (already hold text, files and submission time) |
| `quizzes` | **New**: availability window `opens_at`/`closes_at`, `duration_minutes`, `max_attempts`, `attempt_scoring` (`highest`/`latest`), `total_marks`, `pass_marks`, `shuffle_questions`, `status`, `results_release` (`immediate`/`after_close`/`manual`), `results_released_at` |
| `quiz_questions` | **New**: `type` (`multiple_choice`, `multiple_response`, `true_false`, `short_answer`, `essay`), **`marking` (`auto`/`manual`)**, `prompt`, `marks`, `order_index`, `model_answer`, `settings` |
| `quiz_question_options` | **New**: `label`, `is_correct`, `order_index` |
| `quiz_attempts` | **New**: `attempt_no`, `started_at`, `expires_at`, `submitted_at`, `status` (`in_progress`, `submitted`, `awaiting_review`, `graded`, `expired`), `auto_score`, `score`. Unique `(quiz_id, student_id, attempt_no)` |
| `quiz_attempt_answers` | **New**: `selected_option_ids`, `answer_text`, `is_correct`, `marks_awarded`, `feedback`, `marked_by`, `marked_at`, `saved_at`. Unique `(attempt_id, question_id)` |
| `grades` | **Added** `quiz_attempt_id`, `released_at`, `released_by`; `submission_id` now nullable. One table grades both assignments and quizzes |
| `grade_revisions` | **New**: every version of a grade, append-only |

Migrations: `2026_12_07_000001` to `000004`. Marks use `decimal(6,2)`: they are not money.

## 2. How the acceptance criteria are met

| #19 criterion | How |
|---|---|
| Quiz, question, option, attempt and attempt-answer tables exist and are migrated | `quizzes`, `quiz_questions`, `quiz_question_options`, `quiz_attempts`, `quiz_attempt_answers` |
| Assignment and grade tables support publication state, deadlines, marks, feedback and release state | `assignments.status`, `published_at`, `opens_at`, `due_at`, `max_marks`; `grades.score`, `max_score`, `feedback`, `released_at`, `released_by` |
| The attempt limit and availability window are enforceable from the stored configuration | `Quiz::canStartAttempt()` reads `status`, `opens_at`, `closes_at`, `max_attempts`; `attemptExpiry()` sets `quiz_attempts.expires_at` from `duration_minutes`, cut short at `closes_at`; the unique key stops a duplicate attempt number (tested) |
| Human-assessed question types are representable | `quiz_questions.marking = 'manual'` (essays and short answers by default); `QuizAttempt::answersAwaitingReview()` lists answers still to mark; `marked_by`/`marked_at` record who marked them |
| FR: a quiz attempt records start time, submission time, per-question answers and score | `started_at`, `submitted_at`, `quiz_attempt_answers`, `auto_score`/`score` |
| Objective: grading is uniform across assignments and quizzes | One `grades` table: a grade belongs to a submission **or** a quiz attempt (the model refuses neither or both), with the same marks, feedback, release and revision history |

## 3. Rules the feature issues should follow

1. **Students see only released grades:** `Grade::released()`, `isReleased()`, `release($admin)`. Quiz results also follow `Quiz::resultsReleased()`.
2. **`is_correct` and `model_answer` are hidden** in JSON by default. Use `makeVisible()` only for instructors or after release.
3. **New assignments start as `draft`** (the database default). Until #69 adds a publish action, code that creates assignments should set `status = published` if they should be visible at once.
4. **Grade history:** the `Grade` model writes a `grade_revisions` row on create and on every change to marks, feedback or release.
5. **Delete protection:** attempts, answers, grades and revisions use `restrict`, so a quiz or question anyone has answered cannot be deleted; close or archive it instead.

## 4. Not in #19

- `assignments.course_id` delete rule (`set null` → `restrict`, `DB_DESIGN.md` §11) and multiple submission attempts (`submissions.attempt_no`, §5.2) are left for #11, because they change existing keys.
- `grades.submission_id` is not made unique yet; #11 should check for duplicates first.

## 5. Migration safety (#20)

| Migration | Class | Notes |
|---|---|---|
| `000001` extend assignments | Data-changing (fills new columns) | Existing assignments → `published`, so nothing changes for students |
| `000002` quiz tables, `000004` grade_revisions | Safe | New tables |
| `000003` extend grades | Data-changing (loosens a constraint, fills new column) | Existing grades → released. `down()` refuses while quiz grades exist |

Both data-changing rows are in `MIGRATION_SAFETY.md` §7. The PR needs **qd-required**.

**Rehearsal (7 Dec 2026, cloud):** all 35 migrations from 2026 (main plus #19): migrate, roll back 35 and migrate again compared equal on MariaDB 10.11; the same set also ran on SQLite. A quiz scenario checked every rule in section 2. Evidence: `rehearsals/2026-12-07-19-mariadb-cloud.txt`.
