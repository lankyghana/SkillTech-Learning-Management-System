# Phase 3: Admin Portal Backend, Implementation Report

Branch: `fix/m0-enrollment-pricing-tests`. Date: 2026-12-01.
**Status: implemented and tested on SQLite; the platform currency lock (section 16) is also tested on a scratch MySQL 8.4. Uncommitted, unstaged, unpushed, undeployed. Migrations written but not approved and not run anywhere real.**

Related documents: `PHASE_3_ADMIN_BACKEND_DISCOVERY.md` (what existed, decisions, risks), `PHASE_3_ADMIN_BACKEND_API_CONTRACTS.md` (every endpoint, field, rule and error code).

---

## 1. Summary

All seven modules are implemented, in dependency order, with focused tests.

| # | Module | State |
|---|---|---|
| 1 | Enrolment management | done |
| 2 | Installment plans | done |
| 3 | Payment management extensions | done |
| 4 | Notices | done (management only, see 9) |
| 5 | Announcements | done (management only, see 9) |
| 6 | Audit log | done (reader and instrumentation) |
| 7 | Platform settings | done |

41 new routes, 7 migrations, no new permission names (all use the existing `admin.manage`).

## 2. What an administrator can and cannot do

The design keeps the payment safety model that already existed. The things the brief said must never happen are impossible by construction, not just discouraged:

- **No manual payment confirmation.** No endpoint accepts a payment status, amount, reference or currency. The only path to `successful` is the provider's answer, applied by the existing `PaymentSettlement` (the code the webhook and browser callback use). Re-verifying a payment that is already successful is refused, and a confirmed payment is never downgraded.
- **No money from requests.** Enrolment totals come from the course price and the successful payments. Fields that would carry an amount, balance, status or currency are rejected with `422`.
- **A plan never changes a balance.** Issuing an installment schedule copies the plan into the enrolment and writes no payment and no balance. What is owed stays the enrolment's agreed total less successful payments.
- **Schedules come with the enrolment** (added later, #43): a course has at most one active plan, and a new enrolment gets its copy in the same transaction. See [PHASE_3_INSTALLMENT_SCHEDULES.md](PHASE_3_INSTALLMENT_SCHEDULES.md).
- **Plan edits do not reach existing enrolments.** Issued schedules are a copy. Editing, retiring or re-pricing a plan leaves them as they were; re-issuing replaces the current schedule and keeps the old rows as history.
- **Currencies are never combined.** Every total is one entry per currency; payments in a different currency from a schedule are ignored, not converted.
- **History is kept.** An enrolment with payments, money, submissions, certificates, a schedule or a withdrawal cannot be deleted (it is withdrawn instead). A notice that was ever published, or is about payment or the account, cannot be deleted (it is archived). Announcements and payments cannot be deleted at all. Audit entries cannot be changed or removed.

## 3. Database changes (7 migrations, **need the database owner's approval**)

All are in `backend/database/migrations/2026_12_01_10000N_*.php`, each with a header saying so. None was run against `backend/database/database.sqlite` or any real database. Verified on a scratch SQLite file (see section 6).

| # | Migration | Change | Existing data |
|---|---|---|---|
| 1 | `add_status_to_enrollments_table` | `status` (pending, active, withdrawn, completed), `activated_at`, `withdrawn_at`, `completed_at`, indexes | Enrolments paid in full or in part become `active` (`activated_at = enrolled_at`); the rest `pending`. No amount changes |
| 2 | `add_verified_at_to_payments_table` | `payments.verified_at` | Successful payments get `updated_at` as an **approximate** verification time; the rest stay empty |
| 3 | `create_installment_plan_tables` | `installment_plans`, `installment_plan_items`, `student_installments` | New tables. Foreign keys to courses and enrolments are `restrictOnDelete`; a plan's items cascade with the plan |
| 4 | `create_payment_reviews_table` | `payment_reviews` | New table, `restrictOnDelete` to payments |
| 5 | `create_notices_table` | `notices` | New table, `restrictOnDelete` to users and courses |
| 6 | `extend_announcements_table` | `course_id` nullable, `audience`, `status`, `publish_at`, `expires_at`, `published_at`, `unpublished_at` | Existing rows become `audience=course`, `status=published`, `publish_at=published_at=created_at` |
| 7 | `extend_security_audit_logs_table` | `target_type`, `target_id`, `reason` and an index | Existing rows keep these empty |

No destructive cascades were added. All seven roll back. They were written for SQLite and MySQL syntax compatibility but **only SQLite was run**.

**Order of release.** Run the migrations before, or together with, the code. The payment and access paths were written to work on either side of migrations 1 and 2 (they check that the columns exist), and course and user deletion check that the new tables exist, so deploying code first does not break students or payments. The new admin endpoints themselves need their migrations.

## 4. Endpoints the frontend can now use

Full detail, parameters and error codes are in the contracts document.

| Area | Endpoints |
|---|---|
| Enrolments | `GET/POST /api/enrollments`, `GET/PUT/DELETE /api/enrollments/{id}`, `GET/POST /api/enrollments/{id}/installments` |
| Installment plans | `GET/POST /api/admin/installment-plans`, `GET/PUT /api/admin/installment-plans/{id}`, `POST …/{id}/activate`, `POST …/{id}/deactivate` |
| Payments | `GET /api/admin/payments`, `GET /api/admin/payments/{id}`, `GET /api/admin/payments/outstanding`, `…/overdue-installments`, `…/reconciliation`, `POST …/{id}/review`, `POST …/{id}/reverify`, `GET /api/users/{id}/payments` |
| Notices | `GET/POST /api/admin/notices`, `GET/PUT/DELETE /api/admin/notices/{id}`, `POST …/{id}/publish|unpublish|archive` |
| Announcements | `GET/POST /api/admin/announcements`, `GET/PUT /api/admin/announcements/{id}`, `POST …/{id}/publish|unpublish|archive` |
| Audit log | `GET /api/admin/audit-logs`, `GET /api/admin/audit-logs/{id}`, `GET /api/admin/audit-logs/events` |
| Settings | `GET/PUT /api/admin/settings` |

Existing endpoints that were kept as they were: `GET /api/payments`, `PUT /api/payment-gateway`, `PUT /api/platform-settings/currency`, `PUT /api/platform-settings/enrollment-fee`. The last three now also write an audit entry.

## 5. Authorisation rules

- Every endpoint above is behind `auth:sanctum`, `active.enrollment` and `permission:admin.manage`. A guest gets `401`, a student or instructor `403`. Every new route has an entry in `config/rbac.php`, and the existing `RbacMatrixTest` and `RoleRefusalTest` check that a signed-out caller, a student and an instructor are refused by every one, so the new routes are covered by the project's own authorisation tests as well as by each module's tests.
- Form Requests check the role again (defence in depth).
- A deactivated or restricted account cannot get past `active.enrollment`, so it cannot use any of these endpoints with an older session.
- Students cannot see other students' data: none of these endpoints is reachable by students. Withdrawal is honoured in the existing student-facing reads (courses, dashboard, assignments, balance, certificates, access service), so a withdrawn enrolment no longer grants course access.
- Route constraints (`whereUuid`) are used where the placeholder is a UUID. One route, `GET /api/users/{id}/payments`, and the audit detail route have **no** route constraint on purpose: a constraint turns an unauthorised request into a `404` before authentication runs. The id is checked in the controller, after authorisation.
- Phase 2.6 to 2.10 controls were not weakened: `AccountProtection`, the payment lock, `StudentPaymentLock` ordering, signature verification and the existing audit events are unchanged, and their tests pass.

## 6. Tests

### What ran, on what

**Everything below ran on SQLite in memory (the project's `phpunit.xml`), except the migration check, which ran on a scratch SQLite file. No test, migration or command touched MySQL, the cPanel host, production, or `backend/database/database.sqlite`. MySQL behaviour is unverified.** Nothing was run in a browser, and no frontend test was run. Production is unverified.

| Suite | Tests | Result |
|---|---|---|
| New: `tests/Feature/Admin/EnrollmentManagementTest` | 33 | pass |
| New: `InstallmentPlanTest` | 24 | pass |
| New: `PaymentManagementTest` | 36 | pass |
| New: `NoticeManagementTest` | 20 | pass |
| New: `AnnouncementManagementTest` | 10 | pass |
| New: `AuditLogReaderTest` | 18 | pass |
| New: `SettingsManagementTest` | 12 | pass |
| New: `PlatformCurrencyLockTest` | 11 | pass |
| New: `AdminRevenueMetricsTest` | 5 | pass |
| All admin tests together | 169 | pass |
| Full backend suite, last complete run (after sections 14 and 15) | 650 | pass (6.1) |

What the new tests cover: success paths, validation, authorisation for guest, student and instructor on every endpoint, missing and malformed ids, pagination, filtering, sorting, wildcard-literal search, relationships, protected records, financial calculations (per-currency totals, installment allocation, overdue with grace), no leakage of provider data or credentials, audit entries with before and after, and regression of the student-facing behaviour.

### 6.1 Full suite

The last full run, on the finished code and after the independent-review fixes (section 14), on SQLite in memory: **650 tests, 5424 assertions, 0 failures, 0 errors**, about 1 minute (before the review fixes: 602 tests, 5080 assertions; times vary on this machine). Commands under 30 seconds were used for the per-module runs (the admin tests together take about 30 seconds). Two further full runs, with migrations removed, are described in section 14.4.

An earlier full run had **one** failure, in `AdminAuditLogTest`, which pinned "no route mentions audit". It was fixed by narrowing the test (see 6.5) and the suite was re-run in full afterwards. The suite also shows one PHPUnit deprecation notice, which was there before this work.

### 6.2 Baseline

Before any change, the full suite on this machine had 6 failures and 2 errors, all in the file-storage tests (`ProtectedMaterialTest`, `LessonFileAccessTest`), consistent with Windows file handling. They did not recur in later full runs. I made no change in that area and **do not know why they stopped failing**; treat them as an environment-dependent risk, not as fixed.

### 6.3 Migration check (scratch SQLite)

On a scratch file seeded with enrolments (paid, part-paid, unpaid), payments (successful, pending, failed), a legacy announcement and an audit row: all seven applied; statuses and backfills were as in section 3; `announcements.course_id` accepted null; row counts were unchanged; rolling back all seven restored the original schema with every row intact; applying again worked. This does **not** show the migrations behave the same on MySQL.

### 6.4 Not tested

- **True concurrency.** Re-verification and settlement rely on the existing student lock and row locks. Tests prove a repeated request is refused and nothing is counted twice, but they run on one SQLite connection, so parallel requests and MySQL row locking were not exercised.
- Performance on realistic volumes. The overdue-installment report is capped at 2000 enrolments per request (`truncated: true` says so).
- Email, queues, or any scheduled job: none were added.

### 6.5 Existing tests that were changed (2), and why

Both pinned a rule that the brief now explicitly overrides. Their purpose is kept; only the over-broad assertion was narrowed. Please review these two edits.

1. `AdminAuditLogTest::test_changes_to_ordinary_accounts_are_not_recorded_as_administrator_events` asserted the audit table was completely empty after changes to a student account. The brief requires user changes to be audited, so it now asserts that no `admin.*` event is written for them (the `user.*` events are expected).
2. `AdminAuditLogTest::test_records_cannot_be_changed_or_deleted_through_the_application` asserted no route mentions "audit". The brief requires audit endpoints, so it now asserts that every route that reaches the audit trail is read-only (`GET`/`HEAD` only).

3. After the independent review, the first of these was strengthened again: it now asserts the exact sequence of events (`user.updated`, `user.deactivated`, `user.reactivated`, `user.deleted`), not only that no `admin.*` event exists. It does not read the `target_type` column, so it passes with or without migration 100007.

## 7. Files

**Changed (existing files): 23 source and configuration files, plus one test file with two tests edited.** `app/Http/Controllers/Api/`: `BalanceController`, `CertificateController`, `CourseController` (audit; delete guard), `CurriculumController` (audit), `EnrollmentController` (student methods only; the admin methods moved), `PaymentController` (withdrawn handling in fulfilment and planning), `PaymentGatewayController` (audit), `PlatformSettingsController` (audit), `StudentAssignmentController`, `StudentCoursesController`, `StudentDashboardController`, `UserController` (audit; delete guard). `app/Models/`: `Enrollment`, `Payment`, `SecurityAuditLog`, `Setting` (`write`, `flush`). `app/Services/EnrollmentAccessService`, `app/Support/AuditTrail` (`log`), `app/Support/CourseAccess`, `app/Support/Currency` (`forCourse`), `app/Support/Payments/PaymentSettlement` (`verified_at`; one method made public), `config/rbac.php`, `routes/api.php`, and the two tests in 6.5.

**New.** `app/Http/Controllers/Api/Admin/` (8 controllers), `app/Http/Requests/Admin/` (20), `app/Http/Resources/Admin/` (6), `app/Services/Admin/` (8), `app/Support/Admin/` (5), `app/Support/Audit/` (2), `app/Support/EnrollmentStatus`, 6 models (`Announcement`, `InstallmentPlan`, `InstallmentPlanItem`, `Notice`, `PaymentReview`, `StudentInstallment`) and the trait `Concerns/HasPublication`, 7 migrations, 8 test files under `tests/Feature/Admin/`, and the three Phase 3 backend documents.

**Not touched:** `backend/public/app`, `src/services/assignments.ts` (it already showed as modified before this work began, from the earlier frontend task), `.env`, any frontend source. `backend/database/seeders/DemoDataSeeder.php` is untracked and was already in the working tree when this backend work began (see the discovery document, section 1); it was left alone.

## 8. Decisions that differ from the unsigned database design

Recorded in the discovery document, section 7; repeated here for the reviewer. No `suspended` enrolment status (account restriction already does that); installment paid amounts are calculated from payments, not stored (so they cannot drift); due dates are absolute dates, not offsets; `verified_at` follows the design's name.

## 9. Outstanding issues and what is not built

1. **Notices and announcements are managed but not delivered.** No student or instructor endpoint reads them. A test pins that a published notice does not leak into the existing student dashboard. Delivery (student inbox, instructor and course feeds, read state, unread counts) needs its own design and a decision on who sees what.
2. **No refunds.** `payments.status` has no refunded or reversed value. Adding one touches the payment state machine and needs a decision.
3. **No manual or offline payments.** Deliberate, per the brief. Money received outside Paystack cannot be recorded by an administrator; if the business needs this it needs a design and review of its own.
4. **No notification** (email or in-app) is sent when an administrator enrols, withdraws or reinstates a student, or issues a schedule.
5. **No scheduled job** moves a scheduled notice to live or expires it: phase is calculated when read, so nothing needs to run, but nothing is pushed either.
6. The overdue-installment report truncates at 2000 enrolments. Filtering by course narrows it.
7. Reconciliation compares the enrolment's recorded amount with the sum of successful payments in **every** currency, so an enrolment whose payments include another currency shows as a disagreement (flagged `mixed_currencies` when two or more currencies are involved). Since section 14 the enrolment itself counts only the course's currency, so this is now the intended way for a person to notice a foreign-currency payment.
8. `verified_at` for payments confirmed before the migration is approximate (their last update time).
9. The audit entry for an action on an administrator account exists twice (the earlier `admin.*` event and the new `user.*` event). Intentional, to leave the earlier security events unchanged.
10. A `payment.reverified` audit entry is written after the provider's answer is applied. If that second write fails, the payment is already correctly settled and the request returns an error; the `payment.reverify_requested` entry written before still records the attempt.

## 10. What the frontend needs to do

- Use `amount_minor`-style integer fields for money and the per-currency `totals` arrays. Never add amounts across currencies; show one line per currency.
- Treat notice and announcement text as **plain text**: render it escaped, never as HTML.
- Handle `409`/`422` bodies with a stable `code` (listed per endpoint in the contracts), and `422` bodies with `errors` per field.
- Show `phase` (what recipients experience now) next to `status` (what an administrator decided) for notices and announcements.
- Offer "withdraw" instead of "delete" for enrolments with records, and "archive" instead of "delete" for notices that are `protected`. The `409` bodies say which records block it.
- Do not offer any control to edit a payment, mark it paid or delete it. Offer "review" and "check with provider".
- Send a `reason` where the contract requires one (enrolment create, status change, installment issue, payment re-verify).
- Settings: only the four listed keys can be sent; credentials stay on `PUT /api/payment-gateway`.
- A student whose only enrolment is withdrawn receives `403` with `next_step: "select-course"` from existing student endpoints; handle it as the existing onboarding redirect.
- `src/services/assignments.ts` was not needed or changed.

## 11. Needs another team member's review or approval

- **Database owner (Member 7):** approve or change all seven migrations before they are run anywhere; confirm MySQL syntax and index choices; confirm the backfill rules (sections 1, 2 and 6); decide on database-level protection for the audit table (section 12).
- **Payments owner:** review `PaymentAdministration` (`reverify`) and the small additive branches in `PaymentController::fulfillPayment`, `planPayment` and `PaymentSettlement::settle`. These were the only edits to the payment path until section 16, which edits it again (the platform currency lock in `initiate()`/`planPayment()`, `EnrollmentAdministration::enrol()` and `PaidAmount`) and also needs this review.
- **Whoever owns security review:** the two edited tests in 6.5, and the decision to keep unconstrained routes for the two id-carrying read endpoints.
- **Product:** the open items in section 9, especially 1, 2 and 3.

## 12. Known security limitations

- **The audit trail is append-only in the application only.** The model and query builder refuse to update or delete, and no route can. Code that uses the database facade, a database client, or a person with database access can still alter rows. A database-level control was **not** added because the production host (cPanel, MySQL) privileges are unproven and a trigger written blind could break writes. Options for the database owner: a `BEFORE UPDATE` and `BEFORE DELETE` trigger on `security_audit_logs` that raises an error; or an application database user without `UPDATE` and `DELETE` rights on that table, with a separate user for migrations. Either needs testing on a copy of the production engine first.
- **Redaction is by key name and value shape.** Since section 14 the free-text `reason` is also redacted (payment-key and bearer-token shapes, and phrases such as `password: ...` or `api key = ...`); it keeps the rest of the sentence. A secret typed without a label or a recognisable shape would still be stored. The administrator's note on a payment review (`payment_reviews.note`) is stored as typed and is **not** redacted. Keys containing `pass`, `token`, `secret`, `signature`, `authorization`, `api key`, `credential`, `private` or `cookie`, and values shaped like payment keys or bearer tokens, are replaced. An unusual secret under an innocuous key would not be caught; new audit calls must pass identifiers and field names, not whole records. (A test found that a harmless flag named `password_changed` was redacted; it is now `sign_in_changed`.)
- **Plain text is not sanitised on the way in.** It is stored as sent; safety depends on the client escaping it.
- **Rate limiting:** only re-verify has its own throttle (`throttle:payments`). Other admin endpoints rely on the global limits.
- **The Phase 2.10 production issue (R-00) remains open and is a separate release blocker.** Nothing in this work resolves it, and nothing here authorises deployment.

## 13. Confirmation

- Nothing was committed, staged, pushed, merged, deployed or run against production.
- The current branch and unrelated work were preserved; no file outside the list in section 7 was changed.
- `backend/public/app` has no changes.

## 14. Independent review and the fixes made after it

An independent reviewer (a fresh-context code review of the whole uncommitted backend diff, run before any frontend integration) reported ten findings. I checked each against the code. **Nine were accepted and fixed; one was wrong** (the claim that the course delete guard ignores announcements: it already counts them, `CourseController` around line 320). The fixes were authorised by the project owner on 2026-12-02. Nothing was committed, staged, pushed, deployed, or run against production.

### 14.1 What was fixed

| # | Finding | Fix | Needs migration 100007? |
|---|---|---|---|
| 1 | `AuditTrail::log()` failed with "unknown column" when the code ran before migration 100007, which would have broken existing admin actions (course, user, gateway, currency changes) | `log()` checks that `target_type`, `target_id` and `reason` exist. When they do not, the same facts are kept inside `context` (`target`, `reason`) and the action goes through. The audit reader reads them back from there; filtering by target (which cannot be answered without the columns) is refused with `409 AUDIT_TARGET_UNAVAILABLE` rather than ignored, and free-text search skips the missing columns | No. Works on both sides |
| 2 | A payment settling on a withdrawn enrolment was absorbed silently | Settlement still records the money and still does not revive the enrolment or notify the student, and now writes, once per payment, a flagged `PaymentReview` (no reviewer, note starts "Received on a withdrawn enrolment.") and a `payment.received_on_withdrawn_enrollment` audit entry (payment, enrolment, course, amount, currency, student). Reconciliation has a new section `received_on_withdrawn_enrolment` that keeps listing the payment whatever an administrator decides afterwards | The flag needs 100001 (a withdrawn enrolment cannot exist without it) and 100004 (the review table; skipped when absent, the audit entry is still written) |
| 3 | Dashboard totals, trend, top courses and recent enrolments counted withdrawn enrolments | The four queries in `AdminMetricsController` use `EnrollmentStatus::exceptWithdrawn`, like every other screen | No. Without 100001 nothing can be withdrawn and the filter is a no-op |
| 4 | `enrol()` and `fulfillPayment` summed successful payments across currencies | New `App\Support\Payments\PaidAmount`: only payments in the course's currency count (the course's own, else the platform's; a payment with no currency counts as the course's; never converted). Used by both. See 14.3 | No |
| 5 | Publishing a future-dated notice or announcement froze it at once | New `wasEverLive()`. An item is locked, and a notice undeletable, only once its start time has passed (or it was unpublished after that). A scheduled item that nobody has seen stays editable and deletable. Protected notice categories are still never deleted | No. Applies once 100005/100006 exist |
| 6 | Enrolment delete ignored activation and completion | Delete is refused with `ENROLLMENT_HAS_RECORDS` (`activation_history`, `completion_history`, plus the existing `withdrawal_history`) if the enrolment was ever activated, completed or withdrawn. **Consequence:** an enrolment an administrator created is active from the first moment, so it can only be withdrawn, never deleted; only an enrolment that never took effect (pending, never activated, nothing attached) can be deleted | Applies once 100001 exists |
| 7 | The `reason` of an audit entry was stored unredacted | `Redactor::text()` redacts payment-key and bearer-token shapes and "password/secret/token/api key ... : value" phrases in the reason and keeps the rest of the sentence | No |
| 8 | `Payment::reviews()` had no tiebreaker for reviews made in the same second | `reviews()` orders by `created_at` then `id` (ids are time-ordered UUIDs). `latestReview()` already broke ties by `id` through Laravel's `latestOfMany`; it now names both columns explicitly, so the reviewer's description of that relation was partly inaccurate | No |
| 4b | A course's currency could be changed after payments existed, making earlier payments stop counting | `CourseController::update` refuses to change a course's currency once it has any enrolment or any payment (any status): `409 COURSE_CURRENCY_LOCKED` with the current `currency` and a `records` count, nothing saved, nothing audited. Saving the currency it already has, or any other field, is unaffected; an unused course can still change currency (audited). A course with no currency of its own is held to the platform currency. The check runs under a row lock on the course. Recommended by the project owner | No. Uses only existing tables |
| tests | Weak or missing tests | The audit-log test asserts the exact event sequence; settle-twice, webhook-then-reverify, failed-to-successful reverify, bulk update/delete/truncate of `PaymentReview` (now refused by `AppendOnlyBuilder`, as for audit entries), the tiebreak with same-second reviews, scheduled-item editing, delete protection, dashboard metrics and cross-currency cases. The tests for the withdrawn-enrolment flag, the dashboard metrics, the review ordering and the cross-currency cases were run with the fix disabled and failed there; the others were not mutation-checked | |

### 14.2 Files changed by the fixes

Existing: `AdminMetricsController`, `PaymentController` (`fulfillPayment`: currency-aware paid amount; flag on a withdrawn enrolment), `AuditTrail`, `Models/Payment`, `Models/PaymentReview`, `Models/Notice`, `Models/Concerns/HasPublication`, `Support/Audit/Redactor`, `Support/Audit/AppendOnlyBuilder`, `tests/Feature/AdminAuditLogTest`. New or edited under the Phase 3 files: `Support/Payments/PaidAmount`, `Support/Payments/WithdrawnEnrollmentPayment`, `Services/Admin/{EnrollmentAdministration, NoticeAdministration, PaymentReports, PublicationLifecycle}`, `Http/Controllers/Api/Admin/{AuditLogController, PaymentManagementController}`, `Http/Resources/Admin/AuditLogResource`, and the tests under `tests/Feature/Admin/`.

### 14.3 The payment-path change (finding 4), kept separate

- **Before:** `fulfillPayment` and `EnrollmentAdministration::enrol` computed the paid amount with `SUM(amount)` over every successful payment of the student for the course, in whatever currency. 1,000 USD settled a 1,000 GHS price.
- **After:** both call `PaidAmount::forCourse()`, which adds `round(amount * 100)` of successful payments in the course's currency (normalised, so `ghs` equals `GHS`; aliases from `config('platform.currency_aliases')` apply). Other currencies are skipped, not converted. If neither the course nor the platform has a currency, `enrol()` refuses with `422 CURRENCY_NOT_CONFIGURED`, and settlement uses the payment's own currency.
- **Unchanged:** the provider verification, the amount and currency checks in `PaymentSettlement::outcome` (a provider currency that differs from the payment's still marks it failed; tested), the student lock and its ordering, never downgrading a confirmed payment, the webhook signature check, and the totals for any enrolment whose payments are all in the course's currency (tested with split payments).
- **A payment in another currency that the provider confirms** is still recorded as successful (the provider did take that money) but does not pay the enrolment, and reconciliation lists the enrolment as a disagreement. It is not flagged on its own. Through the application this can only happen if a course's currency was changed after checkout was opened.
- **Course currency is now locked** once a course has enrolments or payments (row 4b above). The two follow-up items that were open here, the platform currency change and `total_revenue`, were fixed afterwards and are described in section 15.

### 14.4 Deployment order (production is updated by hand)

I removed migrations from `database/migrations` temporarily, ran the whole suite, and put them back (checksums confirmed identical, then re-checked that all seven are present). Both runs were made before the course-currency lock (4b) was added; that lock reads only `enrollments.course_id` and `payments.course_id`, which exist without any of the seven migrations, so it does not change this table, but the two runs were not repeated. Both runs are on SQLite in memory with the new code:

| Schema under the new code | Result |
|---|---|
| Migrations 1 to 6 applied, **100007 not** | Every test that exists outside the new admin tests passes. The only failures are new tests that read the `target_type`/`target_id`/`reason` columns (they read `null`: the entries were written, with the facts inside `context`) and the test that rolls 100007 back |
| **None** of the seven applied | **Every test outside `tests/Feature/Admin/` passes** (all existing student, payment, course, user, settings and audit tests). The 118 failures are all in the new admin tests, which need their tables |

What follows from that (SQLite only; MySQL was not run):

- **Safe to upload before any migration:** all changes to existing files and the existing endpoints (payment settlement and planning, student enrolment views, courses including the currency lock, curriculum, users, gateway and platform settings, dashboard metrics, audit writing). Each checks the schema it needs.
- **Safe to upload before 100007 but only if 100001 to 100006 are applied first:** the new admin endpoints. Without the tables they answer with a server error, so do not link the frontend to them yet. The audit reader and audit writing work without 100007.
- **Needs 100007 to be fully usable:** only the audit reader's target filters and target search. Everything else about auditing works without it.
- **Recommended order:** upload the code first, then apply 100001 to 100007 together, after Member 7 approves them and after a backup. The reverse order (migrate first, with the old code still live) leaves a window in which the old code inserts new enrolments without a status; the new column defaults to `pending`, so a paid enrolment would show as pending until its next payment event.
- `static` schema checks are per request under PHP-FPM, so applying a migration takes effect on the next request without restarting anything.

### 14.5 Not verified

- **MySQL, cPanel and production:** nothing in this section was run there. The new queries use plain `where`, `exists` and `like` clauses and `latestOfMany`, which MySQL supports, but that is an expectation, not a test.
- **Concurrency:** settle-twice and webhook-then-reverify were tested one after the other on one SQLite connection. Two truly parallel requests, and MySQL row locking, were not exercised. The flag on a withdrawn enrolment is written under the student's lock and is checked before it is written, so a repeat is skipped, but that was only proven sequentially.
- **Migrations:** the seven are unchanged by these fixes and still await Member 7. The check in 6.3 was not repeated because no migration changed.
- **Browser and frontend:** not run.
- **Failures that existed before the fixes:** none appeared in the final runs. The baseline's file-storage failures (6.2) did not recur and their cause remains unknown.

## 15. Platform currency lock and per-currency dashboard revenue

Both were requested by the project owner on 2026-12-02 after the review in section 14. Neither touches the payment logic, the course currency lock, the seven migrations, `backend/public/app`, or the frontend. Nothing was committed, staged, pushed or deployed.

### 15.1 `PUT /api/platform-settings/currency` is locked while legacy courses depend on it

**Rule.** A course "without its own currency" is one whose `currency` is empty or not a valid code; it is priced in the platform currency. If any such course has at least one enrolment or at least one payment (any status), a request that would change the platform currency is refused with `409 PLATFORM_CURRENCY_LOCKED`. The body has `currency` (current), `requested_currency`, `records` (`courses`, `enrollments`, `payments`, totals over all affected courses) and `courses` (up to 20, most used first: `id`, `title`, `enrollments`, `payments`). Courses with a currency of their own, and legacy courses nobody has enrolled in or paid for, do not block.

**Unchanged:** saving the currency that is already in force is allowed and does nothing (no write, no audit entry), even with affected courses; a refused request writes no setting, no audit entry and leaves the cache as it was; the administrator-only access, the 422 validation (three letters, supported list) and the audit entry for a real change are as before. The currency lock for a single course (section 14, 4b) is untouched.

**How.** One transaction does everything. It first locks the `platform_currency` settings row (`SELECT ... FOR UPDATE`, read from the table, never the cache), works out the effective platform currency, runs the check, writes the setting and the audit entry, and the cache is flushed only after the commit. A refusal throws inside the transaction, so nothing is kept. A failure writing the audit entry also undoes the setting (tested).

**Concurrency, honestly.**

- *Guaranteed:* two currency changes cannot both pass the check, because the second waits on the row lock and then sees the first's result; the check and the write cannot be separated by another currency change; no change is kept without its audit entry.
- *Not guaranteed (closed in section 16):* a payment or enrolment **already in flight** when the check runs. Creating a payment (`PaymentController::planPayment`) and enrolling a student (`EnrollmentAdministration::enrol`) do not take any lock that the currency change waits for. Example: a student's checkout is being prepared against a legacy course (currency read as GHS) while the change to USD commits; the payment is then saved with `currency = GHS` on a course that is now effectively USD. The window is a few milliseconds and needs a legacy course, a student checking out and an administrator changing the platform currency at once. The result is detectable and not silent: that payment no longer counts toward the enrolment (it is in another currency than the course's), and reconciliation lists the enrolment as a disagreement.
- *Why not closed here:* closing it means editing `planPayment` and `enrol`, which this task forbids ("do not modify unrelated payment logic"), and the row lock only serialises changes if the settings row exists; if `platform_currency` has never been saved, there is no row to lock (the application seeds it the first time the public settings are read, so in practice it exists, but that is not enforced).
- *Smallest safe fix, if you want it:* make the settings row always exist (seed `platform_currency` in a migration or on first read), and in `planPayment` and `enrol` take `Setting::query()->where('key','platform_currency')->lockForShare()->first()` inside the transaction that creates the payment or enrolment, only when the course has no currency of its own. A shared lock is held by many payments at once but makes the currency change wait for them, and makes later payments wait for the change; the existing check then sees committed rows only. About ten lines, but in the payment path, so it needs the payments owner's review and a MySQL test.
- *Tested:* the counts are read inside the transaction (a query listener records the transaction level of every count query); the setting and its audit entry succeed or fail together; a second change is judged against rows committed before it. *Not tested:* two real parallel requests (SQLite, one connection) and MySQL locking.

**Other writers.** `PUT /api/admin/settings` cannot change the platform currency (it is read-only there, tested earlier). The legacy `currency` settings key, if a database still has one, takes precedence over `platform_currency` in `Currency::platform()`; the lock takes that into account when it works out what is in force, but writing `platform_currency` would not change the effective currency in that case. This is how the application already behaved.

### 15.2 `total_revenue` is per currency

`GET /api/admin/metrics`, `metrics` object:

| Field | Meaning |
|---|---|
| `revenue_by_currency` | **new.** List, largest first, of `{ currency, total_minor, total, payments }` for successful payments, all time. Never summed across currencies. `currency` is `null` only when nothing says what a payment was in |
| `total_revenue` | **kept, now honest.** The one currency's total when exactly one currency has revenue; `0` when there are no payments; `null` when there are two or more currencies |
| `total_revenue_currency` | **new.** The currency of `total_revenue`, or `null` when it is `0` or `null` |

A payment with no currency is counted in its course's currency, and then the platform's. Currency codes are normalised, so `usd` and `USD` are one entry. Pending and failed payments are excluded as before. All other figures (`total_students`, `total_courses`, `total_enrollments`, `trend`, `top_courses`, `recent_enrollments`) are unchanged.

**Frontend compatibility.** `src/hooks/useAdminMetrics.ts` reads only `total_students` and `total_enrollments` and ignores `total_revenue` on purpose, and the dashboard tests only put it in a mock. Nothing in the frontend breaks. Any new or external client that read `total_revenue` as a number must now handle `null`, and should show `revenue_by_currency`: one line per currency, using `total_minor` for arithmetic and `total` for display. Nobody should add the lines together.

### 15.3 Tests and results

- **Focused:** `PlatformCurrencyLockTest` (11): no affected course, own-currency courses used, legacy course with an enrolment, with a payment, several affected courses with counts and ordering, saving the current currency in three spellings, a course given its own currency stops blocking, guest, student and instructor refused with and without a block, validation unchanged, check inside the transaction, change and audit kept or lost together, a second change sees earlier commits. `AdminRevenueMetricsTest` (5): no payments, one currency, several currencies, null-currency payments and case, other figures unchanged. With the lock check disabled, six of the lock tests fail.
- **Full backend suite, SQLite in memory:** **650 tests, 5424 assertions, 0 failures, 0 errors** (634 before this section). Pint passes on the changed files.
- **Deployment:** both changes use only existing tables and columns (`courses`, `enrollments`, `payments`, `settings`), so they are safe to upload before any of the seven migrations. This was reasoned from the queries, not by repeating the migration-removed runs.
- **Not verified:** MySQL, real parallel requests (above), the browser, production.

### 15.4 Remaining limitations

1. ~~The in-flight payment window in 15.1~~ closed by section 16 (needs the payments owner's review).
2. The course currency lock has the same window (a payment created between its check and its save; payment creation does not lock the course).
3. `revenue_by_currency` is all time; no date range or per-course split.
4. Payments whose course was deleted still count (their currency comes from the payment, else is `null`); in practice courses with payments cannot be deleted.
5. The platform currency lock looks at enrolments and payments only, not at notices, installment plans or other records that mention amounts (plans carry their own currency).

---

## 16. Platform currency lock for payments and enrolments

Requested 2026-12-02 to close the in-flight window left open in 15.1. Nothing was committed, staged, pushed or deployed; the seven migrations, `backend/public/app` and production were not touched.

### 16.1 The problem

A platform currency change locked the `platform_currency` settings row, but nothing else did, so a payment or an enrolment could commit while the change was checking or writing. Two further gaps made the lock useless on its own:

- **The row might not exist.** A row that is not there cannot be locked, so two changes (or a change and a payment) could pass each other.
- **The currency was read from the cache.** `Currency::platform()` reads cached settings, and a change flushes the cache only after it commits. A payment that acquired the lock just after the commit could still read the old currency and record a payment in it. A lock alone would not have fixed that, so the payment now reads the currency from the locked row.

### 16.2 What changed

| File | Change |
|---|---|
| `app/Support/Payments/PlatformCurrencyLock.php` (new) | `ensureRow()`, `shared()`, `exclusive()`, `inForce($row)` |
| `app/Http/Controllers/Api/PaymentController.php` | `initiate()` calls `ensureRow()` before its first transaction; `planPayment()` takes the shared lock and prices from the locked row |
| `app/Services/Admin/EnrollmentAdministration.php` | `enrol()` calls `ensureRow()`, then takes the shared lock after the student lock, and prices from the locked row |
| `app/Http/Controllers/Api/PlatformSettingsController.php` | `changeCurrency()` calls `ensureRow()`, then takes the exclusive lock through the same class (was an inline query) |
| `app/Support/Payments/PaidAmount.php` | optional last parameter `$platformCurrency`; when null (every existing caller) behaviour is exactly as before |
| `tests/Feature/PlatformCurrencyLockingTest.php` (new), `tests/Concurrency/PlatformCurrencyConcurrencyTest.php` (new), `tests/Concurrency/worker.php` | tests; the worker gained `change_currency`, `enrol`, `remove_currency_row`, `inspect_currency` and a `course_currency` seed option (additive) |

**Row initialisation.** `ensureRow()` inserts the row, empty, only when it is missing, with `INSERT IGNORE` so a race between two requests creates it once (the key is unique). It runs **before** a transaction opens, never inside one (an insert inside a transaction between two inserters is the classic deadlock). An empty value is what every reader already treats as "not set", so the configured default still applies and no behaviour changes; the currency is deliberately **not** seeded from the environment, which would freeze today's default into the database. If the row vanishes between `ensureRow()` and the lock, the lock call puts it back and locks it again.

**Lock order, and why it cannot deadlock.** Student, then enrolment intent, then platform currency. A currency change takes the settings row and nothing else: no student, intent, payment or enrolment lock (it only counts them with plain reads), and the audit table has no foreign keys. Payments and enrolments never take two settings rows, and nothing that holds the settings row waits for anything else, so there is no cycle. The currency lock is taken after the student and restriction checks, so an administrator who calls `initiate()` on their own account is turned away before reaching it. It is taken before any pricing read, so the currency read under it is the one in force.

**Shared and exclusive.** Payments and enrolments take it shared: they do not wait for each other (tested). A change takes it exclusive: it waits for every payment and enrolment already running, then sees their rows as committed (so it is refused with `PLATFORM_CURRENCY_LOCKED` if a legacy course now has one), and new ones wait for it and then price in the new currency.

**Payment creation, step by step.** `initiate()` plans (transaction 1), asks Paystack with no lock held, then plans again and records (transaction 2). Both take the shared lock. Transaction 2 holds it through the insert of the payment and the intent update. If the currency changed between the two, transaction 2 reads the new one, sees it differs from what was priced, and returns `409 BALANCE_CHANGED` without recording anything (existing behaviour, now reliable).

### 16.3 Left as it was

Paystack verification, settlement, webhook handling, payment idempotency, `replacePendingPayments`, the currency validation (three letters, supported list, `PLATFORM_CURRENCY_LOCKED`), the course currency lock, confirmed payment records and issued installment schedules. No conversion is introduced: `PaidAmount` still counts only payments in the course's currency. `PaymentSettlement`, `verify()` and the webhook were not edited.

### 16.4 Tests

**SQLite (cannot show waiting; shows what is locked, in what order, and what is read):** `PlatformCurrencyLockingTest`, 19 tests.

- Row initialisation: created once, empty, idempotent, changes no currency; an existing row and value are untouched; payment, enrolment and currency change each create a missing row; a row removed after `ensureRow()` is put back.
- Currency in force follows `Currency::platform()` (legacy `currency` key, stored value, configured default, none) in five cases.
- Payment is priced in the currency committed before the lock when the cache is stale; a change between planning and recording gives `409 BALANCE_CHANGED` and records nothing; a course with its own currency is unaffected and its amount unchanged.
- Enrolment counts payments in the currency committed before the lock (40 USD counted, 25 GHS not, nothing converted); still refused with `CURRENCY_NOT_CONFIGURED` when none is configured.
- Modes: payment and enrolment lock shared, change locks exclusive. Order: student, intent, currency, then pricing and the insert, in both payment transactions and in the enrolment; a change's first statement is the lock and it takes no student or intent lock.
- Rollback: a failed enrolment (audit write fails) leaves no enrolment, no student change and the row as it was; a failed change keeps the old currency and the row; a payment that cannot be recorded leaves no payment and a later change still works; a provider failure leaves no payment.
- Confirmed payments are unchanged.
- Mutation check: reverting each of the four guards (read from the cache again, no lock in payment, no lock in enrolment, shared lock in the change) makes one to three of these tests fail.

**MySQL 8.4.8, scratch instance (own data directory, port 3399, database `skilltech_concurrency_test`, stopped afterwards), real parallel processes through the real routes:** `PlatformCurrencyConcurrencyTest`, 7 tests, 54 assertions.

- A change arriving while a payment is recorded **waits** (over 0.9 s) and is then refused `409 PLATFORM_CURRENCY_LOCKED`; the currency stays, the payment stays in it, no audit entry.
- A payment arriving while a change holds the row **waits** and is priced in the **new** currency (the stale-cache case, on the real shared cache).
- The same two cases for enrolment.
- A payment and an enrolment do not wait for another payment (shared locks: under 1 s while one is held for 1.5 s).
- Row removed, then four parallel requests find it missing: exactly one row afterwards, no errors.
- Four rounds of nine simultaneous payments, enrolments and changes (USD, EUR, GHS) against six courses: every status is 200, 201 or 409, no logged error, and **every payment is in the platform currency in force at the end**; the database's deadlock counter did not move.
- Control: with the locks turned into plain reads, four of the seven fail (the waits do not happen).
- The existing `PaymentConcurrencyTest` (19 tests, 224 assertions, deadlock counter checked) still passes with the change.
- Run with `CONCURRENCY_DB_PORT=3399 CONCURRENCY_DB_DATABASE=skilltech_concurrency_test CONCURRENCY_DB_USERNAME=root CONCURRENCY_DB_PASSWORD= php vendor/bin/phpunit tests/Concurrency/PlatformCurrencyConcurrencyTest.php`. These tests are skipped without that variable, so the default suites do not need MySQL.

**Regression and full suite:** full backend suite on SQLite in memory, **669 tests, 5528 assertions, 0 failures, 0 errors** (650 before this section; 19 new), one PHPUnit deprecation notice that was there before. It had to be run with `php -d memory_limit=512M`: at the default 128 MB a single-process run stops inside the upload tests (the known limit recorded in `PHASE_3_M0_BACKEND_TEST_FIXES.md`, not caused by this change). The payment, enrolment, balance, admin and currency tests together (290) also passed with the code change before the new tests were added.

**Side observation for the database owner (not an approval):** the concurrency harness applies every migration in `database/migrations` to its scratch database, including the seven pending ones. All 45 applied without error on MySQL 8.4.8 there. That is a syntax and ordering signal only: it is not the production engine or version, it was a fresh empty database (no backfill against real rows), and it does not replace Member 7's review.

### 16.5 Remaining limitations

1. **One MySQL version on one machine, not the production host.** The cPanel server's engine and version (and whether its tables are InnoDB, which row locks need) are unverified.
2. **Other readers of the platform currency are not locked:** the quote endpoint, `BalanceController`, `EnrollmentAccessService`, the dashboards and installment issuing still read the cached currency. They show or compute and do not record a payment or an enrolment, so a stale value there is displayed, not stored.
3. **Payment confirmation** (`fulfillPayment`, webhook, `verify`, admin re-verify) does not take the lock. A confirmed payment keeps the currency it was created with, which is correct: it cannot be re-priced. And a change after creation is refused anyway, because the pending payment already exists on the legacy course.
4. **The legacy `currency` setting** is read with a plain query under the lock, not locked itself. Nothing in the application writes it; if something did, it could still change under a running payment.
5. **A payment waits for a change in progress.** The wait is one change transaction (a few counts and one write). No provider call is made while the lock is held.
6. **The course currency lock** (section 14, 4b) has its own in-flight window (payment creation does not lock the course). Not addressed here.
7. **`ensureRow()` adds one existence query** to each payment initiation, enrolment and currency change (plus the insert on first use).

### 16.6 Review needed

- **Payments owner:** `PaymentController::initiate()` and `planPayment()` (lock position, and the use of `PlatformCurrencyLock::inForce()` instead of `Currency::platform()` for the currency recorded on the payment), `EnrollmentAdministration::enrol()`, and the optional parameter on `PaidAmount`. Please confirm the lock order against the payment path, and that a shared row lock is acceptable on the production host's MySQL.
- **Database owner (Member 7):** confirm the settings table is InnoDB in production, and that creating an empty `platform_currency` row on first use is acceptable. (It can instead be created by an approved seed or migration, after which `ensureRow()` is a no-op.)
