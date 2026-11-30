# Target Database Design

**Issue:** #10 [DATABASE] Design and maintain the platform database structure
**Owner:** Dadzie15 (Member 7, Database)
**Date:** 30 November 2026
**Status:** Draft for review
**Builds on:** `docs/database/DB_REVIEW.md` (#15, PR #131)
**Implemented by:** #16 and #20 (migration hygiene and safety), #17 (enrolment), #18 (payments and restrictions), #19 (assessment), #11 (validation and integrity)

This document is the agreed target shape of the database for the SRS v1.0 development period. It defines:

* the conventions that every new migration follows (section 1);
* every new table and every change to an existing table (sections 3 to 9);
* which issue builds each part, and in what order (section 10).

**What #10 asks for, and where it is:**

| #10 acceptance criterion | Section |
|---|---|
| An entity-relationship model covering all documented features | 2 (diagram), 3 to 9 (entities and columns) |
| Each feature area maps to named tables and relationships | 10 |
| Every foreign key has an explicit deletion rule | 11 |
| Index decisions recorded with the query each serves | 12 |
| Laravel / Eloquent, MySQL / MariaDB, `defaultStringLength(191)` | 1, 13 |
| Reviewed and accepted by the Quality & Debt Lead and the Modernization Leads | 17 (sign-off) |

The entities #10 names map as follows: cohorts → `cohorts`; instructor assignments → `course_instructors`; installment plans and periods → `installment_plans` and `installment_plan_items`; payment transactions → `payments`, `payment_allocations` and `ledger_entries`; account notices → `account_notices`; account restrictions → `account_restrictions`; quizzes, quiz questions and quiz attempts → `quizzes`, `quiz_questions`, `quiz_question_options`, `quiz_attempts` and `quiz_attempt_answers`; notifications → `notifications`.

This document creates no migrations. Each implementing issue writes its own, following these rules.

Wherever the SRS leaves a decision open (SRS 13.2), this design uses the SRS's proposed default and marks it **[D]**. If the team decides otherwise, only the marked fields change.

---

## 1. Conventions

These apply to every new table and every new column from now on.

| Topic | Rule | Why |
|---|---|---|
| Primary keys | New domain tables use **UUID** (`$table->uuid('id')->primary()` and `HasUuids` in the model). Pure lookup tables (`roles`, `permissions`) use `bigint` ids. | Matches the existing courses, enrolments and payments tables, which all use UUIDs. |
| Foreign keys | Always declared with `foreignUuid()` / `foreignId()` and an explicit delete rule. | No silent orphans, like `enrollment_intents` has today. |
| Delete rules | Every FK states its rule explicitly; section 11 lists all of them. **History** (enrolments, payments, installments, ledger, submissions, grades, attempts, notices, restrictions) uses **`restrict`**. **Course content and configuration** (modules, lessons, quiz questions, plan items, pivot rows) uses `cascade`; a restrict further down still blocks the delete once students have history. **Optional links** use `nullOnDelete`. | SRS NFR-006, ADM-035, ADM-047: history is never lost by deleting a parent. |
| Removing records | Records are retired by status (`archived`, `withdrawn`, `released`), never deleted. `softDeletes()` is not used, because it hides rows from reports. | Reports and audits need the old rows. |
| Money | **Integer minor units** (`unsignedBigInteger('…_minor')`, pesewas for GHS) plus `char(3) currency`. Signed `bigInteger` only in the ledger. No decimals and no float casts. | Exact arithmetic; it also ends the decimal/minor duplication found in #15 §5.7. |
| Status columns | `string(32)` with the allowed values held in a PHP backed enum (`app/Enums`), validated in the application and listed in this document. No database `enum()` columns. | Adding a value to a MySQL `enum` needs an ALTER, and on SQLite a table rebuild. |
| Dates | `date` for calendar days (due dates, cohort dates). `dateTime` for moments. Store in UTC. | `timestamp` columns overflow in 2038, and some MySQL settings rewrite them on update. |
| Names | Tables plural snake_case. Pivot tables use the two singular names in alphabetical order (`cohort_course`). Booleans start with `is_`, `allow_` or `auto_`. Moment columns end in `_at`, date columns in `_on`. | Laravel defaults. |
| Indexes | Index every foreign key explicitly, plus each column a list screen filters on. Name composite indexes `{table}_{cols}_index`. | SQLite and PostgreSQL do not index foreign keys automatically. |
| Actor columns | Required actor columns on history (`assignments.created_by`, `grades.graded_by`, `quizzes.created_by`, `announcements.author_id`) use `restrict`, matching the #20 proposed migration. Optional actor columns (`approved_by`, `released_by`, `recorded_by` and similar) are nullable with `nullOnDelete`. | Users are deactivated, not deleted; `restrict` turns an accidental delete into an error. |
| Migrations | One concern per migration. Never edit a migration that has run anywhere. Schema and data changes go in separate migrations. Every `down()` reverses its own `up()`. | Rules from #16; prevents the drift found in #15. |

---

## 2. Target entity relationship diagram

The diagram shows new tables and the existing tables they attach to. Framework tables and unchanged tables (`settings`, `admin_invitations`, `messages`, `certificates`, `course_sessions`) are left out.

```mermaid
erDiagram
    users ||--o{ role_user : has
    roles ||--o{ role_user : grants
    roles ||--o{ permission_role : includes
    permissions ||--o{ permission_role : in

    cohorts ||--o{ cohort_course : offers
    courses ||--o{ cohort_course : "part of"
    courses ||--o{ course_instructors : "taught by"
    users ||--o{ course_instructors : teaches

    users ||--o{ enrollments : student
    courses ||--o{ enrollments : in
    cohorts |o--o{ enrollments : intake
    enrollments ||--o{ lesson_progress : tracks
    course_lessons ||--o{ lesson_progress : on

    courses ||--o{ course_modules : has
    course_modules ||--o{ course_lessons : has
    courses ||--o{ resources : has
    course_lessons |o--o{ resources : "attached to"

    courses ||--o{ assignments : has
    assignments ||--o{ submissions : receives
    submissions ||--o| grades : "graded as"
    grades ||--o{ grade_revisions : history

    courses ||--o{ quizzes : has
    quizzes ||--o{ quiz_questions : contains
    quiz_questions ||--o{ quiz_question_options : offers
    quizzes ||--o{ quiz_attempts : "attempted in"
    quiz_attempts ||--o{ quiz_attempt_answers : records

    installment_plans ||--o{ installment_plan_items : defines
    enrollments ||--o{ student_installments : owes
    installment_plans ||--o{ student_installments : "issued from"
    enrollments ||--o{ payments : "paid by"
    payments ||--o{ payment_allocations : splits
    student_installments ||--o{ payment_allocations : settles
    enrollments ||--o{ ledger_entries : statement

    users ||--o{ account_notices : receives
    users ||--o{ account_restrictions : "subject of"
    student_installments |o--o{ account_restrictions : triggers

    announcements ||--o{ announcement_reads : "read by"
    users ||--o{ notifications : receives
```

---

## 3. Roles and permissions (SRS ADM-060, SYS-004, INS-044)

Implemented with #4 (role-based access control). The database part belongs here.

**roles**: `id` bigint, `key` string(32) unique (`admin`, `instructor`, `student`, plus later staff roles such as `finance_admin`), `name`, timestamps.

**permissions**: `id` bigint, `key` string(64) unique (for example `users.manage`, `finance.manage`, `notices.manage`, `restrictions.manage`, `academic.manage`), `description`, timestamps.

**permission_role**: `permission_id`, `role_id`. The primary key is the pair. Both FKs cascade, because this is pure configuration.

**role_user**: `role_id`, `user_id`, `granted_by` (nullable FK users), `created_at`. The primary key is `(role_id, user_id)`.

**users.role stays** as the user's *primary portal* role, which decides where they land after login (SYS-002). `role_user` adds any extra roles. A seeder creates the three base roles and gives every existing user the row that matches `users.role`, so nobody loses access.

---

## 4. Cohorts, course assignment and enrolment (#17)

### 4.1 New tables

**cohorts** (ADM-040, ADM-041)

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| code | string(32), unique | short identifier, for example `2027-JAN-WEB` |
| name | string | |
| description | text, null | |
| starts_on / ends_on | date / date null | |
| status | string(32) | `draft`, `active`, `archived` |
| archived_at | dateTime, null | |
| timestamps | | |

Indexes: `status`, `starts_on`.

**cohort_course** (ADM-043): `cohort_id` (FK cascade), `course_id` (FK cascade), `created_at`. The primary key is the pair. One course can run in many cohorts.

**course_instructors** (ADM-046, INS-003, INS-052)

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| course_id | FK courses, restrict | |
| instructor_id | FK users, restrict | |
| role | string(32) | `lead`, `assistant` |
| starts_on | date | |
| ends_on | date, null | null means current |
| capabilities | json, null | for example `["content.edit","grading"]` **[D]** (instructor permissions) |
| assigned_by | FK users, null on delete | |
| timestamps | | |

Indexes: `(course_id, ends_on)` and `(instructor_id, ends_on)`. An instructor sees a course when they have a row with `starts_on <= today` and `ends_on` null or in the future.

**Backfill:** one `lead` row per existing course, taken from `courses.instructor_id`, with `starts_on = courses.created_at`. `courses.instructor_id` stays for now as the "lead instructor" shortcut. It can be dropped once all code reads `course_instructors`.

### 4.2 Changes to `enrollments`

| Change | Detail |
|---|---|
| add `cohort_id` | uuid null, FK cohorts restrict, idx |
| add `status` | string(32): `pending` (awaiting first payment), `active`, `suspended`, `withdrawn`, `completed`; idx `(student_id, status)` |
| add `activated_at`, `withdrawn_at`, `completed_at` | dateTime null |
| keep `payment_status` | becomes a cached summary that the ledger keeps up to date (section 6.4) |
| keep `unique(student_id, course_id)` | **Re-enrolment rule:** a withdrawn student who re-enrols has the *same row* moved back to `active`, so ADM-045 holds without a partial unique index |
| deprecate `access_locked` | replaced by `account_restrictions` (section 7); kept read-only until #47 and #48 switch over |
| deprecate `payment_id` | replaced by `payments.enrollment_id` (section 6.3) |
| money columns | add `total_minor`, `paid_minor`, `balance_minor` (backfilled ×100); the decimal columns are dropped in a later clean-up release |

**Backfill for `status`:** `paid` becomes `active`, `pending` becomes `pending`, `failed` becomes `pending`. The migration changes no amounts.

### 4.3 Learning progress (STU-012 to STU-014, INS-041)

**lesson_progress**: `id` uuid, `enrollment_id` (FK restrict), `lesson_id` (FK course_lessons restrict), `first_opened_at`, `last_accessed_at`, `completed_at` (null), timestamps. Unique key `(enrollment_id, lesson_id)`; index `(enrollment_id, last_accessed_at)` for "resume where I left off".

Course progress is calculated, not stored: completed lessons divided by published lessons.

### 4.4 Content publication (INS-012, STU-015)

* Add to `course_modules` and `course_lessons`: `status` string(32) (`draft`, `published`, `archived`) and `published_at` dateTime null. **Backfill** `published` for every existing row, so students see what they see today.
* Add to `resources`: `lesson_id` (null, FK cascade), `order_index`, `status`, `published_at`. Also add a `Resource` model.
* For `courses`: `published` stays the single visibility flag. `status` is kept in sync until the code stops reading it (#10 follow-up).

---

## 5. Assessment (#19)

### 5.1 Assignments (INS-020 to INS-022)

Add to `assignments`:

| Column | Type | Notes |
|---|---|---|
| max_marks | decimal(6,2), default 100 | marks are not money, so decimals are fine |
| opens_at | dateTime, null | issue date |
| status | string(32) | `draft`, `published`, `closed`, `archived`; idx `(course_id, status, due_at)` |
| submission_type | string(32) | `text`, `file`, `text_and_file` |
| allow_resubmission | boolean, default false | |
| max_attempts | unsignedSmallInteger, null | null means unlimited when resubmission is allowed |
| allowed_file_types / max_file_kb | json null / unsignedInteger null | STU-02x upload rules |
| published_at, closed_at | dateTime, null | |

**Backfill:** existing assignments become `published` with `submission_type = text_and_file`, so behaviour does not change. `created_by` stays required, and its delete rule becomes `restrict` (the #20 proposed migration). `course_id` changes from `set null` to `restrict`, because an assignment without a course has no meaning.

### 5.2 Submissions

* Add `attempt_no` (unsignedSmallInteger, default 1) and `status` string(32): `submitted`, `late`, `returned`, `resubmission_requested`.
* Replace `unique(assignment_id, user_id)` with `unique(assignment_id, user_id, attempt_no)`.
* `file_url` is legacy. New uploads always go to `submission_files`.

### 5.3 Grades (INS-024, INS-025, STU-040)

* `grades.submission_id` becomes **unique**, so there is one current grade per submission.
* Add `released_at` dateTime null. Students see only released grades.
* `graded_by` stays required, with delete rule `restrict` (the #20 proposed migration).
* New table **grade_revisions**: `id` uuid, `grade_id` (FK restrict), `score`, `max_score`, `feedback`, `graded_by` (null FK), `created_at`. A row is written on every change and never edited.

### 5.4 Quizzes (STU-030 to STU-036, INS-030 to INS-037)

**quizzes**

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| course_id | FK courses, restrict | |
| created_by | FK users, restrict | |
| title, instructions | string, text null | |
| opens_at / closes_at | dateTime, null | availability window |
| duration_minutes | unsignedSmallInteger, null | time limit |
| max_attempts | unsignedSmallInteger, default 1 | |
| total_marks | decimal(6,2) | sum of question marks, recalculated on publish |
| status | string(32) | `draft`, `published`, `closed`, `archived` |
| results_release | string(32) | `immediate`, `after_close`, `manual` |
| results_released_at | dateTime, null | for manual release |
| timestamps | | |

Index: `(course_id, status)`.

**quiz_questions**: `id` uuid, `quiz_id` (FK cascade), `type` string(32) (`multiple_choice`, `true_false`, `short_answer`, `essay`) **[D]**, `prompt` text, `marks` decimal(6,2), `order_index`, `settings` json null, timestamps. Index: `(quiz_id, order_index)`.

**quiz_question_options**: `id` uuid, `question_id` (FK cascade; the application blocks edits once the quiz is published, and `quiz_attempt_answers` blocks deletes once anyone has answered), `label` text, `is_correct` boolean, `order_index`. The API must never send `is_correct` to students before results are released (STU-036).

**quiz_attempts**: `id` uuid, `quiz_id` (FK restrict), `student_id` (FK users restrict), `enrollment_id` (FK restrict), `attempt_no`, `started_at`, `expires_at` (the server-side time limit, STU-032), `submitted_at` null, `status` (`in_progress`, `submitted`, `graded`, `expired`), `score` decimal(6,2) null, `graded_by` null FK, `graded_at` null, timestamps. Unique key `(quiz_id, student_id, attempt_no)`; index `(student_id, status)`.

**quiz_attempt_answers**: `id` uuid, `attempt_id` (FK cascade), `question_id` (FK restrict), `option_id` (null FK, restrict), `answer_text` text null, `is_correct` boolean null, `marks_awarded` decimal(6,2) null, `graded_by` null FK, `saved_at`. Unique key `(attempt_id, question_id)`, so a save overwrites the earlier answer (STU-033).

---

## 6. Installments, payments and ledger (#18, with #42 to #45)

### 6.1 Installment plans (PAY-001 to PAY-009)

**installment_plans**

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| name | string | |
| scope_type | string(32) | `cohort`, `course`, `enrollment` **[D]**: default is per cohort, with per-student exceptions |
| cohort_id / course_id | uuid null FKs, restrict | set according to `scope_type` |
| total_minor / currency | unsignedBigInteger / char(3) | |
| installment_count | unsignedTinyInteger | must equal the number of items (#11 validation) |
| grace_days | unsignedSmallInteger, default 0 | **[D]**: per plan |
| auto_restrict | boolean, default true | **[D]** |
| auto_release | boolean, default true | |
| release_rule | string(32) | `overdue_settled` or `fully_settled` **[D]**: must be decided before #48 |
| allow_partial | boolean, default false | **[D]** |
| applies_to | string(32) | `new_enrollments`, `selected_existing` (PAY-008) |
| status | string(32) | `draft`, `active`, `retired` |
| version | unsignedInteger, default 1 | increases when an active plan is edited |
| created_by / approved_by | FK users, null on delete | |
| timestamps | | |

**installment_plan_items** (the installment *periods*): `id` uuid, `plan_id` (FK cascade), `sequence`, `amount_minor`, `due_on` date null, `due_offset_days` int null (days after enrolment; exactly one of the two is set) **[D]**, `description`. Unique key `(plan_id, sequence)`.

**Editing an active plan (PAY-009):** the plan row is updated and `version` increases, and the items are replaced. Schedules already issued are **not** touched. Re-issuing them for selected students goes through 6.2 and needs confirmation.

### 6.2 Student installments (PAY-010, STU-051)

**student_installments**

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| enrollment_id | FK enrollments, restrict | |
| plan_id / plan_version | FK restrict / unsignedInteger | the plan version this row was issued from |
| sequence | unsignedTinyInteger | |
| amount_minor / currency | | copied from the plan item at issue time |
| due_on / grace_ends_on | date / date | `grace_ends_on = due_on + grace_days`, stored so it stays fixed if the plan later changes |
| paid_minor | unsignedBigInteger, default 0 | sum of allocations; kept in sync by the payment service |
| status | string(32) | `upcoming`, `due`, `overdue`, `paid`, `waived`, `superseded` |
| superseded_by | uuid null, self FK | set when a revised schedule replaces this row |
| issued_by | FK users, null on delete | |
| timestamps | | |

Indexes: `(enrollment_id, sequence)`, `(status, grace_ends_on)` for the nightly overdue job (#46), and `(status, due_on)`.

**Backfill for existing enrolments (#20):** a balance today is `enrollments.balance_due` with one `payment_deadline`. Each enrolment with a balance gets one `student_installments` row: `sequence = 1`, `amount_minor` = balance ×100, `due_on` = `payment_deadline`, and `plan_id` = a "Legacy balance" plan with `auto_restrict = false`. Nobody is restricted by the migration itself.

### 6.3 Changes to `payments` (PAY-012 to PAY-015, SRS 7.4, 8.3)

| Change | Detail |
|---|---|
| add `enrollment_id` | uuid null, FK restrict, idx. Backfilled from `enrollments.payment_id` and from the `(student_id, course_id)` match |
| `status` | changes from `enum` to `string(32)`, with the values `pending`, `successful`, `failed`, `abandoned`, `reversed`, `refunded` |
| add `verified_at` | dateTime null, set only by server-side verification (PAY-013) |
| add `recorded_by` | FK users null; set for offline payments (PAY-014), together with `payment_method = offline_*` and `reference` |
| `paystack_reference` | becomes **nullable**. `reference` (unique) is the gateway-neutral idempotency key going forward; backfill `reference = paystack_reference` where it is empty |
| money | `amount_minor` becomes the source of truth and NOT NULL after backfill; remove the `float` cast on `amount` |
| delete rules | `student_id`, `course_id` become `restrict` (already in the proposed #20 migration) |

**payment_allocations**: `id` uuid, `payment_id` (FK restrict), `student_installment_id` (FK restrict), `amount_minor`, `created_at`. Unique key `(payment_id, student_installment_id)`. One payment can settle several installments, and several partial payments can settle one installment (PAY-011).

### 6.4 Ledger (PAY-016, PAY-022, SRS 7.4)

**ledger_entries** (append-only; the model refuses updates and deletes, as `SecurityAuditLog` does)

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| enrollment_id | FK restrict | |
| student_id | FK users restrict | stored as well, for statements per student |
| type | string(32) | `charge`, `payment`, `adjustment`, `refund`, `reversal`, `waiver` |
| amount_minor | **signed** bigInteger | charges are positive; payments, waivers and refunds of a charge are negative. Balance = SUM |
| currency | char(3) | |
| payment_id / student_installment_id | uuid null FKs | |
| reverses_entry_id | uuid null, self FK | a reversal points at the entry it reverses; the original is never edited |
| description | string null | |
| created_by | FK users, null on delete | null means system |
| occurred_at / created_at | dateTime | |

Index: `(enrollment_id, occurred_at)`.

The `enrollments` summary columns (`paid_minor`, `balance_minor`, `payment_status`) and `student_installments.paid_minor` are **caches** of the ledger. The payment service updates them in the same transaction as the ledger insert (NFR-005).

**Backfill:** for each existing enrolment, one `charge` of `total_minor`. For each `successful` payment, one `payment` entry. The migration then checks that every enrolment's ledger balance equals its current `balance_due × 100`, and stops with a list of mismatches instead of guessing.

---

## 7. Account notices and restrictions (ADM-020 to ADM-039)

**account_notices**

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| user_id | FK users, restrict | |
| category | string(32) | `informational`, `payment_reminder`, `payment_overdue`, `account_restriction` (ADM-022) |
| title / message | string / text | |
| related_type / related_id | string null / uuid null | for example a `student_installment` or an `account_restriction` |
| created_by | FK users, null on delete | null means system-generated |
| expires_at | dateTime, null | |
| status | string(32) | `active`, `resolved`, `archived` (ADM-025) |
| resolved_at / resolved_by | dateTime null / FK null | |
| timestamps | | |

Index: `(user_id, status)`.

**account_restrictions**

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| user_id | FK users, restrict | |
| enrollment_id | uuid null, FK restrict | null means the restriction covers the whole account |
| type | string(32) | `payment`, `deactivation`, `security_suspension`, `voluntary_closure` (ADM-039) |
| source | string(32) | `manual`, `automatic` |
| reason | text | required (ADM-031, ADM-037) |
| student_installment_id | uuid null, FK restrict | the overdue installment that triggered it |
| release_condition | string(32) | `overdue_settled`, `fully_settled`, `manual_only` |
| starts_at / ends_at | dateTime / dateTime null | effective date (ADM-031) |
| status | string(32) | `active`, `released`, `overridden` |
| applied_by / released_by | FK users, null on delete | null means system |
| released_at / release_reason | dateTime null / text null | |
| timestamps | | |

Indexes: `(user_id, status)`, `(enrollment_id, status)`, `(type, status)`.

**users.status** keeps only the account lifecycle: `active`, `pending`, `deactivated`, `suspended`, `closed`. Payment restriction **is not** a user status (SRS 7.3: a restricted student can still sign in). Whether a user has an active payment restriction is answered by `account_restrictions`, through one access service (#120).

**Backfill:** every enrolment with `access_locked = true` gets one `payment` restriction, with `source = manual`, `reason = 'Migrated from legacy access lock'` and `release_condition = manual_only`.

---

## 8. Communication

**notifications**: the standard Laravel table (`php artisan make:notifications-table`): uuid `id`, `type`, `notifiable` morphs, `data` text, `read_at`, timestamps. Owned by #7. `User` already uses `Notifiable`.

**announcements** changes (ADM-050 to ADM-053, INS-042):
* `course_id` becomes **nullable**.
* Add `audience` string(32): `platform`, `cohort`, `course`.
* Add `cohort_id` (null FK), `status` (`draft`, `published`, `archived`), `publish_at`, `expires_at`.
* Add an `Announcement` model.
* Backfill existing rows: `audience = course`, `status = published`, `publish_at = created_at`.

**announcement_reads**: `announcement_id`, `user_id`, `read_at`. The primary key is the pair (ADM-052, unread items).

**messages** is unchanged. It is not an SRS feature, so it stays as it is until the team decides whether to keep it.

---

## 9. Audit log (ADM-016, ADM-061, ADM-062, NFR-012)

Extend the existing `security_audit_logs` table rather than adding a second log, so that one table answers "who did what":

* add `target_type` string(64) null and `target_id` string(64) null, holding the id as a string so both UUIDs and integers fit; index `(target_type, target_id)`;
* add `reason` text null;
* keep `before` and `after` values inside `context` under the keys `before` and `after`.

The table keeps its "no foreign keys" rule. On MySQL, a trigger or a database user without UPDATE and DELETE rights on this table would make it append-only at the database level too. That is **optional**, owned by #9 and #12.

---

## 10. Feature areas mapped to tables

Each SRS feature area (sections 3 to 7) mapped to the tables that serve it. **New** marks a table this design adds; **ext** marks an existing table this design extends.

| Feature area | SRS refs | Tables and key relationships |
|---|---|---|
| Authentication and sessions | AUTH-001..003, AUTH-007 | `users`, `password_reset_tokens`, `sessions`, `personal_access_tokens`, `admin_invitations` |
| Portal routing and permissions | SYS-001..006, AUTH-004, ADM-060, ADM-063 | `users.role` (primary portal); `roles` **new**, `permissions` **new**, `permission_role` **new**, `role_user` **new** |
| Account lifecycle (deactivate, suspend, close) | AUTH-005, ADM-013, ADM-039, SYS-007 | `users.status`; `account_restrictions` **new** (type `deactivation`, `security_suspension`, `voluntary_closure`) |
| Admin dashboard and user list | ADM-001..016 | `users`, `role_user`, `enrollments`, `payments`, `student_installments`, `account_restrictions`, `security_audit_logs` (read-only aggregates) |
| Account notices | ADM-020..026, STU-054 | `account_notices` **new** → `users` |
| Payment restriction and release | ADM-030..039, STU-055/056, SRS 7.3 | `account_restrictions` **new** → `users`, `enrollments`, `student_installments`; `account_notices` |
| Cohorts | ADM-040/041 | `cohorts` **new** |
| Courses in cohorts | ADM-042/043 | `courses` (ext), `cohort_course` **new** |
| Instructor assignments with periods | ADM-046, INS-003, INS-052 | `course_instructors` **new** → `courses`, `users` |
| Enrolment | ADM-044/045, STU-001..008 | `enrollments` (ext: `cohort_id`, `status`) → `users`, `courses`, `cohorts` |
| Course content | STU-010/011, INS-010..014 | `course_modules` (ext), `course_lessons` (ext), `resources` (ext), `course_sessions` |
| Learning progress | STU-012..014, INS-041 | `lesson_progress` **new** → `enrollments`, `course_lessons` |
| Assignments and submissions | STU-020+, INS-020..023, INS-026 | `assignments` (ext), `submissions` (ext), `submission_files` |
| Grading and feedback | INS-024/025, STU-040/041 | `grades` (ext), `grade_revisions` **new** |
| Quizzes | STU-030..036, INS-030..037 | `quizzes` **new**, `quiz_questions` **new**, `quiz_question_options` **new**, `quiz_attempts` **new**, `quiz_attempt_answers` **new** |
| Installment plans and periods | PAY-001..009 | `installment_plans` **new**, `installment_plan_items` **new** (one row per period) |
| Student schedules | PAY-010, STU-051 | `student_installments` **new** → `enrollments`, `installment_plans` |
| Payment transactions | PAY-011..015, SRS 8.3 | `payments` (ext: `enrollment_id`, `verified_at`, `recorded_by`), `payment_allocations` **new**, `enrollment_intents` |
| Ledger and statements | PAY-016, PAY-022, SRS 7.4 | `ledger_entries` **new** |
| Payment monitoring and reports | PAY-020..024, ADM-002 | `payments`, `student_installments`, `ledger_entries`, `enrollments`, `cohort_course` |
| Announcements | ADM-050..053, INS-042, STU-043 | `announcements` (ext: `audience`, `cohort_id`), `announcement_reads` **new** |
| Notifications | STU-042, INS-043, #49, #60, #76 | `notifications` **new** (Laravel standard) |
| Audit trail | AUTH-006, ADM-016, ADM-061/062, NFR-012 | `security_audit_logs` (ext: `target_type`, `target_id`, `reason`) |
| Platform settings | n/a | `settings` |
| Outside the SRS (kept, unchanged) | SRS 14 | `messages`, `certificates`, `course_sessions` |

---

## 11. Every foreign key and its deletion rule

This is the complete list for the target schema. **Change** marks a rule that differs from today's database. Rules marked "#20" are already in `migrations-proposed/restrict_historical_record_deletes.php`.

**Existing tables**

| Table.column | References | On delete | Change |
|---|---|---|---|
| admin_invitations.user_id | users | cascade | no (an invitation means nothing without its account) |
| admin_invitations.invited_by | users | set null | no |
| courses.instructor_id | users | restrict | no |
| course_modules.course_id | courses | cascade | no (content) |
| course_lessons.module_id | course_modules | cascade | no (content) |
| course_sessions.course_id | courses | cascade | no (content) |
| course_sessions.module_id | course_modules | set null | no |
| resources.course_id | courses | cascade | no (content) |
| resources.lesson_id | course_lessons | cascade | new column |
| enrollments.student_id | users | restrict | yes (#20) |
| enrollments.course_id | courses | restrict | yes (#20) |
| enrollments.payment_id | payments | restrict | yes (#20); column deprecated |
| enrollments.cohort_id | cohorts | restrict | new column |
| enrollment_intents.user_id | users | cascade | no (temporary checkout state) |
| enrollment_intents.course_id | courses | set null | **yes: FK added** (none today) |
| enrollment_intents.payment_id | payments | set null | **yes: FK added** (none today) |
| payments.student_id | users | restrict | yes (#20) |
| payments.course_id | courses | restrict | yes (#20) |
| payments.enrollment_id | enrollments | restrict | new column |
| payments.recorded_by | users | set null | new column |
| assignments.course_id | courses | restrict | **yes** (today `set null`; not in the #20 file, so #19 adds it) |
| assignments.created_by | users | restrict | yes (#20) |
| submissions.assignment_id | assignments | restrict | yes (#20) |
| submissions.user_id | users | restrict | yes (#20) |
| submission_files.submission_id | submissions | restrict | yes (#20) |
| grades.submission_id | submissions | restrict | yes (#20) |
| grades.graded_by | users | restrict | yes (#20) |
| certificates.student_id | users | restrict | yes (#20) |
| certificates.course_id | courses | restrict | yes (#20) |
| announcements.course_id | courses | restrict | yes (#20); column becomes nullable |
| announcements.author_id | users | restrict | yes (#20) |
| announcements.cohort_id | cohorts | restrict | new column |
| messages.sender_id | users | restrict | yes (#20) |
| messages.recipient_id | users | restrict | yes (#20) |
| messages.course_id | courses | set null | yes (#20) |

**New tables**

| Table.column | References | On delete |
|---|---|---|
| role_user.role_id / user_id | roles / users | cascade / cascade |
| role_user.granted_by | users | set null |
| permission_role.permission_id / role_id | permissions / roles | cascade / cascade |
| cohort_course.cohort_id / course_id | cohorts / courses | cascade / cascade |
| course_instructors.course_id / instructor_id | courses / users | restrict / restrict |
| course_instructors.assigned_by | users | set null |
| lesson_progress.enrollment_id / lesson_id | enrollments / course_lessons | restrict / restrict |
| grade_revisions.grade_id | grades | restrict |
| grade_revisions.graded_by | users | set null |
| quizzes.course_id / created_by | courses / users | restrict / restrict |
| quiz_questions.quiz_id | quizzes | cascade |
| quiz_question_options.question_id | quiz_questions | cascade |
| quiz_attempts.quiz_id / student_id / enrollment_id | quizzes / users / enrollments | restrict / restrict / restrict |
| quiz_attempts.graded_by | users | set null |
| quiz_attempt_answers.attempt_id | quiz_attempts | cascade |
| quiz_attempt_answers.question_id / option_id | quiz_questions / quiz_question_options | restrict / restrict |
| quiz_attempt_answers.graded_by | users | set null |
| installment_plans.cohort_id / course_id | cohorts / courses | restrict / restrict |
| installment_plans.created_by / approved_by | users | set null / set null |
| installment_plan_items.plan_id | installment_plans | cascade |
| student_installments.enrollment_id / plan_id | enrollments / installment_plans | restrict / restrict |
| student_installments.superseded_by | student_installments | restrict |
| student_installments.issued_by | users | set null |
| payment_allocations.payment_id / student_installment_id | payments / student_installments | restrict / restrict |
| ledger_entries.enrollment_id / student_id | enrollments / users | restrict / restrict |
| ledger_entries.payment_id / student_installment_id / reverses_entry_id | payments / student_installments / ledger_entries | restrict / restrict / restrict |
| ledger_entries.created_by | users | set null |
| account_notices.user_id | users | restrict |
| account_notices.created_by / resolved_by | users | set null / set null |
| account_restrictions.user_id / enrollment_id / student_installment_id | users / enrollments / student_installments | restrict / restrict / restrict |
| account_restrictions.applied_by / released_by | users | set null / set null |
| announcement_reads.announcement_id / user_id | announcements / users | cascade / cascade |

**Deliberately without foreign keys:** `security_audit_logs` (history must outlive the rows it describes), `notifications.notifiable` and `personal_access_tokens.tokenable` (polymorphic), `account_notices.related_type/related_id` (polymorphic), `sessions.user_id` (framework).

---

## 12. Index decisions and the queries they serve

Only indexes with a named query are created. "Existing" means the index is already in the database.

**Enrolment lookups**

| Index | Query it serves | Status |
|---|---|---|
| enrollments `unique(student_id, course_id)` | Access check on every content request: *is this student enrolled in this course?* `WHERE student_id = ? AND course_id = ?` | existing |
| enrollments `(student_id, status)` | Student dashboard (STU-001): *my active courses* `WHERE student_id = ? AND status = 'active'` | new |
| enrollments `(course_id, status)` | Course roster (INS-040, ADM-044): `WHERE course_id = ? AND status = ?` | new; replaces `(course_id, student_id, payment_status)` in the #10 clean-up |
| enrollments `(cohort_id, status)` | Cohort enrolment counts and lists (ADM-001, ADM-040) | new |
| course_instructors `(instructor_id, ends_on)` | Instructor dashboard (INS-002/003): *my current courses* | new |
| course_instructors `(course_id, ends_on)` | Authorisation check: *is this instructor assigned to this course now?* | new |
| lesson_progress `unique(enrollment_id, lesson_id)` | Mark complete (upsert) and progress count per course | new |
| lesson_progress `(enrollment_id, last_accessed_at)` | Resume the last lesson (STU-014) | new |

**Payment status**

| Index | Query it serves | Status |
|---|---|---|
| payments `unique(reference)` | Webhook and callback idempotency (PAY-015): `WHERE reference = ?` | existing |
| payments `(student_id, course_id, status)` | *Has this student paid for this course?* | existing |
| payments `(status, created_at)` | Admin report by status and date range (PAY-021, PAY-024) | new |
| payments `(enrollment_id, status)` | Student payment history per enrolment (STU-053) | new |
| student_installments `(status, grace_ends_on)` | Nightly overdue job (#46): `WHERE status IN ('due','upcoming') AND grace_ends_on < today` | new |
| student_installments `(status, due_on)` | Upcoming-installment reminders (#49) and the "upcoming" filter (PAY-020) | new |
| student_installments `(enrollment_id, sequence)` | Schedule display and *next due installment* (STU-051) | new |
| ledger_entries `(enrollment_id, occurred_at)` | Statement and balance (PAY-016, PAY-022) | new |
| account_restrictions `(user_id, status)` | Restriction check on every student request (ADM-034) | new |
| account_restrictions `(type, status)` | Admin "restricted" filter (PAY-020) | new |
| users `(role, status)` | Admin user list filters (ADM-010/011) | new |

**Submissions by assignment and other assessment queries**

| Index | Query it serves | Status |
|---|---|---|
| submissions `unique(assignment_id, user_id, attempt_no)` | All submissions for an assignment (INS-023) via its leftmost column; a student's attempts; blocks duplicate attempt numbers | replaces `unique(assignment_id, user_id)` |
| submissions `(assignment_id, status)` | Filter submissions by status (INS-026) | new |
| submissions `user_id` | *My submissions* across assignments | existing |
| grades `unique(submission_id)` | Grade for a submission (`hasOne`) | replaces the plain index |
| assignments `(course_id, status, due_at)` | Course assignment list and upcoming deadlines (INS-002, STU-020) | new |
| quizzes `(course_id, status)` | Course quiz list | new |
| quiz_attempts `unique(quiz_id, student_id, attempt_no)` | Attempt-limit check (STU-032) and list of attempts | new |
| quiz_attempts `(student_id, status)` | *My in-progress attempt* (resume after interruption, STU-033) | new |
| quiz_attempt_answers `unique(attempt_id, question_id)` | Save or overwrite an answer | new |

**Notices, communication and audit**

| Index | Query it serves | Status |
|---|---|---|
| account_notices `(user_id, status)` | Active notices on the dashboard (STU-054) and account history (ADM-024) | new |
| announcements `(audience, status, publish_at)` | Announcement feed per audience | new |
| announcement_reads primary key `(announcement_id, user_id)` | Unread check | new |
| notifications `notifiable` morph index + `read_at` | Unread notifications for a user | Laravel default |
| security_audit_logs `(target_type, target_id)` | History of one record (ADM-062) | new |

**Indexes to remove** (they duplicate another index; see #15 §5.4): `enrollments.student_id`, `enrollments.course_id`, `payments.paystack_reference` (plain), `submissions.assignment_id`, `course_modules.course_id`. Removing them is #16's job.

---

## 13. MySQL / MariaDB compatibility

* **String length.** `AppServiceProvider` sets `Schema::defaultStringLength(191)`, so a bare `string()` is 191 characters. **Indexed or unique strings never exceed 191.** Every indexed string in this design is 64 characters or shorter, except `payments.reference`, which uses the 191 default.
* **Composite key size.** Some shared hosts limit an index to 1000 bytes (see the comment in `create_users_table`). In utf8mb4 a character takes up to 4 bytes, and a UUID is `char(36)`, which is 144 bytes. The widest composite index here is `security_audit_logs (target_type 64, target_id 64)`, about 512 bytes. Keep any new composite index under 1000 bytes.
* **No partial or functional indexes.** MySQL does not support `WHERE` clauses on indexes. That is why re-enrolment reuses the same `enrollments` row instead of relying on a "unique among active rows" index.
* **No database `enum` and no CHECK constraints.** Status values live in PHP enums (section 1). Older MariaDB versions ignore CHECK constraints, and the rules in #11 enforce totals and allowed values in the application.
* **JSON.** MariaDB stores `json` as `LONGTEXT` with a validity check. Laravel's `array` cast works the same on both. Do not index JSON columns.
* **Changing columns.** Laravel 11 changes columns natively (`->change()`), with no extra package. A changed column must restate all of its modifiers (nullable, default), or they are dropped.
* **Signed money.** `ledger_entries.amount_minor` is a signed `bigInteger`. Every other `_minor` column is `unsignedBigInteger`.
* **Engine.** InnoDB, which foreign keys require.

---

## 14. Build order and ownership

| Step | Issue | Tables or changes | Touches existing data? |
|---|---|---|---|
| 1 | #16 | Fix the `course_modules`/`courses` order; neutralise the duplicate migrations; remove redundant indexes | No |
| 2 | #20 | `restrict_historical_record_deletes`; backfill-check scripts | Changes delete rules only, **qd-required** |
| 3 | #4 / #10 | `roles`, `permissions`, `permission_role`, `role_user` + seeder | Adds rows only |
| 4 | #17 | `cohorts`, `cohort_course`, `course_instructors`; `enrollments` columns + backfill; `lesson_progress`; content `status` columns | **Yes: backfills enrolments, modules and lessons, qd-required** |
| 5 | #19 | `assignments`, `submissions`, `grades` changes; `grade_revisions`; quiz tables | **Yes: changes a unique key and backfills, qd-required** |
| 6 | #18 | `installment_plans`, `installment_plan_items`, `student_installments`, `payment_allocations`, `ledger_entries`; `payments` changes | **Yes: payments and balances, qd-required** |
| 7 | #18 / #33 | `account_notices`, `account_restrictions`; legacy `access_locked` backfill | **Yes, qd-required** |
| 8 | #7, #40 | `notifications`, `announcements` changes, `announcement_reads` | Backfills announcements, **qd-required** |
| 9 | #9 | `security_audit_logs` columns | No |
| 10 | #11 | Validation rules, form requests and database checks for everything above | No |
| later | #10 clean-up | Drop deprecated columns (decimal money, `access_locked`, `enrollments.payment_id`, `courses.status`, legacy media and duration columns) after the code has moved off them | **Yes, qd-required** |

**qd-required:** any migration that changes or backfills existing student, course or payment rows needs the `qd-required` label under the PR template. It must also be run against a copy of production data before merge (#20).

---

## 15. Decisions this design assumes (SRS 13.2)

These follow the SRS's proposed defaults. Please confirm them or change them before #18 starts.

| Decision | Default used | Where it shows |
|---|---|---|
| Installment plan scope | Per cohort, with per-student (enrolment) exceptions | `installment_plans.scope_type` |
| Due dates | Explicit dates, with optional offsets from enrolment | `installment_plan_items.due_on` / `due_offset_days` |
| Grace period | Per plan | `installment_plans.grace_days` |
| Restriction trigger | Automatic after grace, with admin override | `auto_restrict` |
| Restriction release | **Not decided in the SRS.** The column supports both options | `release_rule`, `release_condition` |
| Partial payments | Off unless enabled per plan | `allow_partial` |
| Offline payments | Allowed, with `recorded_by` and a reference | `payments.recorded_by` |
| Instructor permissions | Per assignment, through `capabilities` | `course_instructors.capabilities` |
| Quiz question types | Multiple choice, true/false, short answer, essay | `quiz_questions.type` |
| Notifications | In-app only | `notifications` |

---

## 16. Maintaining this document

This file is the source of truth for the schema. The *Database Schema* section of `docs/ARCHITECTURE.md` should link here rather than repeat it. Any PR that adds or changes a migration also updates the relevant section here and the ER diagram. #111 turns it into the final entity documentation.

---

## 17. Review and sign-off

Migration up/down testing on a clean database and on existing data belongs to #20.

- [ ] Quality & Debt Lead: ______________ Date: ________
- [ ] Modernization Leads: ______________ Date: ________
