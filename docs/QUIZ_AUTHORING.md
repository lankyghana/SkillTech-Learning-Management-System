# Quiz authoring (#72)

Instructors build and configure quizzes for the courses they teach. Students taking quizzes is #58 and marking human-assessed answers is #73; both read what is stored here. The tables are from #19 ([database/ASSESSMENT_MODEL.md](database/ASSESSMENT_MODEL.md)); this change adds no migration.

## Who and where

Every route needs `teaching.manage` and then `CoursePolicy::teach`: an administrator, or an instructor with a current assignment to the quiz's course. A quiz cannot be created on any other course (`403`). Students and instructors from other courses get `403` on every quiz route, so a draft cannot be reached by direct link. #58 must read only `Quiz::published()` and add its own student routes.

## Question types

| Type | Marked by | Needs |
| --- | --- | --- |
| `multiple_choice` | system | 2 to 10 options, exactly one correct |
| `multiple_response` | system | 2 to 10 options, at least one correct |
| `true_false` | system | `correct_answer` (true or false); the two options are made by the server |
| `short_answer` | **instructor** by default; **system** when `accepted_answers` is given | optional `accepted_answers` (up to 20) and `case_sensitive` |
| `essay` | **instructor** | optional `model_answer` |

`marking` (`auto` or `manual`) is worked out by the server and returned with `needs_human_marking`, so the editor and #73 can tell the two apart. `model_answer`, `is_correct` and `accepted_answers` are returned to instructors only.

## Configuration

`opens_at` and `closes_at` (the availability window; `closes_at` must be after `opens_at`), `duration_minutes` (1 to 1440), `max_attempts` (1 to 20), `attempt_scoring` (`highest` or `latest`), `pass_marks`, `shuffle_questions`, `results_release` (`immediate`, `after_close`, `manual`), `module_id` (a module of the same course).

**Total marks** are the sum of the question marks and are recalculated on every question change; they are not typed in separately, so they can never disagree with the questions. `pass_marks` may not exceed them.

A quiz starts as a **draft**. Publishing needs at least one question, marks above zero, a pass mark within the total and a closing time that has not passed. Unpublishing returns it to draft. To stop new attempts on a published quiz, set `closes_at`.

## The edit rule for a quiz with attempts

Once any student has started an attempt, nothing that would change a mark already given or recorded can change.

| | Before any attempt | After the first attempt |
| --- | --- | --- |
| Title, instructions, module, opens at, closes at, duration, results release, shuffling | editable | editable (a new duration applies to attempts started later) |
| Attempt limit | editable | can be raised, never lowered |
| Pass mark, attempt scoring | editable | locked |
| Add or remove a question | allowed | refused |
| Question type, marks, options, correct answers, accepted answers | editable | locked |
| Question prompt and model answer wording | editable | editable (typos and clarifications) |
| Question order | editable | editable |
| Back to draft | allowed | refused |
| Delete | deletes the quiz | **archives** it: hidden from lists, kept with every attempt and grade |

Refusals are `422` with the reason, and nothing is saved. The quiz response carries `locked: true` once attempts exist, so the editor can disable the locked fields. Each change runs in one transaction with the quiz row locked; #58 must lock the same row when it starts an attempt, so an edit and a new attempt cannot interleave.

## Audit

`quiz.created`, `.updated`, `.published`, `.unpublished`, `.archived`, `.deleted`, `.question.added`, `.question.updated`, `.question.removed` and `.question.reordered`, with before and after values.
