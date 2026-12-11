# Students taking quizzes (#58)

Students start, answer and submit quizzes that instructors publish (#72). Reviewing and grading human-assessed answers is #73; showing full results is #59. No migration: the tables are from #19.

## Who may take a quiz

A student with a non-withdrawn enrolment in the quiz's course, and only a **published** quiz. Anything else (draft, archived, another course, no enrolment) is `404`. If the course's access is paused for the student (outstanding balance, manual restriction, course not started, withdrawn) the usual `403` and `code` are returned, so the screen can say why.

## Limits, all enforced by the server's clock

| Limit | Rule |
| --- | --- |
| Availability window | A new attempt can start from `opens_at` (inclusive) until `closes_at` (exclusive). Before: `403 QUIZ_NOT_OPEN`. After: `403 QUIZ_CLOSED`. |
| Attempt limit | Every attempt ever started counts, finished or abandoned. At `max_attempts`: `403 ATTEMPTS_EXHAUSTED`. Raising the limit (#72) gives the student the extra attempts. A unique key (quiz, student, attempt number) and a lock on the quiz row stop two simultaneous starts from using the same number. |
| Time limit | `expires_at` is set when the attempt starts: now plus the duration, cut short at `closes_at`. A quiz with neither has no timer. The client shows `seconds_remaining` from the server and never decides expiry. |

## The interrupted attempt

**The clock never stops.** If the student closes the browser, loses connection or the tab crashes:

- Answers are saved as the student goes (the screen saves a moment after each change), so a refresh or a return shows them again from the server.
- Opening the quiz again, or pressing Start, **resumes the same attempt** with the time that is left. It does not use another attempt.
- Once `expires_at` passes the attempt is over. It is submitted with the answers saved so far.

## Auto-submit on expiry

An expired attempt is submitted by whichever happens first:

1. any request that touches it (reading the attempt, saving answers, submitting, or opening the student's quiz list);
2. the scheduled `quizzes:finalize-expired` command, every minute (needs the server cron for `schedule:run`, docs/NOTIFICATIONS.md).

Because (1) does not wait for the cron, the rule holds even if the schedule is not running; the command only makes sure an abandoned attempt is marked promptly. `submitted_at` is set to `expires_at`, never later, and `timed_out` is true. Saving answers after expiry is refused (`409 ATTEMPT_EXPIRED`). A submit request after expiry ends the attempt but does not save the answers it carries.

## Marking at submission

- Multiple choice, multiple response and true/false: full marks only when the chosen options are exactly the correct ones.
- Short answer with accepted answers: full marks on a match after trimming and collapsing spaces; case is ignored unless the question is case sensitive.
- Essays and short answers without accepted answers wait for an instructor (#73). If left empty they score 0 at once.
- Every question gets an answer row, so the manual answers with no `marked_at` are exactly what is waiting.
- The attempt becomes `graded` (score = auto score) or `awaiting_review` (score stays empty until #73 finishes).

## What a student never receives

`is_correct`, accepted answers, model answers and other students' attempts. A score is returned only for a graded attempt of a quiz whose results are released.
