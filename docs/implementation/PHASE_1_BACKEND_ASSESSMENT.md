# Phase 1: Backend Technical Discovery and Assessment

**Project:** SkillTech Cohort Enrollment & Learning Management Platform
**Prepared for:** Member 5 (Modernization Lead 1) and the development team
**Assessment date:** 2026-11-28
**Repository state:** branch `main`, commit `d7ac41c`
**Scope:** Laravel backend in `backend/`, with frontend source read only to check API contracts

## How to read this document

| Label | Meaning |
|---|---|
| **COMPLETE** | Implemented end to end in the backend, based on source. Not runtime-tested here. |
| **PARTIALLY IMPLEMENTED** | Some of the capability exists; gaps or defects are listed. |
| **MISSING** | No working implementation found. A database table alone counts as MISSING. |
| **NEEDS VERIFICATION** | Cannot be established from the repository. |
| **Confirmed** | The finding follows directly from source code (including framework source where noted). It was **not** reproduced at runtime. |
| **Potential** | A risk that depends on environment, data or behaviour that was not verified. |

Paths are relative to the repository root. Controller paths are abbreviated: `Api/X.php` means `backend/app/Http/Controllers/Api/X.php`.

**No SRS document was found in the repository.** The requirements sources used are the Phase 1 task brief and `knowledge/PRD.txt`, `knowledge/PRD 2.txt`. The requirement IDs in section 8 (`ADM-`, `PAY-`, `RES-`, `SHR-`, `STU-`, `INS-`) are **provisional IDs created for this assessment** and should be mapped to official SRS IDs when available.

---

## 1. Executive Summary

The backend is a small, conventional Laravel 12 API (23 API controllers, 13 models, 25 tables) with a working foundation: Sanctum token login, three fixed roles, course and curriculum management, a Paystack enrollment-fee/balance flow with server-side verification, certificates and a basic admin metrics endpoint. It should be **extended, not replaced**.

It is not yet safe to build installments and restrictions on top of it. Three issues should be fixed first.

| Priority | Issue | Effect | Ref |
|---|---|---|---|
| **Critical** | `/api/payments/initiate` is a public route, so a logged-in student's bearer token is ignored | Balance payments return 401 and the frontend logs the student out. Students locked for an unpaid balance cannot pay it. Active students cannot enrol in a second course. | SEC-01 |
| **Critical** | Deleting a course cascades to enrollments, **payments** and certificates; instructors can delete their own published courses | Permanent loss of financial and academic records | SEC-02 |
| **Critical** | Assignment and grading endpoints check role but not course ownership | Any instructor can read any student's submissions and grade them | SEC-03 |

The existing test for balance payment uses `Sanctum::actingAs()`, which changes the default auth guard. It therefore exercises a path that a real bearer-token request does not reach.

### Status at a glance

| Area | Status | Summary |
|---|---|---|
| Authentication (login, logout, register) | PARTIALLY IMPLEMENTED | No password reset (stub) or password change; no status enforcement for staff; tokens never expire |
| Roles | PARTIALLY IMPLEMENTED | Single `users.role` enum, route middleware |
| Permissions, policies, gates | MISSING | None |
| Admin user management | PARTIALLY IMPLEMENTED | CRUD and role change; no activation, pagination or status filter |
| Course and curriculum management | PARTIALLY IMPLEMENTED | CRUD works; no instructor assignment; destructive delete |
| Cohorts | MISSING | No table, model or endpoint |
| Enrollment management | MISSING | Resource routes point to empty methods |
| Payments (Paystack) | PARTIALLY IMPLEMENTED | Initiate, verify, webhook; no refunds or reconciliation |
| Installments | MISSING | Only a two-stage fee + balance with one deadline |
| Restrictions | PARTIALLY IMPLEMENTED | Balance lock on resources and sessions only; no management |
| Notices, notifications, announcements, audit log, quizzes, progress | MISSING | Some unused tables exist |

---

## 2. Existing Backend Architecture

### 2.1 Platform

| Item | Value | Evidence |
|---|---|---|
| Laravel | `^12.0` required; 12.39.0 installed | `backend/composer.json`, framework `Application::VERSION` |
| PHP | `^8.2` required; 8.4.11 on this machine | `composer.json`, `php -v` |
| Auth | Laravel Sanctum `^4.0`, personal access tokens | `composer.json`, `app/Models/User.php` |
| PDF | `barryvdh/laravel-dompdf ^3.1` | `Api/CertificateController.php` |
| Database | SQLite by default; MySQL/PostgreSQL documented. Production engine **NEEDS VERIFICATION** | `backend/.env.example`, `config/database.php` |
| Queue / cache | `database` drivers in `.env.example` | `.env.example` |
| Timezone | UTC | `config/app.php` |

### 2.2 Structure

| Concern | What exists | Location |
|---|---|---|
| Routes | One API file (65 application API routes), SPA fallback in web routes | `backend/routes/api.php`, `routes/web.php` |
| Controllers | 23 API controllers plus base | `backend/app/Http/Controllers/Api/` |
| Models | `Assignment, Certificate, Course, CourseLesson, CourseModule, CourseSession, Enrollment, EnrollmentIntent, Grade, Payment, Setting, Submission, User` | `backend/app/Models/` |
| Services | No service or repository layer. Payment gateway abstraction and helpers in `Support/` | `app/Support/Payments/`, `Support/Currency.php`, `Support/EnvEditor.php` |
| Middleware | `role`, `active.enrollment`, `course.started`, `session.course.started`, `course.balance`, `session.course.balance`, `HandleCors` | `app/Http/Middleware/`, `bootstrap/app.php` |
| Form requests | None; inline `$request->validate()` | Controllers |
| Policies / gates | None | - |
| Events / listeners / jobs | None | - |
| Notifications | `Notifiable` trait only; one queued mailable | `Models/User.php`, `Mail/EnrollmentConfirmed.php` |
| Scheduled tasks | None | `routes/console.php` |
| Commands | `courses:backfill-slugs`, `app:bootstrap-admin` | `Console/Commands/BackfillCourseSlugs.php`, `routes/console.php` |
| File storage | `public` disk (`avatars/`, `uploads/`), local filesystem | `Api/UploadController.php`, `Api/UserProfileController.php`, `Api/CourseController.php` |
| Exception handling | Framework default; `withExceptions` is empty | `bootstrap/app.php` |
| Integrations | Paystack (HTTP client), Bulkclix (stub that throws), Laravel Mail, DomPDF | `Support/Payments/` |

### 2.3 Request processing

1. `public/index.php` boots `bootstrap/app.php`.
2. API requests pass through the framework global stack, then the `api` group with `HandleCors`, `SubstituteBindings` and `throttle:api` (60/minute, keyed by user ID or IP, `AppServiceProvider.php`).
3. Protected routes add `auth:sanctum` and `active.enrollment`, then a `role:` group, then optional course/session middleware.
4. The controller validates inline, queries through Eloquent or the `DB` query builder, and returns JSON.

### 2.4 Controller, model and service interaction

- Business logic lives in controllers. The largest is `Api/PaymentController.php` (about 570 lines).
- `WebhookController` calls the static `PaymentController::fulfillPayment()`, so one controller acts as a service for another.
- Student-facing controllers mostly use `DB::table()`; admin and course controllers mostly use Eloquent.
- `Enrollment`, `Payment` and `CourseSession` are skeletal models with no relationships.

### 2.5 API response conventions

| Pattern | Where |
|---|---|
| Bare model or array | Most endpoints |
| `{ "data": ... }` | `GET /payments`, `payment-gateway` |
| Laravel paginator | `GET /courses` only when `pageSize`/`per_page` is sent |
| `{ "message" }` errors | Most errors |
| `{ "code", "message", ... }` | `ROLE_MISMATCH`, `COURSE_NOT_STARTED`, `OUTSTANDING_BALANCE`, `VERIFY_LINK_USED` |
| `{ "next_step": "select-course" }` | Onboarding gate |
| 403 text `Unauthorized` vs `Forbidden` | Inconsistent across controllers |
| Validation | Laravel default 422 |

### 2.6 Frontend communication

- Two Axios clients, `src/services/apiClient.ts` (paths include `/api`) and `src/lib/api.ts` (base `/api`), both send `Authorization: Bearer <token>` from `localStorage`.
- Both clients redirect to login on 401 and react to the `next_step`, `COURSE_NOT_STARTED` and `OUTSTANDING_BALANCE` response codes. **These codes are existing contracts and must be preserved.**
- Both also fetch `/sanctum/csrf-cookie`, but the API is stateless token auth (`bootstrap/app.php` comment).
- The live site serves a committed build from `backend/public/app/` (`resources/views/app.blade.php`, `.cpanel.yml`). `src/App.tsx` contains a full route table; a build was not run, so equivalence with the committed bundle is **NEEDS VERIFICATION**.

### 2.7 Patterns to retain and areas to improve

| Retain | Improve |
|---|---|
| Single versionable route file with middleware groups | Add Policies for ownership checks |
| `role` middleware as the coarse gate | Enforce account status for every role |
| `PaymentGatewayContract` + `GatewayManager` | Move payment fulfilment into a service class |
| Server-computed amounts; re-verification with the provider | Row locking, atomic fulfilment, richer payment states |
| Intent-based, resumable onboarding | Resolve the Sanctum user on mixed public/authenticated routes |
| Machine-readable error `code` fields | One response and error convention for new endpoints |
| `Settings` table for platform configuration | Keep secrets out of plain-text settings |

---

## 3. Authentication and Authorization Assessment

### 3.1 Authentication

| Question | Finding | Evidence | Status |
|---|---|---|---|
| Login | Email, password and `login_as` (student/instructor/admin). Role mismatch returns 403 before any token is issued. No dedicated rate limit or staff status check. | `Api/AuthController.php:93-154` | PARTIALLY IMPLEMENTED |
| Registration | Always creates a `pending` student plus an enrollment intent; no token | `AuthController.php:40-91` | COMPLETE |
| Pending student login | Returns `next_step: select-course` and intent ID, no token | `AuthController.php:122-146` | COMPLETE |
| Token storage | Sanctum personal access tokens, name `auth_token`, all abilities | `AuthController.php:148` | COMPLETE |
| Expiry | `expiration => null` | `config/sanctum.php` | MISSING |
| Logout | Deletes the current token only. Blocked by `active.enrollment` for inactive students. | `AuthController.php:156-161`, `routes/api.php:49-51` | PARTIALLY IMPLEMENTED |
| Current user | `GET /user` returns the model; password and remember token hidden | `AuthController.php:163-166` | COMPLETE |
| Password reset | Stub: returns "reset link sent" and sends nothing. No reset endpoint. | `AuthController.php:177-186` | MISSING |
| Password change (self) | Not supported by profile update. Only an admin can set a password. | `Api/UserProfileController.php`, `Api/UserController.php:96` | MISSING |
| Email verification | Not enforced (frontend page exists) | `Models/User.php` | MISSING |
| Token revocation on password or role change | None | No `tokens()->delete()` in `app/` | MISSING |
| Inactive student | Blocked on protected routes (`status !== 'active'` or no active enrollment). A suspended student can still obtain a token at login. | `Middleware/EnsureActiveEnrollment.php:15-24`, `AuthController.php:126` | PARTIALLY IMPLEMENTED |
| Inactive instructor/admin | **Not blocked anywhere** | `EnsureActiveEnrollment` checks students only | MISSING |

### 3.2 Roles and permissions

| Item | Finding | Evidence |
|---|---|---|
| Roles | `student`, `admin`, `instructor` (DB enum) | migration `2025_11_21_040217` |
| Environment admins | `ADMIN_EMAILS`/`ADMIN_EMAIL` allowlist; auto-promoted on register and login | `Models/User.php:40-71`, `AuthController.php:14-38,73` |
| Assignment | `PUT /users/{id}`, `PUT /users/{id}/role`, `POST /users/bulk-role` | `Api/UserController.php` |
| Permissions | None | - |
| Policies / gates | None | - |
| Enforcement | Route middleware `role:` reads `users.role`; several controllers repeat the check with `isAdmin()`, which also honours the env allowlist | `Middleware/RoleMiddleware.php:22`, controllers |
| Inconsistency | `RoleMiddleware` ignores the allowlist that `isAdmin()` honours, so an allowlisted user is only admitted after `role` is synced at login | same |

### 3.3 Protected route groups

| Group | Middleware | Lines in `routes/api.php` |
|---|---|---|
| Common | `auth:sanctum`, `active.enrollment` | 49-53 |
| Student | + `role:student` | 55-87 |
| Instructor and admin | + `role:instructor,admin` | 89-108 |
| Admin | + `role:admin` | 110-148 |

### 3.4 Can it support three portals securely?

The role groups are a sound base. Ownership enforcement is the gap.

| Protection goal | Enforced by backend? | Detail |
|---|---|---|
| Students cannot use instructor functions | **Yes** | Instructor routes require `role:instructor,admin` |
| Instructors cannot use admin functions | **Yes** for the admin group | Admin routes require `role:admin` |
| Instructors limited to assigned courses | **No** (mostly) | Only course update/delete check `instructor_id`. Assignments, submissions and grading do not (SEC-03). |
| Students cannot see other students' private data | **Mostly yes** | Submissions bound to token user; certificate download checks owner; balance, resources and sessions scoped to the user |
| Direct URL / API calls blocked | **Partly** | Role gates hold; payment restriction can be bypassed through several endpoints (SEC-04, SEC-12) |

Note that the instructor/admin bypass code in `CourseResourcesController`, `CourseSessionsController`, `SessionsController` and the course middleware is unreachable, because those routes sit inside `role:student`. Instructors and admins currently have **no** endpoint for sessions or resources. If those routes are opened to instructors, the existing `isInstructor()` checks would grant **every** instructor access to **every** course, so ownership checks must be added at the same time.

### 3.5 Recommendation

Use Laravel's built-in Policies (no new dependency) for ownership: `CoursePolicy`, `AssignmentPolicy`, `SubmissionPolicy`. Add database-backed permissions only if the SRS requires administrators to configure them. Whether to adopt a package or build two tables is a decision for Members 3 and 7.

---

## 4. Existing Admin Functionality Assessment

| Feature | Status | Route(s) and method | Models / tables | Gaps | Reuse |
|---|---|---|---|---|---|
| Dashboard statistics | PARTIALLY IMPLEMENTED | `GET /admin/metrics` → `AdminMetricsController@index` | users, courses, enrollments, payments | Totals, monthly trend, top 5, recent 10. Revenue ignores currency; no overdue, restriction or pending figures | Extend |
| User listing | COMPLETE | `GET /users` → `UserController@index` | User | Returns every row | Extend |
| User search | PARTIALLY IMPLEMENTED | same, `?search=` | User | `name` and `email` only | Extend |
| Filtering and pagination | PARTIALLY IMPLEMENTED | same, `?role=` | User | No status filter; **no pagination** | Extend |
| User profile details | PARTIALLY IMPLEMENTED | `GET /users/{id}`, `GET /users/{id}/enrollments` | User, Enrollment | No payments/balance view; enrollment IDs are cast to integers (BUG-03) | Extend |
| Account creation | PARTIALLY IMPLEMENTED | `POST /users` | User | Created students cannot log in (BUG-05); no status field | Fix and extend |
| Account editing | PARTIALLY IMPLEMENTED | `PUT /users/{id}` | User | Bypasses env-admin guard; no token revocation | Fix |
| Activation / deactivation | MISSING | - | `users.status` column exists | No endpoint, no staff enforcement | Reuse column |
| Account deletion | PARTIALLY IMPLEMENTED | `DELETE /users/{id}` | cascades | Destructive (SEC-07) | Replace with deactivation |
| Role assignment | PARTIALLY IMPLEMENTED | `PUT /users/{id}/role`, `POST /users/bulk-role` | User | Self-demotion and last-admin removal possible; no audit | Keep, harden |
| Permission management | MISSING | - | - | Everything | - |
| Cohort management | MISSING | - | - | Courses carry the only start/end dates | Design needed |
| Course management | PARTIALLY IMPLEMENTED | `GET /admin/courses`, `GET /admin/courses/{id}`, `POST/PUT/DELETE /courses` → `CourseController` | Course | Destructive delete; slug collisions; `max_students` unenforced | Extend |
| Curriculum management | PARTIALLY IMPLEMENTED | `POST /admin/courses/{id}/curriculum` → `CurriculumController@upsert` | CourseModule, CourseLesson | Replace-all changes IDs; admin only | Rework to keep IDs |
| Enrollment management | MISSING | `apiResource enrollments` → empty `EnrollmentController` methods | Enrollment | Create, list, change, withdraw, extend deadline | Routes exist; implement |
| Enrollment status check | PARTIALLY IMPLEMENTED | `GET /enrollment-status/{courseId}` | enrollments | Admin-only route that checks the **caller's** own enrollment | Move to student group |
| Instructor assignment | MISSING | - | `courses.instructor_id` | Not accepted by store or update; the creating admin becomes instructor | Reuse column |
| Announcements | MISSING | - | `announcements` table | No model, controller or route | Reuse table with changes |
| Audit logging | MISSING | - | - | Only webhook `Log::` calls | - |
| Reports | PARTIALLY IMPLEMENTED | `/admin/metrics`, `GET /payments` | payments | No date ranges, export or balance report | Extend |
| Payment list | PARTIALLY IMPLEMENTED | `GET /payments` → `PaymentController@index` | Payment | Status filter and limit (max 500); no student/course names; exposes raw gateway data | Extend |
| Payment gateway settings | PARTIALLY IMPLEMENTED | `GET/PUT /payment-gateway` | Setting | Secrets handling (SEC-13) | Harden |
| Platform settings | COMPLETE | `PUT /platform-settings/currency`, `/enrollment-fee` | Setting | No audit | Keep |
| Certificates | PARTIALLY IMPLEMENTED | `/admin/certificates*` → `CertificateController` | Certificate | Requires paid enrollment, not completion; no revoke or uniqueness | Keep |

---

## 5. Payment System Assessment

### 5.1 Provider and components

| Component | Finding | Location |
|---|---|---|
| Provider | Paystack. Bulkclix class exists but throws; the settings endpoint rejects selecting it. | `Support/Payments/` |
| Configuration | DB settings override environment values | `GatewaySettings.php` |
| Transaction model | `Payment` (UUID, no relationships) | `Models/Payment.php` |
| Tables | `payments`, `enrollments`, `enrollment_intents`, `settings` | migrations |
| References | One UUID stored in both `reference` and `paystack_reference` | `PaymentController.php:224,240-241` |
| Statuses | payment: `pending`, `successful`, `failed`; enrollment: `pending`, `paid`, `failed` | migrations `040221`, `040220` |
| Types | `enrollment_fee`, `full`, `balance` | `PaymentController.php:93` |
| Quote | `POST /enrollment/quote` | `Api/EnrollmentPricingController.php` |
| Balance summary | `GET /courses/{courseId}/balance-summary` | `Api/BalanceController.php` |

### 5.2 Flow

| Step | Behaviour | Lines (`PaymentController.php` unless noted) |
|---|---|---|
| 1. Initiate | Resolves user from intent ID, or `$request->user()` | 99-124 |
| 2. Amount | Computed on server from course price, global fee or stored balance | 169-193 |
| 3. Supersede | Earlier pending payments marked `failed` | 198-220 |
| 4. Gateway | Paystack `transaction/initialize` called inside the DB transaction | 250-288 |
| 5. Verify state | Random token, SHA-256 hash stored, appended to callback URL | 23-30, 256-258 |
| 6. Verify | Calls Paystack; checks status, amount (not less than expected) and currency | 315-430 |
| 7. Webhook | HMAC-SHA512 signature, `charge.success` only, re-verifies with Paystack | `WebhookController.php:16-113` |
| 8. Fulfil | Sums successful payments, upserts enrollment, activates user, completes intent, queues one email | 463-570 |
| 9. Token | Unauthenticated verification mints a login token and marks the state used | 445-451 |

### 5.3 Existing safeguards (retain)

- Amounts are never accepted from the client.
- Provider-side verification on both the callback and webhook paths.
- Amount and currency comparison.
- Signed webhook.
- Paid total recomputed from successful rows, so repeat verification does not double count.
- Unique constraints on `payments.reference`, `payments.paystack_reference` and `enrollments(student_id, course_id)`.
- Confirmation email guarded by `confirmation_sent_at`.

### 5.4 Weaknesses

| Topic | Finding | Ref |
|---|---|---|
| Authenticated initiation | Unreachable with a bearer token | SEC-01 |
| Pending state | Any non-`success` provider result, including in-progress states or a provider error response, is stored as `failed` (`PaymentController.php:385-396`, `WebhookController.php:67-75`) | SEC-09 |
| Superseded vs failed | Replaced checkouts are also `failed`, although the old checkout may still be payable | SEC-14 |
| Atomicity | Payment saved as successful before fulfilment; no lock | SEC-10 |
| Refunds / reversals / disputes | No states, events or endpoints | SEC-14 |
| Overpayment | Balance floors at zero; excess is not recorded | SEC-14 |
| Reconciliation | None; no scheduled check of stale pending payments | - |
| Webhook event log | Raw events are not stored | - |
| Payment history for students | No endpoint | - |
| Free courses / zero fee | Fee `0` or price `0` gives "no payable amount" (422), so enrollment is impossible by this route | BUG-12 |
| Capacity | `max_students` not checked | SEC-18 |
| Balance logic copies | Computed in `fulfillPayment`, the quote controller and a migration backfill; lock rule duplicated in two middlewares | TD-03 |

### 5.5 Outstanding balance and lock

- `balance_due = max(0, total_price - sum(successful payment amounts))`.
- `payment_deadline` is the course start date when first enrolled. No endpoint changes it.
- Access is blocked when `access_locked` is true, or `balance_due > 0` and the deadline has passed.
- Combined with `course.started`, a student who paid only the enrollment fee is locked from resources and sessions as soon as the course starts.
- `last_balance_reminder_sent_at` exists but nothing writes it.

### 5.6 Installment readiness

| Requirement | Existing | Verdict |
|---|---|---|
| Plans, amounts, periods | None | Build |
| Due dates | One `payment_deadline` per enrollment | Replace with schedule |
| Grace period | None | Build |
| Student schedules | None | Build |
| Tracking and history | `payments` rows | Reuse |
| Outstanding balance | `fulfillPayment` | Reuse logic in a service |
| Verification and webhook | Present | Reuse after fixes |
| Refunds, reconciliation | None | Build |

**Proposed direction (not existing; needs Members 3 and 7):** keep `payments` as the transaction ledger; add `installment_plans`, `installment_plan_items`, `enrollment_installments` (per-student schedule) and, if partial allocation is needed, `payment_allocations`. Treat `enrollments.balance_due` as a derived cache. No new payment provider is needed.

---

## 6. Database and Relationship Assessment

Based on migration files only. The live schema was not inspected.

### 6.1 Tables

| Table | Key | Used by code? | Notes |
|---|---|---|---|
| `users` | bigint | Yes | `role` enum; `status` free string; `has_active_enrollment` |
| `password_reset_tokens` | email | No | Ready for password reset |
| `sessions`, `cache`, `cache_locks` | - | Framework | |
| `jobs`, `job_batches`, `failed_jobs` | - | Framework | Queued mail needs a worker |
| `personal_access_tokens` | bigint | Yes | |
| `courses` | uuid | Yes | `instructor_id` restrict |
| `course_modules` | uuid | Yes | Created by one migration, indexed by a second |
| `course_lessons` | uuid | Yes | |
| `course_sessions` | uuid | Read only | No write endpoint |
| `enrollments` | uuid | Yes | Unique student+course; holds balance and lock |
| `enrollment_intents` | uuid | Yes | `course_id`, `payment_id` have no foreign keys |
| `payments` | uuid | Yes | Cascades from user and course |
| `assignments` | uuid | Yes | `course_id` nullable; `attachment_url` never written |
| `submissions` | uuid | Yes | Unique assignment+user; `file_url` never written |
| `submission_files` | uuid | **No** | |
| `grades` | uuid | Yes | No unique `submission_id` |
| `resources` | uuid | Read only | No write endpoint |
| `certificates` | uuid | Yes | No unique student+course |
| `announcements` | uuid | **No** | `course_id` NOT NULL, so no platform-wide notice |
| `messages` | uuid | **No** | |
| `settings` | bigint | Yes | Includes payment secrets |

**No tables** exist for roles, permissions, student or instructor profiles, cohorts, quizzes, progress, notifications, account notices, restrictions, installments, refunds or audit logs.

### 6.2 Relationships

| Relationship | Database FK | Eloquent |
|---|---|---|
| Course → instructor (User) | Yes | `Course::instructor` |
| Course → modules → lessons | Yes | `Course::modules`, `CourseModule::lessons` |
| Course → enrollments | Yes | `Course::enrollments` |
| Enrollment → student, course, payment | Yes | **None** |
| Payment → student, course | Yes | **None** |
| Assignment → course, creator, submissions | Yes | Defined |
| Submission → assignment, user, grade | Yes (grade by FK) | Defined |
| Certificate → student, course | Yes | Defined |
| Session → course, module | Yes | `course` only |
| User → enrollments, payments, taught courses | Yes | **None** |

### 6.3 Integrity problems

| ID | Problem | Evidence | Severity |
|---|---|---|---|
| DB-01 | `payments.course_id` and `student_id` cascade on delete | `040221_create_payments_table` | Critical |
| DB-02 | `enrollments` and `certificates` cascade on course and user delete | `040220`, `040233` | High |
| DB-03 | `grades.graded_by` and `assignments.created_by` cascade: deleting a staff account removes grades, assignments and their submissions | `040232`, `040230` | High |
| DB-04 | Fresh-install order: `…040218_create_course_modules_table` sorts **before** `…040218_create_courses_table` but references `courses`. Expected to fail on MySQL/PostgreSQL; SQLite tolerates it. **Potential; verify on the target engine.** | migration filenames | High |
| DB-05 | `courses.slug` unique, generated from title without a suffix | `Models/Course.php:107-115` | Medium |
| DB-06 | No unique constraint on `grades.submission_id` or `certificates(student_id, course_id)` | migrations | Medium |
| DB-07 | No foreign keys on `enrollment_intents.course_id`/`payment_id` | `2026_01_04_000001` | Low |
| DB-08 | Money stored as decimals and minor units, calculated as PHP floats | `Payment` casts, `fulfillPayment` | Medium |
| DB-09 | `courses.is_featured` is queried but never created | `CourseController.php:83` | Medium |

### 6.4 Duplicate or overlapping fields

| Pair | Note |
|---|---|
| `users.name` / `full_name` | Synced manually |
| `courses.price` / `price_minor` | Payments use `price` |
| `courses.status` / `published` | Synced in controller |
| `courses.duration_weeks` / `duration_value`+`duration_unit` | |
| `courses.thumbnail_url` / `thumbnail_path` (same for banner) | Accessor prefers path |
| `courses.enrollment_count` | Never updated |
| `payments.amount` / `amount_minor` | |
| `payments.reference` / `paystack_reference`; `payment_method` / `gateway` | |
| `submissions.file_url` / `submission_files` | Neither used |

### 6.5 Indexes

Present: foreign-key lookups, `courses(status, start_date, published, price_minor)`, `payments(student_id, course_id, status)`, module and lesson ordering.
Likely needed: `users(role, status)`, `payments(status, created_at)`, and an index supporting overdue scans on the new installment schedule (`status, due_date`).
Redundant: `payments.paystack_reference` has both a unique and a plain index; `enrollments` has several overlapping indexes.

### 6.6 Required changes (coordinate with Member 7; none created)

| ID | Change | Needed for | Priority |
|---|---|---|---|
| CH-01 | Restrict (not cascade) deletes on financial and academic tables; add soft delete or archive for users and courses | SEC-02, SEC-07 | P0 |
| CH-02 | Verify and, if needed, correct fresh-install migration order | DB-04 | P0 |
| CH-03 | Defined `users.status` values; `deactivated_at`, `deactivated_by`, reason | Deactivation | P1 |
| CH-04 | `audit_logs` | Audit | P1 |
| CH-05 | `permissions`, `role_permissions` (only if required) | RBAC | P1 |
| CH-06 | `cohorts`; `cohort_id` on enrollments; revisit unique student+course | Cohorts | P1, design first |
| CH-07 | Installment tables (section 5.6) | Installments | P2 |
| CH-08 | Payment statuses for superseded, abandoned, refunded, reversed; `paid_at`, `verified_at`; refund and webhook-event tables | Verification, reconciliation | P2 |
| CH-09 | `account_notices`, `account_restrictions` with source, scope, reason, lift fields; migrate away from `access_locked` | Restrictions | P2 |
| CH-10 | `notifications` table (Laravel standard); announcements with nullable `course_id`, audience, publish dates | Notifications | P1-P2 |
| CH-11 | Unique constraints on grades and certificates (clean duplicates first) | DB-06 | P1 |
| CH-12 | `assignments.max_score`, status; submission file records | LMS | P3 |
| CH-13 | Lesson progress; quiz, question, option, attempt, answer tables | LMS | P3 |
| CH-14 | Add `is_featured` or remove the endpoint | DB-09 | P1 |

---

## 7. API Endpoint Inventory

Source: `backend/routes/api.php`. All paths are prefixed `/api`. `Auth` shows the gate: **Public**, **Any** (token, plus `active.enrollment`), **Student**, **Staff** (instructor or admin), **Admin**. Status refers to source-level behaviour.

### 7.1 Authentication

| Method | Path | Controller@method | Auth | Purpose | Status |
|---|---|---|---|---|---|
| POST | `/register` | AuthController@register | Public | Create pending student and intent | COMPLETE |
| POST | `/login` | AuthController@login | Public | Issue token or onboarding step | PARTIALLY IMPLEMENTED |
| POST | `/logout` | AuthController@logout | Any | Delete current token | PARTIALLY IMPLEMENTED (blocked for inactive students) |
| GET | `/user` | AuthController@user | Any | Current user | COMPLETE |
| POST | `/user/profile` | UserProfileController@update | Any | Profile and avatar | COMPLETE |
| GET | `/admin/check` | AuthController@checkAdmin | Public | Whether an admin exists | COMPLETE |
| POST | `/password/reset-request` | AuthController@requestPasswordReset | Public | Password reset | MISSING (stub) |

### 7.2 User management

| Method | Path | Controller@method | Auth | Purpose | Status |
|---|---|---|---|---|---|
| GET | `/users` | UserController@index | Admin | List, search, role filter | PARTIALLY IMPLEMENTED |
| POST | `/users` | UserController@store | Admin | Create | PARTIALLY IMPLEMENTED |
| GET | `/users/{id}` | UserController@show | Admin | Detail | PARTIALLY IMPLEMENTED |
| PUT | `/users/{id}` | UserController@update | Admin | Edit | PARTIALLY IMPLEMENTED |
| DELETE | `/users/{id}` | UserController@destroy | Admin | Hard delete | PARTIALLY IMPLEMENTED (unsafe) |
| GET | `/users/{id}/enrollments` | UserController@enrollments | Admin | A user's enrollments | PARTIALLY IMPLEMENTED (ID defect) |

### 7.3 Role and permission management

| Method | Path | Controller@method | Auth | Purpose | Status |
|---|---|---|---|---|---|
| PUT | `/users/{id}/role` | UserController@updateRole | Admin | Change role | PARTIALLY IMPLEMENTED |
| POST | `/users/bulk-role` | UserController@bulkRole | Admin | Change many roles | PARTIALLY IMPLEMENTED |

No permission endpoints exist.

### 7.4 Cohort management

No endpoints exist.

### 7.5 Course management

| Method | Path | Controller@method | Auth | Purpose | Status |
|---|---|---|---|---|---|
| GET | `/courses` | CourseController@index | Public | Published catalogue | COMPLETE |
| GET | `/courses/featured` | CourseController@featured | Public | Featured courses | Broken (missing column) |
| GET | `/courses/{slugOrId}` | CourseController@show | Public | Detail | COMPLETE |
| GET | `/courses/{id}/curriculum` | CurriculumController@show | Public | Modules and lesson content | Over-exposes content |
| POST | `/courses` | CourseController@store | Staff | Create | PARTIALLY IMPLEMENTED |
| PUT | `/courses/{id}` | CourseController@update | Staff, owner or admin | Edit | PARTIALLY IMPLEMENTED |
| DELETE | `/courses/{id}` | CourseController@destroy | Staff, owner or admin | Hard delete | Unsafe |
| GET | `/admin/courses` | CourseController@adminIndex | Admin | All courses | COMPLETE |
| GET | `/admin/courses/{id}` | CourseController@adminShow | Admin | Any course | COMPLETE |
| POST | `/admin/courses/{id}/curriculum` | CurriculumController@upsert | Admin | Replace curriculum | PARTIALLY IMPLEMENTED |

### 7.6 Enrollment management

| Method | Path | Controller@method | Auth | Purpose | Status |
|---|---|---|---|---|---|
| POST | `/enrollment/quote` | EnrollmentPricingController@quote | Public (intent ID) | Price quote | COMPLETE |
| GET | `/enrollment-status/{courseId}` | EnrollmentController@status | Admin | Caller's enrollment flag | Mis-scoped |
| GET | `/enrollments` | EnrollmentController@index | Admin | - | MISSING (empty) |
| POST | `/enrollments` | EnrollmentController@store | Admin | - | MISSING (empty) |
| GET | `/enrollments/{enrollment}` | EnrollmentController@show | Admin | - | MISSING (empty) |
| PUT/PATCH | `/enrollments/{enrollment}` | EnrollmentController@update | Admin | - | MISSING (empty) |
| DELETE | `/enrollments/{enrollment}` | EnrollmentController@destroy | Admin | - | MISSING (empty) |

### 7.7 Payment management

| Method | Path | Controller@method | Auth | Purpose | Status |
|---|---|---|---|---|---|
| POST | `/payments/initiate` | PaymentController@initiate | Public | Start checkout | PARTIALLY IMPLEMENTED (intent flow only) |
| POST | `/payments/verify` | PaymentController@verify | Public (state token) | Verify and fulfil | PARTIALLY IMPLEMENTED |
| POST | `/webhooks/paystack` | WebhookController@paystack | Signature | Provider callback | PARTIALLY IMPLEMENTED |
| GET | `/courses/{courseId}/balance-summary` | BalanceController@summary | Student | Balance | COMPLETE |
| GET | `/payments` | PaymentController@index | Admin | List | PARTIALLY IMPLEMENTED |
| GET | `/payment-gateway` | PaymentGatewayController@show | Admin | Gateway config | COMPLETE |
| PUT | `/payment-gateway` | PaymentGatewayController@update | Admin | Update config | PARTIALLY IMPLEMENTED |

### 7.8 Notifications

No endpoints exist.

### 7.9 Announcements

No endpoints exist.

### 7.10 Reports and settings

| Method | Path | Controller@method | Auth | Purpose | Status |
|---|---|---|---|---|---|
| GET | `/admin/metrics` | AdminMetricsController@index | Admin | Dashboard metrics | PARTIALLY IMPLEMENTED |
| GET | `/platform-settings` | PlatformSettingsController@show | Public | Currency and fee | COMPLETE |
| PUT | `/platform-settings/currency` | PlatformSettingsController@updateCurrency | Admin | Set currency | COMPLETE |
| PUT | `/platform-settings/enrollment-fee` | PlatformSettingsController@updateEnrollmentFee | Admin | Set fee | COMPLETE |

### 7.11 Learning, files and certificates

| Method | Path | Controller@method | Auth | Extra gate | Status |
|---|---|---|---|---|---|
| GET | `/student/dashboard` | StudentDashboardController | Student | - | PARTIALLY IMPLEMENTED |
| GET | `/student/courses` | StudentCoursesController@index | Student | - | PARTIALLY IMPLEMENTED (progress always 0) |
| GET | `/student/courses/{courseId}/dashboard` | StudentCoursesController@dashboard | Student | started | PARTIALLY IMPLEMENTED (modules, no lessons) |
| GET | `/student/assignments` | StudentAssignmentController@index | Student | - | COMPLETE |
| GET | `/student/assignments/{id}` | StudentAssignmentController@show | Student | - | COMPLETE |
| POST | `/student/assignments/{assignmentId}/submissions` | SubmissionController@store | Student | - | PARTIALLY IMPLEMENTED (text only) |
| GET | `/courses/{courseId}/resources` | CourseResourcesController@index | Student | started, balance | COMPLETE (read) |
| GET | `/courses/{courseId}/sessions` | CourseSessionsController@index | Student | started, balance | COMPLETE (read) |
| GET | `/sessions/{sessionId}` | SessionsController@show | Student | started, balance | COMPLETE (read) |
| GET | `/student/certificates` | CertificateController@studentIndex | Student | - | COMPLETE |
| GET | `/student/certificates/{id}/pdf` | CertificateController@downloadStudent | Student | owner | COMPLETE |
| POST | `/uploads` | UploadController@store | Staff | - | PARTIALLY IMPLEMENTED |
| GET | `/assignments` | AssignmentController@index | Staff | none | Unsafe |
| POST | `/assignments` | AssignmentController@store | Staff | none | Unsafe |
| GET | `/assignments/{id}` | AssignmentController@show | Staff | none | Unsafe |
| PUT | `/assignments/{id}` | AssignmentController@update | Staff | creator or admin | PARTIALLY IMPLEMENTED |
| DELETE | `/assignments/{id}` | AssignmentController@destroy | Staff | creator or admin | COMPLETE |
| GET | `/assignments/{id}/submissions` | AssignmentController@submissions | Staff | none | Unsafe |
| POST | `/submissions/{id}/grade` | SubmissionController@grade | Staff | none | Unsafe |
| GET | `/admin/certificates` | CertificateController@adminIndex | Admin | - | COMPLETE |
| POST | `/admin/certificates/issue` | CertificateController@issue | Admin | paid | PARTIALLY IMPLEMENTED |
| GET | `/admin/certificates/{id}/pdf` | CertificateController@downloadAdmin | Admin | - | COMPLETE |

`SubmissionController@show` exists but has no route. Framework routes (`/up`, `/sanctum/csrf-cookie`) and SPA web routes are not listed.

### 7.12 Required capabilities with no endpoint

Password reset and change; account activation; permissions; cohorts; enrollment management; instructor assignment; announcements; notifications; audit log; report export; installment plans and schedules; student payment history; refunds and reconciliation; account notices; restrictions; resource, session and lesson management for staff; progress; student grades and feedback; quizzes; instructor dashboard, assigned courses and roster.

### 7.13 Frontend/backend contract mismatches (confirmed from source)

| Frontend call | Backend reality | Effect |
|---|---|---|
| `pages/student/PayBalance.tsx:100` initiate with token, no intent | Token ignored → 401; `lib/api.ts:105` clears token | Student logged out (SEC-01) |
| `PayBalance.tsx` handles 409 `PENDING_PAYMENT_EXISTS` | Backend never returns it | Dead branch |
| `pages/public/CourseDetails.tsx:78` `/enrollment-status/{id}` | Admin only | Students get 403 when enrolling |
| `pages/student/AssignmentView.tsx:51,59` uploads a file, sends `file_url` | `/uploads` is staff only; `file_url` ignored | File submission fails |
| `services/assignments.ts:29-37` create without `course_id` | Stored with no course | Students never see the assignment |
| `pages/admin/CreateEditCourse.tsx:142` sends `instructor_id` | Ignored | Instructor cannot be assigned |
| `pages/creator/Creator.tsx:30` `/users/counts` | No such route | Counts never load |
| `Creator.tsx` registers with `role` admin/instructor | Always creates a student | UI misleads |
| `services/sessions.ts:25-53` | Throws or returns empty; no API | Scheduling does not work |
| Instructor routes reuse admin student and certificate pages (`App.tsx:164-174`) | Admin-only APIs | 403 for instructors |
| Instructor curriculum editor, `hooks/useCurriculum.ts:9-21` | No API call; saves to browser `localStorage` | Instructor curriculum never reaches the server or students |
| `services/instructor.ts:40` lists via public `/courses` | Not scoped to the instructor | Shows others' courses |
| `pages/auth/ResetPassword.tsx:29` | Stub | False success |

---

## 8. SRS Requirements Gap Analysis

IDs are provisional (see the introduction). Status: **C** complete, **P** partially implemented, **M** missing, **NV** needs verification.

### 8.A Admin Portal

| ID | Requirement · Status | Existing and files | Missing work | Dependencies | Approach |
|---|---|---|---|---|---|
| ADM-01 | Dashboard statistics · **P** | `AdminMetricsController` | Overdue, restricted, pending, per-currency revenue | PAY, RES | Extend response additively |
| ADM-02 | User management · **P** | `UserController` | Pagination, status filter, safe delete, create fix | CH-01 | Extend; add FormRequests |
| ADM-03 | User details · **P** | `show`, `enrollments` | Payments, balance, restrictions, ID fix | Enrollment model | Add relationships and an API Resource |
| ADM-04 | Activation/deactivation · **M** | `users.status` | Endpoint, all-role enforcement, token revocation, no auto-reactivation | CH-03, SEC-06 | `account.active` middleware |
| ADM-05 | Role management · **P** | `updateRole`, `bulkRole` | Last-admin guard, audit, revocation, one code path | CH-04 | Role service |
| ADM-06 | Permission management · **M** | none | Model, middleware, endpoints | Member 3 decision, CH-05 | Policies first |
| ADM-07 | Individual account notices · **M** | none | See RES-01 | CH-09 | Phase 5 |
| ADM-08 | Account restrictions · **P** | `access_locked`, balance middleware | Management, history | CH-09 | See RES |
| ADM-09 | Cohort management · **M** | course dates only | Model, CRUD, assignment | CH-06, design | Decide cohort vs course first |
| ADM-10 | Course management · **P** | `CourseController`, `CurriculumController` | Archive instead of delete, capacity, slug fix | CH-01 | Extend |
| ADM-11 | Enrollment management · **M** | empty `EnrollmentController`; table | List, enrol, withdraw, deadline | Enrollment model | Implement existing routes |
| ADM-12 | Instructor assignment · **M** | `courses.instructor_id` | Validated assignment, role check | Member 3 on multi-instructor | Admin-only field; pivot if several |
| ADM-13 | Announcements · **M** | table | Model, CRUD, audience | CH-10 | Reuse table |
| ADM-14 | Audit logs · **M** | none | Writer and query API | CH-04 | One `AuditLogger` service |
| ADM-15 | Payment reports · **P** | `PaymentController@index`, metrics | Dates, joins, export, balances | PAY | Report endpoints; hide raw payload |

### 8.B Installment payments

| ID | Requirement · Status | Existing and files | Missing work | Dependencies | Approach |
|---|---|---|---|---|---|
| PAY-01 | Plan creation · **M** | none | CRUD | CH-07, business rules | Plan per course or cohort |
| PAY-02 | Amount configuration · **M** | global `enrollment_fee` | Per-item amounts summing to price | PAY-01 | Integer minor units |
| PAY-03 | Payment periods · **M** | none | Period or offset rules | PAY-01 | Plan items |
| PAY-04 | Due dates · **P** | `payment_deadline` = start date | Per-installment dates, admin override | CH-07 | Schedule table |
| PAY-05 | Grace period · **M** | none | Plan and override setting | PAY-04 | Evaluate in one service |
| PAY-06 | Student schedules · **M** | none | Generate on enrollment; backfill | PAY-01..05 | Snapshot plan terms |
| PAY-07 | Payment tracking · **P** | `payments`, `fulfillPayment` | Allocation to installments, states | SEC-09/10 | Payment service |
| PAY-08 | Verification · **P** | verify and webhook | SEC-01, 09, 10, 15; refunds | Paystack docs | Fix before extending |
| PAY-09 | Outstanding balance · **P** | `fulfillPayment`, `BalanceController` | Single source, refunds | CH-08 | Ledger service |
| PAY-10 | Overdue detection · **P** | request-time deadline check | Scheduled detection, flags, reminders | Cron | Scheduler command |
| PAY-11 | Payment history · **P** | admin list only | Student and per-user endpoints | none | Paginated Resource |
| PAY-12 | Reconciliation · **M** | none | Stale-pending re-verify, mismatch report | CH-08, queue | Scheduled command |

### 8.C Account notices and restrictions

| ID | Requirement · Status | Existing and files | Missing work | Dependencies | Approach |
|---|---|---|---|---|---|
| RES-01 | Individual notices · **M** | none | Create and student read | CH-09 | `account_notices` |
| RES-02 | Notice management · **M** | none | Edit, expire, acknowledge | RES-01 | Admin CRUD |
| RES-03 | Overdue notices · **M** | unused reminder column | Generate from overdue scan | PAY-10 | Idempotent per installment |
| RES-04 | Automatic restrictions · **P** | `EnsureEnrollmentBalanceCleared`, `EnsureSessionEnrollmentBalanceCleared` | Coverage of all paid content; grace | SEC-04, SEC-12 | One restriction service and middleware |
| RES-05 | Manual restrictions · **P** | `access_locked` read, but no setter | Endpoints, reason, actor | CH-09, SEC-08 | `source = manual` |
| RES-06 | Restriction management · **M** | none | List, scope, filter | RES-04/05 | Admin API |
| RES-07 | Automatic release · **P** | balance recomputed on payment | Release only automatic rows; refund re-evaluation | RES-04 | Event after fulfilment |
| RES-08 | Manual release · **M** | none | Endpoint with reason | CH-09 | Admin API |
| RES-09 | Restriction audit history · **M** | none | Immutable history | CH-04/09 | Never delete rows |

### 8.D Shared services

| ID | Requirement · Status | Existing and files | Missing work | Dependencies | Approach |
|---|---|---|---|---|---|
| SHR-01 | Authentication · **P** | `AuthController` | Reset, change, expiry, throttle | Mail config | Laravel password broker |
| SHR-02 | RBAC · **P** | `RoleMiddleware` | Permissions, consistency | ADM-06 | Policies |
| SHR-03 | API authorization · **P** | route groups | Ownership checks | SEC-03 | Policies and tests |
| SHR-04 | Notifications · **M** | `Notifiable`, one mailable | Database and mail channels, endpoints | CH-10, queue worker | Laravel Notifications |
| SHR-05 | File management · **P** | three upload paths | Private storage, ownership, deletion, student uploads | Member 3 | File service and signed downloads |
| SHR-06 | Audit logging · **M** | webhook logs | All privileged actions | CH-04 | Shared logger |
| SHR-07 | Data validation · **P** | inline rules | FormRequests, grade bounds | none | Add for new and changed endpoints |
| SHR-08 | Error handling · **P** | defaults | Consistent envelope and codes | Member 6 | Keep existing codes |
| SHR-09 | API integration support · **P** | CORS, JSON | Contracts, docs, Resources | Members 6, 8 | Publish contract per feature |

---

## 9. Student and Instructor Backend Dependencies

Backend (Member 5) owns data, rules, authorization and JSON contracts. Frontend (Member 6) owns screens, forms, state and handling of response codes. Restrictions must always be enforced by the backend.

### 9.1 Student Portal

| ID | Capability | Status | Existing endpoint | Contract Member 6 needs from the backend |
|---|---|---|---|---|
| STU-01 | Enrolled courses | P | `GET /student/courses` | Add thumbnail, instructor, dates, progress, restriction state |
| STU-02 | Course details | P | `GET /student/courses/{courseId}/dashboard` | Lessons, sessions, announcements |
| STU-03 | Modules and lessons | P | public curriculum | Enrollment-gated content; public outline without content; stable IDs |
| STU-04 | Learning resources | C (read) | `GET /courses/{courseId}/resources` | Keep; secure download URL if files become private |
| STU-05 | Progress tracking | M | returns `0` | Mark lesson complete; course percentage |
| STU-06 | Assignment listing | C | `GET /student/assignments` | Add own submission status, grade, due state |
| STU-07 | Assignment submission | P | `POST …/submissions` | Student file upload, due-date and resubmission rules |
| STU-08 | Quizzes | M | - | List, start attempt, submit, result; never send answer keys |
| STU-09 | Grades and feedback | M (student read) | detail omits grade | Own grades with score, max, feedback |
| STU-10 | Payment information | P | balance summary | History, installment schedule, next due, pay action |
| STU-11 | Account notices | M | - | Active notices, severity, acknowledgement |
| STU-12 | Notifications | M | - | List, unread count, mark read |
| - | Certificates | C | certificate routes | PDF download needs the bearer header |

### 9.2 Instructor Portal

All instructor endpoints must be scoped to assigned courses.

| ID | Capability | Status | Existing endpoint | Contract needed |
|---|---|---|---|---|
| INS-01 | Dashboard | M | - | Counts, upcoming sessions, ungraded work |
| INS-02 | Assigned courses | M | public list with `instructor_id` filter | Authenticated "my courses" including drafts |
| INS-03 | Course content management | P | course create/update | Field limits agreed (price, publish) |
| INS-04 | Module and lesson management | M | admin-only upsert | Per-module and per-lesson changes preserving IDs |
| INS-05 | Assignment creation | P | `POST /assignments` | Required `course_id`, ownership check, attachment |
| INS-06 | Assignment management | P | assignment routes | Scoped list |
| INS-07 | Submission retrieval | P (unsafe) | `…/submissions` | Scoped, paginated, files |
| INS-08 | Grading and feedback | P (unsafe) | `…/grade` | Scoped; score not above max |
| INS-09 | Quiz creation | M | - | Quiz and question schema |
| INS-10 | Quiz management | M | - | Publish, attempts, results |
| INS-11 | Student roster | M | - | Names and learning data; **no payment details** unless approved |
| INS-12 | Course announcements | M | - | CRUD scoped to course |
| INS-13 | Notifications | M | - | Shared notification contract |
| - | Sessions and resources management | M | student read only | Needed by the PRD scheduling screens |

### 9.3 Contract conventions to agree with Member 6

- Lists: `{ data, meta }` pagination for **new** endpoints. Changing the shape of existing lists is a breaking change and needs a coordinated release.
- Errors: `{ message, code, errors? }`. Keep `ROLE_MISMATCH`, `COURSE_NOT_STARTED`, `OUTSTANDING_BALANCE`, `next_step`.
- Add a restriction code with reason and scope when restrictions ship.
- IDs: users are integers; other entities are UUID strings.
- Dates in ISO 8601 UTC (current endpoints are mixed).
- Money: agree one representation; currently decimal numbers.

---

## 10. Security Assessment

No exploit was executed. "Confirmed" means established from source.

### 10.1 Critical

| ID | Finding and evidence | Impact | Solution | Confidence |
|---|---|---|---|---|
| SEC-01 | **Bearer user not resolved on payment initiation.** `routes/api.php:44` is public; `PaymentController.php:113` calls `$request->user()`; default guard is `web` session (`config/auth.php:17`, `.env.example` and local `.env` define no `AUTH_GUARD` key) and the API group has no session middleware. `Sanctum::actingAs` calls `shouldUse('sanctum')`, so `tests/Feature/BalancePaymentInitiationTest.php` does not represent a real request. The same applies to the signed-in branch of `verify()` (line 337). | Balance and second-course payments return 401; frontend logs the user out | Resolve `$request->user('sanctum')` (or optional-auth middleware); test with a real token; then review `verify()` branch behaviour | Confirmed in source; reproduce at runtime. Production `AUTH_GUARD` NV |
| SEC-02 | **Course deletion destroys records.** `CourseController.php:289-304` hard-deletes; owner instructors allowed for published courses; cascades in payments, enrollments, certificates migrations | Irrecoverable financial and academic loss | Block delete when dependants exist; archive; change FKs (CH-01) | Confirmed |
| SEC-03 | **Instructor object-level authorization missing.** `AssignmentController.php:15-32, 63-69, 125-140`; `store` 37-58 accepts any `course_id`; `update` allows moving to any course; `SubmissionController.php:62-90` | Any instructor reads student names, emails and work, and writes grades for any course | Policies keyed on `course.instructor_id`; scope list queries | Confirmed |

### 10.2 High

| ID | Finding and evidence | Impact | Solution | Confidence |
|---|---|---|---|---|
| SEC-04 | **Lesson content is public.** `routes/api.php:37`; `CurriculumController.php:44` returns `content` for published courses | Paid material free to anyone; restriction bypass | Public outline only; gated content endpoint (coordinate with Member 6) | Confirmed |
| SEC-05 | **Allowlisted email becomes admin on public registration** with no email verification. `AuthController.php:73`, `User.php:50-71` | Whoever registers an unclaimed allowlisted address gets admin | Remove promotion on register; bootstrap by CLI | Confirmed in code; exploitability depends on allowlist content |
| SEC-06 | **No staff deactivation; payment reactivates students.** `EnsureActiveEnrollment.php:15`; `fulfillPayment` lines 527-529 set `status = active` | Suspension cannot be relied on | Status check for all roles; revoke tokens; never overwrite administrative states | Confirmed |
| SEC-07 | **User deletion cascades** payments, certificates, grades, assignments (DB-01..03); owners of courses cause an unhandled constraint error | Data loss; 500 errors | Deactivate instead; FK changes | Confirmed |
| SEC-08 | **Manual and automatic lock share one column.** `fulfillPayment` lines 493, 522 overwrite `access_locked`; a computed `true` persists even if the deadline is later moved | A payment clears a manual lock; stale locks cannot be removed by API | Separate restriction records with source | Confirmed |
| SEC-09 | **Non-success recorded as failed**; `verify()` reads without lock, so a late failure write can replace a webhook success | False failures; possible lost success | Map provider states; never downgrade `successful`; lock row | Mapping confirmed; race potential |
| SEC-10 | **Fulfilment not atomic.** Status saved before `fulfillPayment`; webhook returns early for `successful` (`WebhookController.php:52`) so a failed fulfilment is not retried by webhook; enrollment read unlocked (`PaymentController.php:466-469`) before insert; email check-then-set | Paid student without enrollment; duplicate-key 500; duplicate email | One transaction with `lockForUpdate`; idempotent fulfilment always re-run | Structure confirmed; failures potential |
| SEC-11 | **No audit trail** for role changes, deletions, secrets, fees | No accountability or investigation | Audit service (CH-04) | Confirmed |
| SEC-12 | **Balance restriction gaps.** No `course.balance` on assignments, submissions or course dashboard (`routes/api.php:60-66`) | Restricted students keep access | Central restriction middleware; policy agreed on which areas stay open | Confirmed; intended scope NV |

### 10.3 Medium

| ID | Finding and evidence | Impact | Solution | Confidence |
|---|---|---|---|---|
| SEC-13 | Gateway secrets saved in plain text in `settings`, cached with `rememberForever`, and written to `.env` from a web request followed by `config:clear` and `cache:clear` (`PaymentGatewayController.php:101-128`, `Setting.php`, `EnvEditor.php`) | Secret exposure through DB or cache; fragile configuration | Encrypt or environment-only; stop writing `.env` | Confirmed |
| SEC-14 | No refund, reversal or dispute handling; superseded checkouts may still be paid; overpayment untracked | Wrong balances | States, events, reconciliation | Absence confirmed; double payment potential |
| SEC-15 | Verify state token has no expiry, sits in the callback URL, remains unused if only the webhook fulfils, and mints a login token; used-check is not locked (`PaymentController.php:343-355, 445-451`) | Leaked URL gives account access | Expiry, atomic consume, reconsider auto-login | Confirmed design; leakage potential |
| SEC-16 | `GET /payments` returns full model including `paystack_response`, `verify_token_hash`, `payment_url` | Provider authorization and customer data sent to browser | API Resource with allowlist | Fields confirmed; payload content NV |
| SEC-17 | Tokens never expire, full abilities, not revoked on role or password change; login limited only by the general 60/minute limit; no password reset | Long-lived stolen tokens; password guessing | Expiry, revocation, login limiter, reset flow | Confirmed |
| SEC-18 | `max_students` unenforced; instructors publish immediately and set price and currency (`CourseController.php:131-134, 214-228`) | Oversubscription; unapproved commercial changes | Capacity check under lock; approval rule | Confirmed; policy NV |
| SEC-19 | Admin can demote themself or the last admin; `PUT /users/{id}` skips the env-admin guard | Lockout | Guards in one role service | Confirmed |
| SEC-20 | Uploads use the **client** extension on the public disk (`UploadController.php:23-29`). Framework blocks PHP extensions, but other active types such as `.html` may pass if content matches an allowed type. All uploads are public. | Possible stored XSS; unprotected course files | Server-derived extension; private disk | Potential |
| SEC-21 | Grades: score not bounded by `max_score`; large values exceed `decimal(5,2)`; no unique row; resubmission allowed after grading; no due-date check | Invalid academic data | Validation and rules | Confirmed |
| SEC-22 | `env()` read in application code (`User.php:52`, `PaymentController.php:57`, `GatewaySettings.php`). If config is cached, values read from `.env` return null | Admin allowlist, gateway and frontend URL silently lost | Move to config files | Potential |

### 10.4 Low

| ID | Finding | Solution |
|---|---|---|
| SEC-23 | Webhook signature compared with `!==` (`WebhookController.php:26`) | `hash_equals` |
| SEC-24 | `/admin/check` discloses admin existence; role mismatch reveals actual role after a correct password | Reduce disclosure (check frontend use) |
| SEC-25 | Instructor email exposed in public course responses | Remove from public select |
| SEC-26 | Public `GET /platform-settings` can write a setting | Move seeding to setup |
| SEC-27 | Webhook shares the per-IP API throttle | Separate limiter |
| SEC-28 | Unused `Middleware/Cors.php` allows `*`; custom `HandleCors` overlaps framework CORS | Remove duplication |
| SEC-29 | Broad `$fillable` on `User` includes `role` and `status`; current writes use validated or explicit fields | Keep guarded; review new code |

Positive controls observed: public registration forces the student role; role mismatch blocks token issue; passwords hashed; secrets not returned by the gateway settings endpoint; certificate ownership checked; student resource and session enrollment checked; instructor text rendered through DOMPurify in the one `dangerouslySetInnerHTML` use found.

---

## 11. Technical Debt Assessment

### 11.1 Functional defects

| ID | Defect | Evidence | Severity | Confidence |
|---|---|---|---|---|
| BUG-01 | `/courses/featured` queries a column no migration creates | `CourseController.php:83` | Medium | Confirmed against migrations; live schema NV |
| BUG-02 | Fresh-install migration order (DB-04) | filenames | High | Potential |
| BUG-03 | `Enrollment` model lacks string key settings, so Eloquent casts UUID `id` to integer | `Models/Enrollment.php`, `UserController.php:190-195`, framework `getCasts()` | Medium | Confirmed |
| BUG-04 | Duplicate course title causes unique slug error | `Course.php:107-115` | Medium | Confirmed |
| BUG-05 | Admin-created students have `has_active_enrollment = false` and are sent to payment on login | `UserController.php:59-67` | Medium | Confirmed |
| BUG-06 | Enrollment resource routes return empty success responses | `EnrollmentController.php` | Medium | Confirmed |
| BUG-07 | Staff cannot reach sessions or resources; bypass code is dead | `routes/api.php:55-87` | Medium | Confirmed |
| BUG-08 | Updating only `end_date` may fail `after:start_date` | `CourseController.php:224` | Low | Potential |
| BUG-09 | Instructor cannot be assigned; creator becomes instructor | `CourseController.php:150` | High | Confirmed |
| BUG-10 | Curriculum save recreates all rows: lesson IDs change and session module links are cleared | `CurriculumController.php:95` | High (blocks progress) | Confirmed |
| BUG-11 | Frontend contract mismatches | section 7.13 | High | Confirmed in source |
| BUG-12 | Zero fee or free course cannot enrol | `PaymentController.php:169-230` | Medium | Confirmed |
| BUG-13 | Local `backend/.phpunit.result.cache` (dated 2026-07-20) records **4 failures and 5 errors** across auth, payment and session tests from an earlier run; commit and cause unknown | cache file | NV | Not re-run |

### 11.2 Structural debt

| ID | Item | Severity | Recommendation |
|---|---|---|---|
| TD-01 | No service layer; controller calls controller | Medium | Introduce services where touched |
| TD-02 | Verification logic duplicated between `verify()` and webhook | High | Single payment service |
| TD-03 | Duplicated balance, lock, currency and start-date logic | Medium | Consolidate |
| TD-04 | No Policies, FormRequests or API Resources | Medium | Adopt incrementally |
| TD-05 | Role checks repeated in routes and controllers | Low | One mechanism |
| TD-06 | Mixed Eloquent and query builder; skeletal models | Medium | Complete `Enrollment` and `Payment` models |
| TD-07 | Unpaginated users, assignments, courses, certificates, submissions | Medium | Paginate (coordinate contract) |
| TD-08 | No significant N+1 query pattern found in list endpoints; `bulkRole` and curriculum save write row by row | Low | Monitor |
| TD-09 | External HTTP call inside a DB transaction | Medium | Call outside the lock |
| TD-10 | Duplicate fields (6.4) and unused tables | Low | Plan with Member 7 |
| TD-11 | Stray root `CourseController.php` (differs from the real one), `docs/laravel-migrations/` copies, tracked `bootstrap/cache/*.php`, empty users migration, lint/tsc output files | Low | Clean in a separate change |
| TD-12 | CI runs Node lint, type check and build only; **no PHP tests** | High | Add backend job |
| TD-13 | `.cpanel.yml` copies only the frontend; `deploy.yml` deploys the frontend to Vercel; no backend deploy, migration, queue worker or cron steps | High | Document and automate |
| TD-14 | `docs/API.md` describes a non-existent endpoint; `PAYMENT_SETUP.md` partly stale; `.env.example` lacks Paystack, `FRONTEND_URL` and CORS keys | Medium | Member 8 |
| TD-15 | No tests for admin APIs, ownership, webhook, restriction middleware, certificates or uploads | High | Section 12 |

No unnecessary backend runtime dependency was identified from `composer.json`. A vulnerability audit of dependencies was not run.

---

## 12. Team Dependencies

### Member 3: Quality & Debt Lead

| Decision needing input | Blocks |
|---|---|
| Policies only, custom permission tables, or a package | ADM-06 |
| Service-layer boundaries for payments and restrictions | Phases 2, 4, 5 |
| Gating of public curriculum content | SEC-04 |
| Token lifetime, revocation and auto-login after payment | SEC-15, SEC-17 |
| Secret storage approach | SEC-13 |
| Private file storage | SHR-05 |
| Response envelope standard | SHR-08 |
| Security review of Phase 2 and payment changes | All |

### Member 6: Modernization Lead 2

| Backend delivers | Frontend action |
|---|---|
| SEC-01 fix | Retest PayBalance; remove or keep 409 branch |
| Student-scoped enrollment status | Update CourseDetails |
| Student upload and submission files | Update AssignmentView |
| `course_id` required on assignments | Add course selector |
| Instructor-scoped endpoints | Stop reusing admin pages |
| Password reset | Reset screens |
| Contracts in section 9 | Integrate; handle restriction codes |
| Session endpoints | Replace stubbed `services/sessions.ts` |
| - | Confirm the frontend build reproduces the committed bundle before any release |

### Member 7: Data & Documentation Lead

CH-01 to CH-14 (section 6.6), data backfill for installment schedules and restrictions, production engine and schema confirmation, migration order check, backup before any foreign-key change.

### Member 8: Data & Documentation Lead

| Document | Action |
|---|---|
| `docs/API.md` | Rewrite from section 7; maintain per feature |
| `.env.example`, deployment guide | Add missing keys, queue worker, cron, migrations |
| `docs/PAYMENT_SETUP.md` | Correct the verify contract; add webhook setup and installment rules |
| Role and permission matrix | New |
| SRS | Provide official IDs and map section 8 |
| Data dictionary | With Member 7 |

### Members 4 and 9: Testing

| Priority | Test | Ref |
|---|---|---|
| P0 | Balance payment and verify using a **real bearer token** | SEC-01 |
| P0 | Instructor A denied on instructor B's courses, assignments, submissions, grades | SEC-03 |
| P0 | Course and user deletion preserve payments | SEC-02, 07 |
| P0 | Role matrix across all routes (401/403) | SHR-03 |
| P0 | Establish a baseline run of the existing tests; triage cached failures | BUG-13 |
| P1 | Webhook: bad signature, duplicate, unknown reference, amount and currency mismatch, in-progress status | SEC-09 |
| P1 | Concurrent verify and webhook; fulfilment retry | SEC-10 |
| P1 | Deactivated accounts blocked, including after payment | SEC-06 |
| P1 | Restriction on every paid endpoint; manual lock survives payment | SEC-08, 12 |
| P1 | Fresh migration on the production engine | DB-04 |
| P2 | Installment schedule, rounding, grace boundaries, overdue, release, refund | PAY, RES |

---

## 13. Recommended Backend Architecture Improvements

Keep Laravel, Sanctum, the role groups, the gateway contract and the current schema. Add structure only where new features need it.

| Improvement | Why (evidence) | Reuse |
|---|---|---|
| `PaymentService` for verify, fulfil and webhook | TD-02, SEC-09/10 | Logic in `PaymentController` |
| `BalanceService` / `InstallmentService` | TD-03 | `fulfillPayment` totals |
| `RestrictionService` + one middleware | SEC-08, 12 | Two balance middlewares |
| `account.active` middleware | SEC-06 | `users.status` |
| Policies for course, assignment, submission, enrollment | SEC-03 | `instructor_id` |
| `AuditLogger` | SEC-11 | - |
| Laravel Notifications and Scheduler | SHR-04, PAY-10 | `Notifiable`, `jobs` table |
| FormRequests and API Resources for new or changed endpoints | TD-04, SEC-16 | Existing rules |
| Configuration through `config/` files | SEC-22 | `config/services.php` |
| Money in integer minor units | DB-08 | `amount_minor`, `price_minor` |

---

## 14. Prioritised Implementation Roadmap

### Phase 1: Discovery and assessment (current)

| Item | Detail |
|---|---|
| Tasks | Architecture, auth, admin, payment, database, API and gap review |
| Deliverable | This document |
| Dependencies | Repository; SRS (not found) |
| Priority | Done pending team review |
| Reuse | - |
| Risks | Findings are source-based; runtime and production unverified |

### Phase 2: Foundation and shared services

| Item | Detail |
|---|---|
| Tasks, in order | **2.0 Fixes:** SEC-01; SEC-02/07 delete guards; SEC-03 ownership; SEC-05. **2.1:** test baseline and PHP CI. **2.2:** account status for all roles, password reset and change, token policy, login limiter. **2.3:** Policies and permission decision. **2.4:** error and response conventions. **2.5:** audit log, notifications, file service |
| Deliverables | Fixed endpoints with tests, middleware, policies, shared services, contract note |
| Dependencies | Members 3 (design), 7 (CH-01..05, CH-10), 4/9 (tests); mail and queue configuration |
| Priority | **P0** |
| Reuse | `RoleMiddleware`, `AuthController`, `password_reset_tokens`, `Notifiable`, upload code |
| Risks | Fixing SEC-01 activates a previously unreachable branch; tighter authorization may break frontend pages that rely on it |

### Phase 3: Admin Portal backend

| Item | Detail |
|---|---|
| Tasks | Dashboard additions; user pagination, filters, details; activation; role safeguards; permissions; cohorts; course archive and instructor assignment; enrollment management; announcements; curriculum ID preservation |
| Deliverables | Admin APIs, tests, API documentation |
| Dependencies | Phase 2; cohort decision; CH-06, CH-10 |
| Priority | P1 |
| Reuse | `UserController`, `CourseController`, `AdminMetricsController`, enrollment routes, announcements table |
| Risks | Cohort model affects enrollment uniqueness and payments; pagination changes existing contracts |

### Phase 4: Installments and financial management

| Item | Detail |
|---|---|
| Tasks | Business rules; payment service and state model; plans, amounts, periods, grace; student schedules; backfill; allocation; history; balances; refunds; reconciliation; reports |
| Deliverables | Schema (Member 7), services, APIs, scheduled commands, tests |
| Dependencies | SEC-01, 09, 10 fixed; CH-07, CH-08; Paystack test credentials; cron and queue worker |
| Priority | P1 (after Phase 2; before Phase 5) |
| Reuse | `PaystackGateway`, `GatewayManager`, `payments`, verify and webhook, `Currency` |
| Risks | Existing balances must migrate without change; rounding; provider state handling; shared-hosting scheduler limits |

### Phase 5: Notices and restrictions

| Item | Detail |
|---|---|
| Tasks | Notices and management; overdue detection and notices; automatic and manual restrictions; release; history; coverage of all paid content |
| Deliverables | Restriction service, middleware, APIs, scheduled jobs, tests |
| Dependencies | Phase 4 schedules; Phase 2 audit and notifications; CH-09; scope policy |
| Priority | P2 |
| Reuse | Balance middlewares, `OUTSTANDING_BALANCE` contract, `access_locked` data, reminder column |
| Risks | Wrongly locking paid students; two lock sources during migration |

### Phase 6: Integration and stabilisation

| Item | Detail |
|---|---|
| Tasks | Student and instructor APIs (progress, grades, content, sessions, resources, quizzes), integration, payment and permission testing, performance review, regression, documentation, deployment |
| Deliverables | Verified contracts, test report, API docs, deployment runbook |
| Dependencies | Members 4, 6, 8, 9; production access |
| Priority | P2. Deliver student and instructor APIs incrementally with Member 6 rather than only at the end |
| Reuse | Existing student endpoints and certificates |
| Risks | **Quizzes and progress are large and not assigned to any of phases 2-5**; frontend build equivalence; manual deployment |

---

## 15. Risks and Outstanding Questions

### 15.1 Risks

| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| Students currently unable to pay balances | High | High | Reproduce and fix first |
| Record loss through deletion | Medium | Critical | Guard deletes now; confirm backups |
| Fresh deployment migration failure | Needs verification | High | Test on a disposable database |
| Frontend build differs from production bundle | Unknown | High | Build to a separate folder and compare |
| No backend CI | High | High | Add early in Phase 2 |
| No cron or queue worker | Unknown | High | Confirm hosting |
| Scope of quizzes and progress | High | Medium | Plan owners and dates |

### 15.2 Questions

1. Where is the official SRS and what are its requirement IDs?
2. What is a cohort: a course run with its own dates, or a group across courses?
3. Must administrators configure permissions, or are fixed role rules enough?
4. Installment rules: per course or per student; who edits; minimum first payment; late fees; grace length?
5. Which areas stay available to a restricted student, and is restriction per course or per account?
6. Refund and reversal policy, and who may issue them?
7. May instructors create, publish and price courses? Can a course have several instructors?
8. Should lesson content be public?
9. Production database engine, PHP version, `AUTH_GUARD`, config caching, cron and queue worker?
10. Is the Paystack webhook URL registered and receiving events?
11. Has any real data already been affected by deletions or unfulfilled payments?
12. Is Bulkclix still wanted?

---

## 16. Verification Activities Performed

| Activity | Purpose | Duration |
|---|---|---|
| `git status`, `git log`, `git branch`, `git tag`, `git ls-files`, `git grep` | State, history, file inventory, references | Seconds each (not individually timed) |
| Reading source: routes, bootstrap, all middleware, API controllers, models, support classes, relevant config, migrations, seeders, factory, views | Primary evidence | Inspection |
| Reading feature tests (not executed) | Coverage and assumptions | Inspection |
| Reading deployment files, CI, `.env.example`, PRDs, selected docs | Context | Inspection |
| Listing **key names only** from `backend/.env` | Check for `AUTH_GUARD` and similar; no values displayed | Seconds |
| Reading frontend services and pages | API contract check | Inspection |
| Reading framework, Sanctum and PHPUnit source in `vendor/` | Confirm guard, key casting, upload blocking, test status codes | Seconds |
| `php -v` | PHP version | Seconds |
| Reading `.phpunit.result.cache` | Earlier test outcome | Seconds |
| `php artisan route:list --json` | Route cross-check | **Exceeded 30 s and was stopped; produced no result and was not retried.** Section 7 comes from `routes/api.php`. Afterwards no PHP process remained and `git status` showed no change. |

No finding relies on a runtime execution. Runtime reproduction is recommended for SEC-01, DB-04/BUG-02 and BUG-13.

---

## 17. Tests and Operations Deliberately Not Executed

| Not executed | Reason |
|---|---|
| PHPUnit full or partial test runs | Source inspection sufficient; time limit |
| Integration, end-to-end, Playwright, Cypress, browser tests | Out of scope |
| Vitest, ESLint, TypeScript check | Frontend and long-running |
| Production or frontend build | Could overwrite the committed bundle |
| Full static analysis, security scans, dependency audit | Long-running |
| Performance benchmarks | Out of scope |
| Migrations, seeding, any database read or write | Assessment only |
| Dependency install or update | Prohibited |
| Real or test payment transactions, webhook calls | Prohibited |
| Application server start | Not required |
| Commits, pushes, branch or tag changes | Prohibited |

**Change statement:** this assessment added only `docs/implementation/PHASE_1_BACKEND_ASSESSMENT.md` to the repository. No application source, migration, database, dependency or environment configuration was changed. The pre-existing untracked files `git-history.txt` and `software-evolution-research.zip` were left untouched.
