# Phase 3: Admin Portal Backend Discovery

**Date:** 2026-12-01
**Branch:** `fix/m0-enrollment-pricing-tests` (unchanged by this work)
**Type:** Discovery. Written before any backend change
**Sources read:** `backend/app`, `backend/routes`, `backend/config/rbac.php`, all 38 migrations plus `migrations-proposed`, `backend/tests`, [Phase 3 plan](PHASE_3_ADMIN_PORTAL_IMPLEMENTATION_PLAN.md), [DB_DESIGN.md](../database/DB_DESIGN.md) (a draft, not signed off), the frontend admin pages and stores
**Not read:** the Phase 2.10 R-00 reports (restricted; nothing in this work needs them)

Phase 2 release blockers (R-00 and others) are separate. Backend implementation does not authorize production deployment.

## 1. Working tree

| Item | State |
|---|---|
| Tracked backend files changed | **None** before this work |
| Tracked frontend files changed | 11 files from the earlier Admin Dashboard UI task, plus a whitespace change in `src/services/assignments.ts` that is not ours. All preserved |
| Untracked | Admin UI files, reports, `backend/database/seeders/DemoDataSeeder.php` (local-only demo data), `git-history.txt`. All preserved |
| Baseline | Full backend suite run before any change; result in [the implementation report](PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md) |
| Local database | `backend/.env` points at `database/database.sqlite`. **No migration was run against it.** Tests use `:memory:` SQLite |

## 2. Existing functionality, by module

### 2.1 Enrolments

| Exists | Detail |
|---|---|
| Table `enrollments` | UUID id; `student_id` (FK users, **cascade**); `course_id` (FK courses, **cascade**); `payment_id` (FK payments, set null); `payment_status` enum `pending|paid|failed`; `total_price`, `amount_paid`, `balance_due` (decimal); `payment_deadline`; `access_locked`; `enrolled_at`. **Unique (student, course)** |
| Creation | Only by payment fulfilment, `PaymentController::fulfillPayment`, reached from `PaymentSettlement::settle` (browser verification and webhook). It recomputes `amount_paid` and `balance_due` from successful payments on every call |
| Student reads | `GET /api/student/enrollments`, `GET /api/enrollment-status/{course}`, balance summary, student course and dashboard controllers |
| Admin routes | `Route::apiResource('enrollments')` is registered under `admin.manage` and listed in the RBAC matrix, but **every method body is empty** (answers 200 with nothing) |
| Delete guards | `UserController::protectedRecords`, `CourseController::destroy` count enrolments, payments, certificates, submissions |

**Missing:** list, detail, search, filters, pagination, sorting, an enrolment status, any administrator write.

### 2.2 Installment plans

Nothing exists except the placeholder `InstallmentEligibilityContract` (bound to `NoInstallmentRestrictions`, always allows). An enrolment has one `payment_deadline` and one `balance_due`. There is no plan, schedule, due-date list or grace period.

### 2.3 Payments

| Exists | Detail |
|---|---|
| Table `payments` | UUID id; `student_id`, `course_id` (both **cascade**); `amount` (decimal, cast to float), `amount_minor`, `currency`; `status` enum **`pending|successful|failed`**; `payment_method`, `gateway`, `reference`, `paystack_reference`, `payment_type` (`enrollment_fee|full|balance`); `paystack_response` (json, hidden), `verify_token_hash`, `verify_token_used_at`, `payment_url` (hidden) |
| Initiation | `PaymentController::initiate`: prices on the server, locks the student first, calls the provider outside any lock, re-prices under lock (409 `BALANCE_CHANGED`) |
| Verification | `PaymentController::verify` and `WebhookController::paystack` (HMAC signature check) both call `PaymentSettlement::settle`, which asks the provider, checks amount and currency, locks, and never downgrades a confirmed payment |
| Concurrency | `StudentPaymentLock` (row lock on the student, first statement); MySQL concurrency tests in `tests/Concurrency` (not in the default run) |
| Admin read | `GET /api/payments`: at most 500 rows, optional `status`, raw student and course ids, no search, no pagination. `PaymentManagement.tsx` uses it |
| Balances | `BalanceController::summary` (student, own enrolment). Overdue = `balance_due > 0` and `payment_deadline` reached, derived on each request by `EnrollmentAccessService::isOverdue` |

**Missing:** paginated list with student and course names, filters (student, course, method, date), detail, per-student history for administrators, outstanding balances, installment overdue calculation, reconciliation, any review record. There is **no confirmation date** (only `updated_at`). There is **no `refunded` or `reversed` status**.

### 2.4 Notices and announcements

- No notice table, model or route.
- Table `announcements` exists (UUID; `course_id` **required**, cascade; `title`, `content`, `author_id` cascade) with **no model and no route**. `UserController::protectedRecords` and `CourseController::destroy` already count it as protected.
- Table `messages` is unused and out of scope.
- No notification system. Email is sent only for enrolment confirmation, administrator activation and password reset.

### 2.5 Audit log

| Exists | Detail |
|---|---|
| Table `security_audit_logs` | `event`, `actor_id/email`, `subject_id/email`, `source` (`api|console|seeder`), `ip_address`, JSON `context`, `created_at`. No foreign keys, so history survives account deletion |
| Writer | `App\Support\AuditTrail::record()` (inside the changing transaction) and `recordRefusal()`. Drops credential-like keys **at the top level only** |
| Protection | `SecurityAuditLog` model throws on `updating` and `deleting`. **Nothing at database level.** Mass `delete()`/`update()` through the query builder do not fire model events |
| Events | Only `admin.*` events about **administrator** accounts, and refused admin access under `/api/users` |
| Reader | **None.** No route lists or shows an entry |

**Missing:** target fields for non-user resources, reason, before/after values, recursive redaction, request context, events for non-admin users, enrolments, courses, plans, payments, notices, announcements and settings, and a read API.

### 2.6 Settings

| Exists | Detail |
|---|---|
| Table `settings` | key/value (`key` unique, `value` text), cached by `Setting` (`settings.all`), saved with `setValue`/`setValues` (transactional), cache cleared after commit |
| Keys in use | `platform_currency` (also legacy `currency`), `enrollment_fee`, `payment_active_gateway`, `paystack_public_key`, `paystack_secret_key`, `bulkclix_base_url`, `bulkclix_api_key` |
| Endpoints | Public `GET /api/platform-settings` (currency, supported currencies, aliases, fee). Admin `PUT /api/platform-settings/currency`, `PUT /api/platform-settings/enrollment-fee`, `GET|PUT /api/payment-gateway` (secrets write-only: the response returns `*_set` booleans) |
| Config | `config('platform.*')`, `config('payments.*')` from `.env`. The application never writes `.env` |

**Missing:** general settings (name, contact details), an installment default, any audit of the existing setting writes.

## 3. Existing database relationships that matter

```
users 1─* enrollments *─1 courses          (both cascade today; guarded in code)
users 1─* payments    *─1 courses          (both cascade today; guarded in code)
enrollments *─1 payments (payment_id, set null)
users 1─* announcements (author, cascade)  courses 1─* announcements (cascade)
courses *─1 users (instructor_id)
security_audit_logs: no foreign keys
```

`enrollments` has **no currency**: the currency comes from the course, which an administrator can edit. `courses` has `price` and `price_minor` (both maintained by `CourseController`).

A proposed migration `database/migrations-proposed/2026_11_28_000001_restrict_historical_record_deletes.php` would change the cascades to restrict. It is **not approved and not applied**, and this work does not apply it. New tables below use restrict on records that are history.

## 4. Existing API endpoints relevant here (all `auth:sanctum` + `active.enrollment` + `permission:…`)

| Area | Endpoints |
|---|---|
| Users | `GET|POST /api/users`, `GET|PUT|DELETE /api/users/{id}`, `PUT /api/users/{id}/role`, `POST /api/users/bulk-role`, `GET /api/users/{id}/enrollments`, `POST /api/users/{id}/deactivate|reactivate`, `DELETE /api/users/{id}/admin-invitation` |
| Courses | `GET /api/admin/courses[/{id}]`, `POST|PUT /api/courses[/{id}]`, `DELETE /api/courses/{id}`, `POST /api/admin/courses/{id}/curriculum` |
| Enrolments | `apiResource('enrollments')`: five empty routes |
| Payments | `GET /api/payments`; public `POST /api/payments/initiate|verify`, `POST /api/webhooks/paystack` |
| Settings | `GET|PUT /api/payment-gateway`, `PUT /api/platform-settings/currency|enrollment-fee`, public `GET /api/platform-settings` |
| Metrics | `GET /api/admin/metrics` |

Every API route must appear in `config/rbac.php` (`route_permissions`); `RbacMatrixTest` fails otherwise. New routes below are added there.

## 5. Existing security controls to preserve

`PermissionMiddleware` and the RBAC matrix; `AccountProtection::change` (administrator rules, last-admin, protected addresses); `AdminInvitations`; `LoginThrottle`, `SessionPolicy`; `StudentPaymentLock` ordering (student → intent → payment → enrolment) and "never call the provider while a lock is held"; webhook HMAC check; single-use verify token; `GatewaySettings` (database over `.env`, secrets never returned); `EnrollmentAccessService` and `CourseAccess` as the only access deciders; delete guards for users and courses; `UploadRules`; `EnsureHttps`.

New code follows these rules: no new route without `admin.manage`; every write that touches payments or enrolment balances takes `StudentPaymentLock::acquire` first and is **not** wrapped in `AccountProtection::change`; money fields are never accepted from a request.

## 6. Required schema changes

All are additive. None is applied to any database by this work except the in-memory test database. **Each needs Member 7's approval before any shared or production database runs it** (plan section 17, D-4 to D-6, D-10).

| # | Migration | Change | Existing rows |
|---|---|---|---|
| 1 | `…add_status_to_enrollments_table` | `status` string(32) default `pending`, `activated_at`, `withdrawn_at`, `completed_at`; indexes `(student_id,status)`, `(status)` | Backfill: enrolments paid in full or in part (`payment_status = paid`, or `amount_paid > 0`) → `active` (`activated_at = enrolled_at`); the rest → `pending`. No amount changes. Follows DB_DESIGN 4.2 except `suspended`, which stays with `access_locked` |
| 2 | `…add_verified_at_to_payments_table` | `verified_at` dateTime null, index; index on `created_at` | Backfill: successful rows get `updated_at` (the best existing evidence of confirmation time; labelled approximate in the contract) |
| 3 | `…create_installment_plan_tables` | `installment_plans`, `installment_plan_items`, `student_installments` | New tables |
| 4 | `…create_payment_reviews_table` | Append-only administrator review notes, FK payment **restrict** | New table |
| 5 | `…create_notices_table` | Individual and course notices | New table |
| 6 | `…extend_announcements_table` | `course_id` nullable; `audience`, `status`, `publish_at`, `expires_at`, `published_at`, `unpublished_at`. Follows DB_DESIGN section 8 | Backfill `audience=course`, `status=published`, `publish_at=created_at` |
| 7 | `…extend_security_audit_logs_table` | `target_type`, `target_id`, `reason`, index `(target_type,target_id)` | Nullable; old rows unchanged. Follows DB_DESIGN section 9 |

Not changed: `payments.status` stays an enum (`pending|successful|failed`). Adding `refunded` or `reversed` means altering the enum (a table rebuild on SQLite, an `ALTER` on MySQL) and teaching settlement to handle provider refunds. **That is not done here** and refunds are reported as unsupported.

**MySQL notes (unverified):** ordering is safe (new files sort after every existing one); UUID columns use the same `char(36)` as `courses.id`; `->change()` on `announcements.course_id` keeps its foreign key on MySQL but was only exercised on SQLite. The existing migration-order defect for a fresh MySQL install (plan 3.4) is not touched.

## 7. Design decisions and deviations from the draft database design

| Topic | Decision | Reason |
|---|---|---|
| Enrolment status values | `pending`, `active`, `withdrawn`, `completed` (no `suspended`) | A manual restriction is `access_locked`; a second suspension mechanism would conflict (plan X-5) |
| Withdrawal | `PUT status=withdrawn` with a reason. Payments and amounts are never touched. Later payments are recorded but never reactivate access | Plan X-3, PD-5 |
| Re-enrolment | Explicit `status=active` on the **same** row (DB_DESIGN 4.2), after a withdrawal | Unique pair stays |
| Administrator enrolment | Allowed with a required reason. Price is the course price; balance is recomputed from successful payments; deadline defaults to the course start. The student's account is activated unless restricted | **Assumption on PD-4**, needs the product owner |
| Delete | Allowed only when no payment, submission, certificate or paid amount is linked, and nothing was ever activated | Retention rule |
| Installment schedule | **Snapshot per enrolment** (`student_installments`). Editing a plan never changes a schedule already issued. Issuing again supersedes the old rows (kept) | Answers "how are existing enrolments affected": they are not |
| Installment balance | A schedule **never writes** `balance_due`, `amount_paid` or any payment row | `fulfillPayment` recomputes those from payments (plan X-1) |
| Paid per installment | **Derived**, not stored: successful payments in the schedule's currency are applied to installments oldest first | No cache that can drift; no allocation table needed |
| Overdue installment | Unpaid part, and today is after `due_on + grace_days` | Brief |
| Access effect of overdue installments | **None.** Existing deadline rules still decide access. `NoInstallmentRestrictions` stays bound | Automatic restriction is a separate decision (PD-9) |
| Plan statuses | `draft`, `active`, `retired` (DB_DESIGN 6.1) | |
| Payment review | A separate append-only `payment_reviews` row. The payment row is never edited by a review | "Never silently alter verified records" |
| Re-verification | An administrator may ask for a pending or failed payment to be verified again. It goes through `PaymentSettlement::settle`, so only the provider's answer changes anything | No manual confirmation |
| Notices vs announcements | Different tables, models and routes. Notices address one student or one course; announcements address everyone, all students, all instructors or one course | Brief |
| Notice protection | A notice that was ever published, or belongs to a payment or account category, cannot be deleted; it is archived | Brief |
| Audit | Extend `security_audit_logs`; recursive redaction; method and path stored in `context.request`; a builder that refuses mass update and delete | DB_DESIGN 9 |
| Database-level append-only | **Not added.** MySQL triggers need privileges many shared hosts withhold, and this is not proven for the cPanel host. A trigger script is proposed in the report for Member 7 and Member 3 | Plan S-3 |
| Settings | An allow-list of keys, validated, saved through `Setting::setValues`, audited. Secrets stay on the existing gateway endpoint and are never returned | Brief |

## 8. Dependencies between modules

```
Audit log ──────────────► used by every other module (write side)
Enrolment status ───────► Enrolment management ─► Installment schedules ─► Payment overdue and outstanding
Payments verified_at ───► Payment summary and reconciliation
Settings (installment grace default) ─► Installment plan defaults
Notices, Announcements ─► independent (audit only)
```

Implementation order (the brief's order, with the audit **writer** built first because every module calls it): audit writer → enrolments → installment plans → payments → notices → announcements → audit reader → settings.

## 9. Risks

| Level | Risk | Mitigation |
|---|---|---|
| High | A change to `fulfillPayment` or `planPayment` regresses payments | Only additive branches (status, withdrawn, `verified_at`); the whole existing payment suite is run |
| High | Withdrawal missed at one read site leaves access open | Central checks in `EnrollmentAccessService` and `CourseAccess`, plus each student-facing list; a test per site |
| High | A migration run on a shared database before approval | Documented as requiring approval; none run here; tests use `:memory:` |
| Medium | Money added across currencies | Every total is grouped by currency; tests assert it |
| Medium | Plan edited after enrolments hold its schedule | Snapshot design |
| Medium | Audit entries leak secrets through nested context | Recursive redaction and a test |
| Medium | Course price edited after a plan was written | A plan reports `reconciles`; activation and issuing refuse an unreconciled plan |
| Low | SQLite tests do not prove MySQL behaviour | Stated plainly in the report; no MySQL environment exists |

## 10. Frontend contracts required

The exact request and response shapes are in [PHASE_3_ADMIN_BACKEND_API_CONTRACTS.md](PHASE_3_ADMIN_BACKEND_API_CONTRACTS.md). Summary of what each screen needs:

| Screen | Endpoints |
|---|---|
| Enrolments | `GET /api/enrollments`, `GET /api/enrollments/{id}`, `POST /api/enrollments`, `PUT /api/enrollments/{id}`, `DELETE /api/enrollments/{id}` |
| Installment plans | `GET|POST /api/admin/installment-plans`, `GET|PUT …/{id}`, `POST …/{id}/activate|deactivate`; `GET|POST /api/enrollments/{id}/installments` |
| Payments | `GET /api/admin/payments`, `…/{id}`, `…/summary`, `…/outstanding`, `…/overdue`, `…/reconciliation`, `POST …/{id}/review|reverify`; `GET /api/users/{id}/payments` |
| Notices | `GET|POST /api/admin/notices`, `GET|PUT|DELETE …/{id}`, `POST …/{id}/publish|unpublish|archive` |
| Announcements | `GET|POST /api/admin/announcements`, `GET|PUT …/{id}`, `POST …/{id}/publish|unpublish|archive` |
| Audit log | `GET /api/admin/audit-logs`, `GET …/{id}` |
| Settings | `GET|PUT /api/admin/settings` |

The existing `GET /api/payments` response and every other existing response keep their shape.

## 11. Not in scope (stated so it is not mistaken for an omission)

Student-facing delivery of notices and announcements (reading, read receipts, notifications); cohorts; automatic restriction by overdue installment; refunds; offline payment recording; ledger tables; role and permission management; audit export. Each needs a decision or a schema the plan assigns elsewhere.
