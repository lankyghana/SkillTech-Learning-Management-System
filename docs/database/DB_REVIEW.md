# Database Structure Review and Gap Report

**Issue:** #15 [DATABASE] Review the existing database structure and report gaps (DATA-01)
**Owner:** Dadzie15 (Member 7, Database)
**Date:** 30 November 2026
**Status:** Draft. The gap list (section 6) needs agreement from the Modernization Leads.
**Feeds:** #10 (design and maintain the schema), #16 (migration management and duplicates), #20 (migration safety), #17, #18, #19, #11 and the docs issue #111.

---

## 1. Summary

The schema already covers the original product well: users, courses with modules and lessons, single-payment enrolment through Paystack, assignments with submissions and grades, and the newer security audit log and admin invitations.

It does **not** yet hold most of the records the SRS (section 10) needs for this development period. Nine SRS entities have no table at all:

* cohorts
* roles and permissions
* instructor course assignments
* installment plans
* student installments
* quizzes, questions and attempts
* account notices
* account restrictions
* in-app notifications

Several other entities are only partly covered.

The main structural risks are listed below.

1. **Cascading deletes destroy history.** Deleting a user or a course silently deletes their enrolments, payments, submissions and grades. Deleting an instructor also deletes the grades they gave and the assignments they created. This conflicts with SRS NFR-006, ADM-035 and ADM-047. A fix is already drafted in `database/migrations-proposed/` and is waiting for Member 7's approval (see 5.6).
2. **Fresh installs on MySQL most likely fail.** The 2025 `create_course_modules_table` migration runs before `create_courses_table`. Both files carry the same timestamp, and Laravel sorts them by name. The modules table declares a foreign key to `courses` before that table exists (see 5.1).
3. **Money is stored twice.** Prices and amounts are kept both as decimals (`price`, `amount`) and as minor units (`price_minor`, `amount_minor`). The enrolment balance columns exist only as decimals, so there are two sources of truth for every amount.
4. **One enrolment links to one payment, and the plan stops at a single deadline.** `enrollments.payment_id` and `enrollments.payment_deadline` cannot represent an installment schedule.
5. **Account status is one free-text column.** `users.status` cannot tell payment restriction, deactivation and security suspension apart (ADM-039). No restriction record holds the reason, the actor or the dates.

### Counts

| Item | Issue text | Found in the current clone |
|---|---|---|
| Migrations in `database/migrations` | 36 | **38** (the 36 originals plus `create_admin_invitations_table` and `create_security_audit_logs_table`, dated 28 Nov 2026) |
| Proposed migrations (`database/migrations-proposed`, not run) | n/a | 1 (`restrict_historical_record_deletes`) |
| Eloquent models (`app/Models`) | 13 | **16** |
| Tables after all migrations | n/a | **27** (19 application tables and 8 Laravel framework tables) |
| Factories | n/a | 1 (`UserFactory` only) |

**Sources:** `backend/database/**` and `backend/app/Models/*.php` from Samuel's local clone (uploaded 30 Nov 2026), and the *SkillTech Cohort Platform SRS v1.0* (24 Nov 2026). Controllers, services and git history were **not** part of this review. Wherever a finding depends on them, the text says so.

---

## 2. Entity relationship overview

The diagram shows the application tables only. "cascade" marks a foreign key that deletes the child rows when the parent is deleted.

```mermaid
erDiagram
    users ||--o{ courses : "instructor_id (restrict)"
    users ||--o{ enrollments : "student_id (cascade)"
    users ||--o{ payments : "student_id (cascade)"
    users ||--o{ enrollment_intents : "user_id (cascade)"
    users ||--o{ assignments : "created_by (cascade)"
    users ||--o{ submissions : "user_id (cascade)"
    users ||--o{ grades : "graded_by (cascade)"
    users ||--o{ certificates : "student_id (cascade)"
    users ||--o{ announcements : "author_id (cascade)"
    users ||--o{ messages : "sender_id / recipient_id (cascade)"
    users ||--o{ admin_invitations : "user_id (cascade), invited_by (set null)"
    courses ||--o{ course_modules : "cascade"
    course_modules ||--o{ course_lessons : "cascade"
    courses ||--o{ course_sessions : "cascade"
    course_modules ||--o{ course_sessions : "module_id (set null)"
    courses ||--o{ resources : "cascade"
    courses ||--o{ enrollments : "cascade"
    courses ||--o{ payments : "cascade"
    payments |o--o{ enrollments : "payment_id (set null)"
    courses ||--o{ assignments : "course_id (set null)"
    assignments ||--o{ submissions : "cascade"
    submissions ||--o{ submission_files : "cascade"
    submissions ||--o{ grades : "cascade"
    courses ||--o{ certificates : "cascade"
    courses ||--o{ announcements : "cascade"
    courses ||--o{ messages : "course_id (cascade)"
```

The following tables have **no foreign keys**:

* `enrollment_intents.course_id` and `enrollment_intents.payment_id` (unenforced)
* `security_audit_logs` (deliberately: history must outlive the accounts it describes)
* `settings`
* `sessions.user_id`

**Key types are mixed.** `users`, `settings`, `admin_invitations` and `security_audit_logs` use auto-increment `bigint` ids. Every other application table uses a UUID string.

---

## 3. Table catalogue

The columns below are the final shape after every migration has run. "Added by" names the later migration that added a column.

### 3.1 Identity and access

**users** (model `User`)

| Column | Type | Notes |
|---|---|---|
| id | bigint PK | |
| name | string | |
| email | string, unique | |
| email_verified_at | timestamp, null | |
| password | string | hashed cast |
| remember_token | string, null | |
| full_name | string, null | added by `040217_add_custom_fields` |
| avatar_url | string, null | same |
| role | enum(`student`,`admin`,`instructor`), default `student` | same; **single role per user** |
| phone | string, null | same |
| bio | text, null | same |
| status | string(20), default `active` | added by `2026_01_02_000001`; free text |
| has_active_enrollment | boolean, default false | same; denormalised flag, backfilled from paid enrolments |
| created_at, updated_at | timestamps | |

The model defines **no relationships** (no `enrollments()`, `payments()` or `courses()`). Its helpers are `isAdmin()`, `isInstructor()` and `isStudent()`. `isAccountRestricted()` treats any status other than `''`, `pending` or `active` as restricted.

**admin_invitations** (model `AdminInvitation`): `id`, `user_id` (FK users, cascade), `email(191)`, `token_hash(64)` unique, `invited_by` (FK users, set null), `expires_at`, `accepted_at`, `revoked_at` (datetime), timestamps. Only the token hash is stored.

**security_audit_logs** (model `SecurityAuditLog`): `id`, `event(64)` idx, `actor_id` idx, `actor_email`, `subject_id` idx, `subject_email`, `source(16)`, `ip_address(45)`, `context` json, `created_at` idx. There is no `updated_at`. The model refuses updates and deletes, so the table is append-only at the application level but not at the database level.

**Laravel framework tables:** `password_reset_tokens` (email(191) PK), `sessions`, `personal_access_tokens` (Sanctum), `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`.

### 3.2 Courses and content

**courses** (model `Course`)

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| title | string | |
| slug | string, unique, null | added `2026_01_14`; model fills it from the title on create |
| description | text, **not null** | |
| short_description | text, null | |
| instructor_id | FK users, **restrict** | single instructor, idx |
| price | decimal(10,2), default 0 | legacy money |
| price_minor | unsigned bigint, null, idx | added `2026_01_03_120000`, backfilled `ROUND(price*100)` |
| currency | char(3), null | |
| duration_weeks | int, default 0 | legacy |
| duration_value / duration_unit | uint / string(16), null | added `2026_01_03_120000` |
| thumbnail_url / banner_url | string, null | legacy |
| thumbnail_path / banner_path | string, null | added `2026_01_03_120000`; the model prefers these |
| status | enum(`draft`,`published`,`archived`), idx | |
| published | boolean, default false, idx | added `2026_01_03_120000`, backfilled from `status`; the `published()` scope uses this column |
| enrollment_count | int, default 0 | denormalised counter |
| max_students | int, null | |
| start_date | datetime, **not null**, idx | |
| end_date | datetime, null | |

The model's relationships are `instructor()`, `modules()` (ordered) and `enrollments()`.

**course_modules** (model `CourseModule`): `id` uuid, `course_id` (FK courses, cascade), `title`, `description`, `order_index` int, timestamps. Indexes: `course_id` and `(course_id, order_index)`. Relationships: `course()`, `lessons()`.

**course_lessons** (model `CourseLesson`): `id` uuid, `module_id` (FK course_modules, cascade), `title`, `description`, `content` longText, `order_index`, `topics` json, `learning_outcomes` json, timestamps. Index: `(module_id, order_index)`.

**course_sessions** (model `CourseSession`, which only has `course()`): `id` uuid, `course_id` (cascade), `module_id` (set null), `title`, `description`, `meeting_link`, `scheduled_at`, `duration_minutes`, `status` enum(`scheduled`,`live`,`completed`,`cancelled`), `recording_url`, timestamps.

**resources** (**no model**): `id` uuid, `course_id` (cascade), `title`, `description`, `type` enum(`file`,`link`,`video`), `url`, `storage_path`, timestamps.

### 3.3 Enrolment and payments

**enrollments** (model `Enrollment`, **no relationships, no `HasUuids`**)

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | the caller must supply it (`id` is fillable) |
| student_id | FK users, **cascade** | |
| course_id | FK courses, **cascade** | |
| payment_id | uuid FK payments, set null | added `2026_01_02_000003`; **one payment per enrolment** |
| total_price | decimal(10,2) | added `2026_01_06_000001`, backfilled from `courses.price` |
| enrolled_at | timestamp, default now | |
| payment_status | enum(`pending`,`paid`,`failed`) | there is **no enrolment status** (active, withdrawn, completed) |
| amount_paid | decimal(10,2) | |
| balance_due | decimal(10,2) | added `2026_01_06_000001` |
| payment_deadline | datetime, null | same; backfilled from `courses.start_date`; **a single deadline only** |
| access_locked | boolean | same; an enrolment-level learning lock with no reason, actor or date |
| last_balance_reminder_sent_at | timestamp, null | same; not in the model's `$fillable` |
| confirmation_sent_at | timestamp, null | added `2026_01_02_000003`; not in `$fillable` |

The table has a unique key on `(student_id, course_id)` and six further indexes (see 5.4).

**payments** (model `Payment`: **no `$fillable`, no relationships, no `HasUuids`**)

| Column | Type | Notes |
|---|---|---|
| id | uuid PK | |
| student_id / course_id | FKs, **cascade** | no `enrollment_id` and no installment link |
| amount | decimal(10,2) | cast to **float** in the model |
| amount_minor | unsigned bigint, null, idx | added `2026_01_03_120010` |
| currency | char(3), null | |
| status | enum(`pending`,`successful`,`failed`) | no `reversed` or `refunded` value (PAY-012) |
| payment_method | string, default `paystack` | |
| reference | string, unique, null | added `2026_01_02_000002`; gateway-neutral |
| gateway | string(30), null | same |
| payment_url | string, null | same; hidden in the model |
| payment_type | string(32), null, idx | added `2026_01_06_000002`; allowed values are not constrained |
| verify_token_hash / verify_token_used_at | string(64) / timestamp | added `2026_01_07` |
| paystack_reference | string, unique, **not null** | a non-Paystack payment must still fill it |
| paystack_response | json, null | hidden |

Indexes: `student_id`, `course_id`, `paystack_reference` (duplicates the unique key) and `(student_id, course_id, status)`.

**enrollment_intents** (model `EnrollmentIntent`): `id` uuid, `user_id` (FK, cascade), `state(32)`, `course_id` uuid (**no FK**), `payment_id` uuid (**no FK**), `reference`, timestamps. This records a checkout in progress.

**settings** (model `Setting`): a key/value store. Migration `2026_01_06_120000` writes `enrollment_fee = 50`.

### 3.4 Assessment and communication

**assignments** (model `Assignment`): `id` uuid, `course_id` (null, FK set null), `title`, `instructions`, `attachment_url`, `due_at`, `created_by` (FK users, **cascade**), timestamps.

**submissions** (model `Submission`): `id` uuid, `assignment_id` (cascade), `user_id` (cascade), `body`, `file_url` (legacy, not in `$fillable`), `submitted_at`, timestamps. The unique key on `(assignment_id, user_id)` allows **one submission per student**, so resubmission history cannot be kept.

**submission_files** (model `SubmissionFile`): `id` uuid, `submission_id` (cascade), `storage_path` (hidden), `original_name`, `mime_type`, `file_size`, timestamps.

**grades** (model `Grade`): `id` uuid, `submission_id` (cascade, index **not unique**, although the model uses `hasOne`), `score` and `max_score` decimal(5,2), `feedback`, `graded_by` (FK users, **cascade**), timestamps. There is no release flag and no history.

**certificates** (model `Certificate`): `id` uuid, `student_id`, `course_id` (both cascade), `certificate_url`, `issued_at`, timestamps. Nothing stops two certificates for the same student and course.

**announcements** (**no model**): `id` uuid, `course_id` (**required**, cascade), `title`, `content`, `author_id` (cascade), timestamps.

**messages** (**no model**): `id` uuid, `sender_id`, `recipient_id` (null), `course_id` (null), all cascade, plus `subject`, `content`, `read` boolean and timestamps. `READ` is a reserved word in MySQL, so raw SQL must quote this column.

---

## 4. SRS feature coverage

The table follows SRS section 10 (core data requirements) and the feature areas in sections 3 to 7.

* **S** means supported.
* **P** means partially supported.
* **U** means unsupported: no schema exists for it.

| # | SRS entity or feature area | SRS refs | Status | Supporting tables | What is missing |
|---|---|---|---|---|---|
| 1 | User identity and profile | AUTH-001..003, STU-044, INS-050 | **S** | users, password_reset_tokens, sessions, personal_access_tokens | none for this review |
| 2 | Roles and portal routing | SYS-001..006, AUTH-004 | **P** | `users.role` enum | Only one role per user (SYS-004); changing the enum needs a table rebuild on SQLite |
| 3 | Granular permissions | ADM-060, ADM-063, INS-044 | **U** | none | roles, permissions and pivot tables |
| 4 | Account status: deactivate, suspend, close | AUTH-005, ADM-013, SYS-007, ADM-039 | **P** | `users.status` string(20) | Allowed values are not defined; no reason or actor; no separation of status types |
| 5 | Audit log | AUTH-006, ADM-016, ADM-061/062, NFR-012 | **P** | security_audit_logs | No explicit `reason` or before/after fields (only free JSON `context`); append-only is enforced in the model only; only security events are logged so far |
| 6 | Cohorts | ADM-040..043, STU-007 | **U** | none | `cohorts` table and course and student links |
| 7 | Courses | ADM-042 | **S/P** | courses | No cohort link; duplicate `status`/`published` and legacy media and duration columns |
| 8 | Instructor course assignment with period | ADM-046, INS-003, INS-052 | **P** | `courses.instructor_id` | Only one instructor per course; no assignment period or capabilities; no history |
| 9 | Enrolment | ADM-044/045, STU-001..008 | **P** | enrollments | No enrolment status or cohort link; the unique key blocks any re-enrolment rule; the model has no relationships (see #52) |
| 10 | Modules, lessons, resources | STU-010/011, INS-010..014 | **P** | course_modules, course_lessons, resources | No publication status on modules or lessons (INS-012, STU-015); resources link only to a course, with no order and no model; no content history (INS-014) |
| 11 | Learning progress | STU-012..014, INS-041 | **U** | none | lesson completion and last-accessed records |
| 12 | Assignments | INS-020..022, STU-020+ | **P** | assignments | No max marks, issue date, status (draft, published, closed, archived), submission type or resubmission policy |
| 13 | Submissions | INS-023, INS-026 | **P** | submissions, submission_files | No submission status; one row per student; two file mechanisms (`file_url` and `submission_files`) |
| 14 | Grades and feedback | INS-024/025, STU-040/041 | **P** | grades | No release state, no grading history (INS-025), not unique per submission |
| 15 | Quizzes, questions, attempts | STU-030..036, INS-030..037 | **U** | none | quizzes, questions, options, attempts and responses tables |
| 16 | Installment plans | PAY-001..009 | **U** | none (the `enrollment_fee` setting is global) | the plan table, with scope, total, currency, grace period, auto-restrict flag and status |
| 17 | Student installments | PAY-010, STU-051 | **U** | stand-in: `enrollments.balance_due`, `enrollments.payment_deadline` | one row per installment, with sequence, amount, due date, amount paid and status |
| 18 | Payment transactions | PAY-012..015, 8.3 | **P** | payments, enrollment_intents | No reversed or refunded state; no verified-at time or offline "recorded by"; no link to an installment or enrolment; `paystack_reference` is required |
| 19 | Ledger, adjustments, statements | PAY-016, PAY-022, 7.4 | **U** | none | ledger entries (charge, payment, adjustment, refund) |
| 20 | Payment reports | PAY-020/021/024 | **P** | payments, enrollments | Data exists for single payments; the cohort dimension and overdue status need #6 and #17 |
| 21 | Account notices | ADM-020..026, STU-054 | **U** | none | `account_notices` table |
| 22 | Account restrictions (learning lock) | ADM-030..039, STU-055/056 | **P** | `enrollments.access_locked`, `users.status` | No restriction record with type, reason, start and end, actor or release condition |
| 23 | Notifications | STU-042, INS-043 | **U** | none (User is `Notifiable`, but there is no `notifications` table) | Laravel `notifications` table or a custom one |
| 24 | Announcements | ADM-050..053, INS-042 | **P** | announcements | Course only, because `course_id` is required; no platform-wide or cohort audience, publish date, expiry or read tracking; no model |

**Tables with no SRS requirement behind them:**

* `messages`: direct messaging is not in the SRS.
* `course_sessions`: live sessions; live video is out of scope (SRS section 14).
* `certificates`: out of scope unless separately approved (SRS section 14).
* `admin_invitations`: supports AUTH-005 and ADM-013 indirectly.

---

## 5. Anomalies

### 5.1 Duplicate migration: `create_course_modules_table`

| | `2025_11_21_040218_create_course_modules_table.php` | `2026_01_03_120020_create_course_modules_table.php` |
|---|---|---|
| What it does | Creates the table: `order_index` **int**; FK to courses; index on `course_id` | If the table is missing, creates it (`order_index` **unsigned int**, composite index only). If the table exists, only adds the index `course_modules_course_order_index (course_id, order_index)` |
| `down()` | Drops the table | Drops only the composite index, even when this migration created the table |

**What happens in practice.** Both files run on every install. The 2025 file always creates the table first, so the 2026 file only ever adds the composite index. Its "create" branch is dead code, and its column definition (`unsignedInteger`) never applies. The comment in it ("Safety: older workspaces already have this table") suggests the two files were written on different branches and merged together.

**Ordering defect (likely MySQL blocker).** The 2025 file has the **same timestamp** (`2025_11_21_040218`) as `create_courses_table`. Laravel runs migrations in filename order, and `create_course_modules…` sorts before `create_courses…` because `_` comes before `s`. So `course_modules` is created with a foreign key to `courses` before `courses` exists. SQLite accepts this. MySQL and MariaDB reject it, so `php artisan migrate:fresh` on an empty MySQL database is expected to stop at this file. Databases that already exist are unaffected. **To confirm in #16:** run a fresh migrate against MySQL.

**Side effect:** the plain `course_id` index is now redundant, because the composite index covers it.

**Hand-off to #16:** keep both files (existing databases have recorded them in the `migrations` table). Fix the order by renaming the 2025 modules file to a later timestamp within the same day. Make the 2026 file a pure "add index if missing" migration. The exact approach is #16's decision.

### 5.2 Duplicate migration: `add_custom_fields_to_users_table`

| | `2025_11_21_040211_…` | `2025_11_21_040217_…` |
|---|---|---|
| `up()` / `down()` | **Empty** (`// ` placeholder from `make:migration`) | Adds `full_name`, `avatar_url`, `role`, `phone`, `bio`; `down()` drops them |

**What happens in practice.** The first file is an untouched scaffold. It was generated, abandoned and then generated again six seconds later. It is a harmless no-op, but it is recorded as "ran" in every existing database. If it is deleted, existing environments will show it as a missing migration, so #16 should decide between keeping it with a comment and deleting it with a documented clean-up of the `migrations` table.

### 5.3 Signs of migrations edited in place

Git history was not in the upload, so these findings are **inferred** and need confirming with the command in Appendix A.

* Seven 2026 migrations wrap each column in `Schema::hasColumn` or `hasTable` guards: `2026_01_03_120000`, `120010`, `120020`, `2026_01_06_000001`, `000002`, `2026_01_07` and `2026_01_14`. This is defensive code for databases whose columns were already added some other way. It means environments have drifted from the migration files, typically because a migration was edited after it ran somewhere.
* `create_users_table` shortens `password_reset_tokens.email` to 191 characters, with a comment about shared-host index limits. Laravel's stock file uses 255, so this file was edited after generation. If it had already run on any server, that server's table differs.
* The duplicate timestamp in 5.1 and the abandoned stub in 5.2 are typical of hand-renamed or regenerated files.
* `2026_01_06_120000_set_default_enrollment_fee_to_50` changes **data**, not schema, and does it through the `Setting` model. Future model changes can break this old migration. It also resets the fee to 50 on every fresh install.

### 5.4 Indexes

**Missing, for queries the SRS needs:**

| Table | Suggested index | Why |
|---|---|---|
| users | `role`, `status` | admin user list filters (ADM-010/011, PAY-020) |
| enrollments | `payment_status`, `access_locked` alone or with `course_id` | restricted and overdue filters |
| payments | `status`, `created_at` | reports by status and date range (PAY-021) |
| grades | **unique** `submission_id` (or keep it non-unique and add history) | the model assumes one grade per submission |
| certificates | unique `(student_id, course_id)` | prevents duplicates |
| announcements | `author_id`; `created_at` | author lookup, newest first |
| messages | `course_id`; `(recipient_id, read)` | unread counts |
| assignments | `due_at` | upcoming deadline lists (INS-002) |
| course_sessions | `module_id` | FK lookup on non-MySQL drivers |
| admin_invitations | `email` | lookup by address |

On MySQL InnoDB every foreign key gets an index automatically. On SQLite, which the tests use, and on PostgreSQL it does not.

**Redundant indexes (each costs write time and buys nothing):**

* `enrollments.student_id`: covered by `unique(student_id, course_id)`.
* `enrollments.course_id`: covered by `(course_id, student_id, payment_status)`.
* `payments.paystack_reference`: a duplicate of its own unique index.
* `submissions.assignment_id`: covered by `unique(assignment_id, user_id)`.
* `course_modules.course_id`: covered by `(course_id, order_index)`.

### 5.5 Tables without a model, and models without relationships

* **No Eloquent model:** `resources`, `announcements`, `messages`. Whether controllers use them through `DB::table()` was not checked, because controllers were not uploaded. If they are unused, they are candidates for #10 either to adopt (announcements and resources are SRS features) or to retire (messages).
* **Barely used models:** `CourseSession` (one relationship, no fillable fields) and `Certificate` (nothing refers to it).
* **Models missing relationships:** `User` has none. `Enrollment`, `Payment` and `EnrollmentIntent` have none. `Course` lacks `assignments()`, `resources()`, `sessions()`, `payments()` and `announcements()`. `CourseModule` lacks `sessions()`. Missing `User::enrollments()` and `Enrollment::course()` relationships are a likely contributor to the "students cannot see their enrolled courses" bug (#52). That needs checking in the controller.
* **Mass-assignment gaps:** `Payment` has no `$fillable`, so `Payment::create([...])` silently drops every field. `Enrollment` omits `payment_id`, `confirmation_sent_at` and `last_balance_reminder_sent_at`.
* **UUID handling:** `Enrollment` and `Payment` have UUID keys but no `HasUuids`, so the calling code must set `id` itself.
* **Factories:** eight models declare `HasFactory`, but only `UserFactory` exists. Calling `Course::factory()` in a test fails.

### 5.6 Delete rules (data-loss risk, relevant to #20)

Every child row of `users` and `courses` cascades, except `courses.instructor_id`, which is `restrict`, and `assignments.course_id`, which is `set null`. A single `DELETE FROM users WHERE id = …` therefore removes:

* that student's enrolments, payments, submissions, files, grades and certificates;
* if the user is an instructor, every assignment they created, all students' submissions to those assignments, and every grade they gave.

Deleting a course removes its payments.

`database/migrations-proposed/2026_11_28_000001_restrict_historical_record_deletes.php` changes 18 delete rules: 17 become `restrict`, and `messages.course_id` becomes `set null`. The migration checks for orphan rows first and changes no data. Its header says it should be moved into `database/migrations` **after Member 7 approves**, and that decision belongs to this workstream. **Recommendation:** review it under #20 and approve it there, after a test run on a copy of production data.

### 5.7 Duplicated or legacy columns (two sources of truth)

| Concept | Columns | Which one the code appears to use |
|---|---|---|
| Course price | `courses.price` (decimal), `courses.price_minor` | both are fillable; backfilled once |
| Payment amount | `payments.amount` (float cast), `payments.amount_minor` | both |
| Enrolment money | `total_price`, `amount_paid`, `balance_due` (decimal only) | no minor-unit equivalent |
| Course visibility | `courses.status` enum, `courses.published` bool | the `published()` scope uses `published` |
| Course media | `thumbnail_url`/`banner_url`, `thumbnail_path`/`banner_path` | path first, URL as fallback |
| Course length | `duration_weeks`, `duration_value` + `duration_unit` | unclear |
| Payment reference | `paystack_reference` (required), `reference` | both unique |
| Payment provider | `payment_method` (default `paystack`), `gateway` | unclear |
| Submission file | `submissions.file_url`, `submission_files` rows | the model only exposes `submission_files` |
| Assignment file | `assignments.attachment_url` | there is no `assignment_files` table |

Two further points:

* `users.has_active_enrollment` and `courses.enrollment_count` are denormalised copies of enrolment data. Nothing in the schema keeps them in sync.
* `enrollments.total_price` was backfilled from the course price, while the separate `enrollment_fee` setting holds a platform-wide fee of 50. The relationship between the two should be documented.

---

## 6. Gap list for #10 and #16

Items are ordered by the issue that will own them. **Items marked ★ need a decision from SRS section 13.2 before the schema is fixed.**

**#16 Migration management**

1. Fix the `course_modules`/`courses` ordering (5.1) and verify `migrate:fresh` on MySQL and SQLite.
2. Neutralise or document the two duplicate migrations (5.1, 5.2).
3. Confirm the in-place edits with git (Appendix A) and record a rule: never edit a migration that has run.
4. Move the data change in `set_default_enrollment_fee_to_50` to a seeder, or document it.
5. Remove the redundant indexes (5.4).

**#20 Migration safety**

6. Review and approve `restrict_historical_record_deletes` (5.6).
7. Decide how to backfill new structures (installments, cohorts, enrolment status) from existing `enrollments` and `payments` rows without changing amounts.

**#17 Enrolment relationships**

8. Add a `cohorts` table and cohort-to-course and cohort-to-student links. ★ Confirm the plan scope (per cohort, course or intake).
9. Add an enrolment status (active, withdrawn, completed, suspended) separate from `payment_status`, and a re-enrolment rule to replace the hard unique key.
10. Add a `course_instructors` table (instructor, course, start, end, capabilities) to replace or extend `courses.instructor_id`.
11. Add model relationships: `User`↔`Enrollment`↔`Course`↔`Payment`.

**#18 Installments, payments, restrictions**

12. Add an `installment_plans` table (scope, total, currency, number of installments, grace days, auto-restrict flag, status) and plan items. ★ Due-date model and grace period.
13. Add a `student_installments` table (enrolment, sequence, amount, due date, amount paid, status) that keeps issued schedules when a plan changes (PAY-009).
14. Extend `payments`: link to an enrolment or installment; add `reversed` and `refunded` statuses and a verified-at time; add an offline "recorded by" field; make `paystack_reference` nullable in favour of `reference`. Add ledger or adjustment entries (7.4). ★ Partial and offline payments.
15. Add an `account_restrictions` table (user, type, reason, starts, ends, status, applied_by, released_by, release condition). ★ Release condition and which functions are blocked.
16. Add an `account_notices` table (user, category, title, message, created_by, expires, resolved or archived).
17. Pick one money representation (minor units recommended) and plan how to retire the other.

**#19 Assessment**

18. Assignments: add max marks, issue date, status, submission type and resubmission policy.
19. Submissions: add a status; allow multiple attempts or keep history.
20. Grades: add a release flag and grading history (INS-025); settle whether a grade is unique per submission.
21. Add quiz tables (quizzes, quiz_questions, question options, quiz_attempts, attempt_answers) with availability window, duration, attempt limit and release settings. ★ Grading model and question types.

**#10 Schema-wide and shared**

22. Roles and permissions tables (ADM-060), or a confirmed decision to keep the single `role` enum.
23. Separate account status values from payment restriction (ADM-039).
24. Laravel `notifications` table (STU-042). ★ Channels.
25. Announcements: platform, cohort or course audience, publish date, expiry and read tracking, plus a model.
26. Lesson and module publication status; a lesson-progress table (STU-012..014).
27. Decide on `resources`, `messages`, `course_sessions` and `certificates`: adopt, keep or retire.
28. Add the missing indexes in 5.4 alongside the features that need them.
29. Fix model gaps (5.5) and add factories for the models used in tests.

---

## 7. Acceptance checklist (issue #15)

- [x] A review document lists every current table and relationship (sections 2 and 3).
- [x] Each documented feature area is marked supported, partially supported or unsupported (section 4).
- [x] The duplicate `create_course_modules_table` and `add_custom_fields_to_users_table` migrations are confirmed and characterised (5.1, 5.2).
- [ ] The gap list (section 6) is agreed with the Modernization Leads. **Sign-off:** ______________ **Date:** ________

---

## Appendix A: Confirm in-place edits from git (Windows PowerShell)

Run these from the repository root. The first command lists every migration that has changed in more than one commit. Those are the files that were edited after they were first added.

```powershell
Get-ChildItem backend\database\migrations\*.php | ForEach-Object {
  $n = @(git log --format=%h --follow -- $_.FullName).Count
  if ($n -gt 1) { "{0,3} commits  {1}" -f $n, $_.Name }
}
```

To see exactly what changed in one file:

```powershell
git log -p --follow -- backend\database\migrations\0001_01_01_000000_create_users_table.php
```

## Appendix B: Migration inventory (run order)

| # | File | Effect |
|---|---|---|
| 1 | 0001_01_01_000000_create_users_table | users, password_reset_tokens, sessions |
| 2 | 0001_01_01_000001_create_cache_table | cache, cache_locks |
| 3 | 0001_01_01_000002_create_jobs_table | jobs, job_batches, failed_jobs |
| 4 | 2025_11_21_035726_create_personal_access_tokens_table | Sanctum tokens |
| 5 | 2025_11_21_040211_add_custom_fields_to_users_table | **empty stub (duplicate)** |
| 6 | 2025_11_21_040217_add_custom_fields_to_users_table | users: full_name, avatar_url, role, phone, bio |
| 7 | 2025_11_21_040218_create_course_modules_table | course_modules (**runs before courses**) |
| 8 | 2025_11_21_040218_create_courses_table | courses |
| 9 | 2025_11_21_040219_create_course_sessions_table | course_sessions |
| 10 | 2025_11_21_040220_create_enrollments_table | enrollments |
| 11 | 2025_11_21_040221_create_payments_table | payments |
| 12 | 2025_11_21_040230_create_assignments_table | assignments |
| 13 | 2025_11_21_040230_create_submissions_table | submissions |
| 14 | 2025_11_21_040231_create_submission_files_table | submission_files |
| 15 | 2025_11_21_040232_create_grades_table | grades |
| 16 | 2025_11_21_040232_create_resources_table | resources |
| 17 | 2025_11_21_040233_create_certificates_table | certificates |
| 18 | 2025_11_21_040234_create_announcements_table | announcements |
| 19 | 2025_11_21_040235_create_messages_table | messages |
| 20 | 2025_11_24_015602_add_attachment_url_to_assignments_table | assignments.attachment_url |
| 21 | 2025_11_24_015608_add_file_url_to_submissions_table | submissions.file_url |
| 22 | 2026_01_02_000001_add_enrollment_status_to_users_table | users.status, has_active_enrollment (+ backfill) |
| 23 | 2026_01_02_000002_add_reference_gateway_to_payments_table | payments.reference, gateway, payment_url |
| 24 | 2026_01_02_000003_add_payment_link_and_confirmation_to_enrollments_table | enrollments.payment_id, confirmation_sent_at |
| 25 | 2026_01_03_000001_create_settings_table | settings |
| 26 | 2026_01_03_120000_add_published_price_minor_duration_and_image_paths_to_courses | courses: published, price_minor, duration, paths (+ backfill) |
| 27 | 2026_01_03_120010_add_amount_minor_to_payments | payments.amount_minor (+ backfill) |
| 28 | 2026_01_03_120020_create_course_modules_table | **duplicate**: adds (course_id, order_index) index |
| 29 | 2026_01_03_120030_create_course_lessons_table | course_lessons |
| 30 | 2026_01_04_000001_create_enrollment_intents_table | enrollment_intents |
| 31 | 2026_01_06_000001_add_balance_fields_to_enrollments_table | enrollments: total_price, balance_due, payment_deadline, access_locked, reminder (+ backfill) |
| 32 | 2026_01_06_000002_add_payment_type_to_payments_table | payments.payment_type |
| 33 | 2026_01_06_120000_set_default_enrollment_fee_to_50 | **data only**: settings.enrollment_fee = 50 |
| 34 | 2026_01_07_000001_add_verify_token_to_payments_table | payments.verify_token_hash, verify_token_used_at |
| 35 | 2026_01_14_000001_add_slug_to_courses_table | courses.slug |
| 36 | 2026_07_19_235650_add_composite_index_to_payments_table | payments (student_id, course_id, status) index |
| 37 | 2026_11_28_000001_create_admin_invitations_table | admin_invitations |
| 38 | 2026_11_28_000002_create_security_audit_logs_table | security_audit_logs |
| (proposed) | migrations-proposed/2026_11_28_000001_restrict_historical_record_deletes | changes 18 delete rules; **not run** |
