# Phase 3: Admin Portal Functionality Audit

**Project:** SkillTech Cohort Enrollment & Management Platform
**Date:** 2026-12-07
**Type:** Audit only. No application code, schema, migration, configuration, dependency or database was changed. Nothing was staged, committed, pushed or deployed. This report is the only file written.
**Code audited:** branch `main` at `56af059`, plus the uncommitted working tree (the in-progress dashboard work: 10 modified files and 9 new entries, listed in section 1.3)
**Prepared for:** Member 5 (Admin Dashboard frontend and backend)

## How to read this report

| Tag | Meaning |
|---|---|
| **Implemented** | The code exists and I read it |
| **Tested** | An automated test covers it and passed on 2026-12-07 (runs listed in 1.2) |
| **Verified** | Seen working end to end in a running system. **Nothing in this audit is Verified**: no server, browser or real database was used (1.2) |
| **By inspection** | Concluded from reading code. Not executed |

A feature is called complete only when it is implemented **and** has test coverage for its important rules. Where a status says "Complete", read it as "complete in code and tests", not "working in production".

Line numbers refer to the files as they are on 2026-12-07. Documents under `docs/implementation/` were used only to find where to look; every claim below was checked against code. Several of those documents are out of date (section 1.4).

## Contents

1. [Executive summary](#1-executive-summary)
2. [Module-by-module assessment](#2-module-by-module-assessment)
3. [Completed functionality](#3-completed-functionality)
4. [Missing functionality](#4-missing-functionality)
5. [Broken or incomplete functionality](#5-broken-or-incomplete-functionality)
6. [Security and data integrity](#6-security-and-data-integrity)
7. [Frontend and responsive design](#7-frontend-and-responsive-design)
8. [API integration gaps](#8-api-integration-gaps)
9. [Testing gaps](#9-testing-gaps)
10. [Prioritized implementation roadmap](#10-prioritized-implementation-roadmap)
11. [Release readiness](#11-release-readiness)
12. [Financial integrity hardening, 2026-12-07](#12-financial-integrity-hardening-2026-12-07)
13. [Course pricing policy, 2026-12-07](#13-course-pricing-policy-2026-12-07)

---

## 1. Executive summary

### 1.1 Overall status

**The money core of the Admin Portal is in good shape. The rest of the portal is not finished.**

| Area | State |
|---|---|
| Enrolments, Payments, Installment plans | Built end to end (API, screens, tests). The six mandatory safeguards hold in code (section 6.1) |
| Users, Courses | Built and working, but with gaps: no deactivate/reactivate/role screens, unpaginated user list, course capacity silently ignored, curriculum save breaks links |
| Dashboard | Four figure cards, weekly chart, "Needs attention", "Recent activity", search, bell and profile menu are real. Three panels are honest placeholders. Not committed |
| Notices, Announcements | **Backend only.** No screen, and **students and instructors cannot see either**: no read route exists |
| Audit log | **Backend only** (reader API). The only screen is a four-row "Recent activity" panel on the dashboard |
| Platform settings | API exists. No settings screen. Three of the four editable settings are stored and never used |
| Cohorts | **Not implemented.** A table and a model exist. There is no route, service or screen |

### 1.2 What was run

| Check | Result |
|---|---|
| Backend: `tests/Feature/Admin` (11 files) plus `PlatformCurrencyLockingTest`, `UserDeletionTest`, `AdminAuditLogTest`, `RbacMatrixTest` | **246 tests, 2,590 assertions, all passed** (45 s). SQLite in memory, as `phpunit.xml` configures |
| Frontend: all admin tests (`pages/admin`, `components/admin`, `components/layouts`, `adminApi`, `adminMoney`) | **18 files, 254 tests, all passed** (23 s). Includes the uncommitted dashboard tests. Several React `act(...)` warnings appear in `AdminSearch.test.tsx` |
| `npx tsc --noEmit` | Clean (exit 0) |
| ESLint | **Could not run.** `eslint-plugin-jsx-a11y` is in `package.json` but not installed in `node_modules` (confirmed again) |

**Not done, and why**

- **No browser inspection.** No server was started and no database seeded: that would mean creating and migrating a database, which the brief rules out. The responsive findings in section 7 are from reading the Tailwind classes. The 390 px browser check recorded in `PHASE_3_ADMIN_FRONTEND_MONEY_INTEGRATION.md` section 7 was not repeated and is not counted as verified here.
- **No MySQL, Paystack or production access.** Everything above ran on SQLite in memory. Row locks, transaction isolation and the provider call were not exercised. The concurrency tests in `backend/tests/Concurrency` skip without `CONCURRENCY_DB_DATABASE` and were not run.
- The full backend and frontend suites were not run (the brief limits this audit to targeted checks).

### 1.3 Working-tree state

`git status`: branch `main`. Modified (10): `Dashboard.tsx`, `StatCard.tsx`, `AdminHeader.tsx`, `adminNavigation.ts`, `Modal.tsx`, `adminApi.ts`, `types/adminApi.ts`, two test files, one doc. New, untracked (9 entries): `AdminNotifications.tsx`, `useAdminAlerts.ts`, the folder `components/admin/dashboard/` (4 panels and `dashboardFigures.ts`), two tests, two R-00 documents, `git-history.txt`. **None of this is committed.** It was preserved untouched.

### 1.4 Documents that are out of date

| Document | Says | Code says |
|---|---|---|
| `PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md`, `PHASE_3_ADMIN_FRONTEND_MONEY_INTEGRATION.md` | "Uncommitted, unstaged, unpushed" | Committed and merged into `main` (`f89e45f`, `f3099f6`, `6fac076`, `7026ecf`, `f7d22c7`, `c640b30`, migrations in `29c4f83`; `main` contains them) |
| `PHASE_3_ADMIN_FRONTEND_MONEY_INTEGRATION.md` section 8, `PHASE_3_ADMIN_DASHBOARD_FRONTEND_IMPLEMENTATION.md` | Dashboard has no weekly chart, "Confirmed" and "Overdue" say "Not available yet" | The working tree has all of them wired up (uncommitted) |
| `PHASE_3_ADMIN_PORTAL_IMPLEMENTATION_PLAN.md` section 3 | Plan baseline at `a8bd010` | Much has changed since: cohorts, instructor assignments, restrictions, payment allocations, quiz tables migrations exist |
| The built bundle `backend/public/app` | Docs say it lacks Phase 3 | It **contains** the money screens (`EnrollmentDetail`, `InstallmentPlans`, `PaymentDetail` chunks, `api/enrollments` calls). It does **not** contain the in-progress dashboard ("Collections by week" and "Needs attention" are absent) |

### 1.5 Five most important findings

1. **Notices and announcements reach nobody.** The admin API publishes them. No student or instructor route reads them, and a test pins that absence (`NoticeManagementTest::test_notices_are_not_shown_through_any_student_endpoint_yet`). Publishing is currently a status change that has no effect on anyone.
2. **Four modules have no screen:** Notices, Announcements, Audit log, Settings. Their sidebar entries are disabled with "Soon" (`adminNavigation.ts:44-46, 62`). Cohorts have neither screen nor API.
3. **A course's currency and price could change while a payment was being started.** Payment initiation, enrolment and settlement read the course without locking it. *Addressed on 2026-12-07 by a shared course lock (section 12); verified on a local MySQL 8.4.8, not on production's database.* **Correction:** this item first said a price change "silently re-prices existing enrolments at their next payment". That was wrong. An existing enrolment keeps the `total_price` stored when it was created (section 12.2, F-5). The real price exposure is a payment started before an edit and confirmed after it, for a student with no enrolment yet. *Decided and implemented the same day by Member 5, because Member 1 was unavailable (section 13); not deployed.*
4. **User lifecycle actions have no screen.** Deactivate, reactivate, role change and withdrawing an invitation exist in the API with good protections, but the new Users and User detail pages offer only Edit and Delete. Role change exists only on the older Students page.
5. **The user list is not paginated on the server.** `GET /api/users` returns every account, with every field, on every Users page load and on every search keystroke (`UserController.php:47`). Filtering and paging happen in the browser.

### 1.6 Decision

**Partially Ready** (section 11). The three money modules are ready for independent review. The portal as a whole is not ready for staging, and nothing here is ready for production.

---

## 2. Module-by-module assessment

Statuses: Complete, Partially Complete, Not Implemented, Broken, Requires Verification. Every "Responsive Status" is **by inspection** (section 7), so most read "Requires Verification".

| Module | Frontend Status | Backend Status | API Integration | Tests | Responsive Status | Overall Status |
|---|---|---|---|---|---|---|
| **Dashboard** (cards, chart, panels, search, bell, profile) | Partially Complete (3 of 7 panels are placeholders) | Partially Complete (no dashboard endpoint; composed from 5 existing ones) | Partially Complete (real data; ~14 requests per load) | Partially Complete (22 + 10 + 8 tests cover the cards, chart, attention and activity panels and the placeholders; no test of the request count or of the bell and panel sharing one fetch) | Requires Verification | **Partially Complete**, uncommitted |
| **A. Users** | Partially Complete (list, detail, create, edit, delete; no deactivate, reactivate, role, invitation screens) | Partially Complete (rich rules; list unpaginated; delete gap) | Partially Complete (works; raw arrays; client paging) | Partially Complete (backend good; deactivate and role are untested from the UI) | Requires Verification (modal forms not responsive) | **Partially Complete** |
| **B1. Courses** | Partially Complete (list, form, instructors dialog, curriculum) | Partially Complete (capacity ignored; curriculum save breaks links; no price guard) | Partially Complete (`max_students` and `instructor_id` sent and dropped) | Partially Complete (list and dialog tested; the create/edit form is not; the currency lock has two backend tests in `EnrollmentManagementTest`, none for price changes) | Requires Verification | **Partially Complete** |
| **B2. Cohorts** | Not Implemented | Not Implemented (migrations and model only) | Not Implemented | Not Implemented | n/a | **Not Implemented** |
| **C. Enrolments** | Complete | Complete | Complete | Complete | Requires Verification | **Complete** (code and tests; see note 1) |
| **D. Payments** | Complete | Complete | Complete | Complete | Requires Verification | **Complete** (code and tests; see note 2) |
| **E. Installment plans** | Complete | Complete | Complete | Complete | Requires Verification | **Complete** (code and tests; see note 3) |
| **F. Notices** | Not Implemented | Partially Complete (management API complete; no delivery to anyone) | Not Implemented (no client call) | Partially Complete (24 backend tests, no frontend) | n/a | **Partially Complete** (backend only) |
| **G. Announcements** | Not Implemented | Partially Complete (same) | Not Implemented | Partially Complete (10 backend tests, no frontend) | n/a | **Partially Complete** (backend only) |
| **H. Audit log** | Partially Complete (4-row panel only; no page, search, filters or detail) | Complete (reader) | Partially Complete (one call, `per_page: 4`) | Partially Complete (18 backend tests; the dashboard panel is covered by 2 tests in `Dashboard.test.tsx`; no page) | Requires Verification | **Partially Complete** |
| **I. Platform settings** | Partially Complete (currency, fee, gateway on one older page; nothing for `/api/admin/settings`) | Partially Complete (allow-list works; 3 of 4 settings have no consumer) | Partially Complete | Complete for the API (12 + 11 tests); none for the page | Requires Verification | **Partially Complete** |

**Notes**

1. Enrolments: 33 backend and 25 frontend tests. Two open design questions (6.4): enrolling without payment activates the account, and capacity is never enforced.
2. Payments: "Check with provider" was never run against Paystack or a mock Paystack end to end. The tests use a fake gateway. The dashboard "Confirmed" figure counts by the day a payment was **started** (`PaymentQuery.php:66-71`, `created_at`), not the day it was confirmed.
3. Installment plans: issued schedules are informational only. Overdue installments do not restrict access (`AppServiceProvider.php:37` binds `NoInstallmentRestrictions`).

---

## 3. Completed functionality

Implemented and tested. **Not verified** in a running system.

### Dashboard
- **Statistic cards.** "Confirmed" (this month against the same days last month, per currency), "Students" (every student account), "Enrolments" (every enrolment except failed and withdrawn), "Overdue" (balances past their payment deadline, per currency). Each has loading, error and ready states and a retry. `Dashboard.tsx:35-43, 86-102`, `StatCard.tsx`, `dashboardFigures.ts:78-127`.
- **Currency handling.** Every money figure is one line per currency. The weekly chart shows only the largest currency and says "Other currencies are not shown here" (`CollectionsPanel.tsx`). `total_revenue` from `/api/admin/metrics` is deliberately ignored (`useAdminMetrics.ts`), and the API itself returns `null` for it when more than one currency exists (`AdminMetricsController.php:37-41`).
- **Collections by week.** Seven requests, one per ISO week, each reading the `totals` of `/api/admin/payments`. Has loading, error, empty and "this week is still in progress" states.
- **Needs attention** and the bell. Live counts of overdue installments and reconciliation mismatches, each linking to the page that fixes it. Nothing is stored or "marked read", and the code says so.
- **Recent activity.** The four newest audit entries, from `GET /api/admin/audit-logs`.
- **Search.** Users only (name and email), debounced 300 ms, two-character minimum, aborts stale requests, Ctrl/Cmd K, keyboard selection, ARIA combobox.
- **Profile menu.** Name, email, Help center, Log out. Closes on outside click and Escape.
- **Shell.** One navigation list for desktop and drawer. Mobile drawer with focus trap, Escape and scroll lock. `AdminRoute` guard.

### A. Users
- List with role and status filters, search, client-side paging (10 per page); links from the top-bar search (`?search=`) and the dashboard (`?add=user`).
- Detail page: profile, phone, bio, enrolments with course titles.
- Create and edit (`UserFormModal.tsx`). **Bio is preserved**: the form starts from the saved bio, where the old page sent an empty one.
- Delete, refused with `409 USER_HAS_RECORDS` and a plain explanation when academic or financial records exist (`UserController.php:240-290`). Cannot delete yourself.
- Administrator protection (backend, 593-line controller, many tests): administrator role only through an emailed activation; protected addresses; the last active administrator cannot be removed; refusals are audited; sessions end on demotion, deactivation or password change; deactivation keeps another restriction in place.
- User changes are audited with before and after values, and a password is recorded as "changed", never as a value (`UserController.php:192-210`).

### B1. Courses
- List with status filter, search, per-row current instructors and period, price in the course's own currency.
- Create and edit; thumbnail upload; currency select.
- **Currency lock**: a course's currency cannot change once it has any enrolment or payment (`CourseController.php:341-360`, `409 COURSE_CURRENCY_LOCKED`), checked under a row lock on the course.
- **Deletion restrictions**: blocked by announcements, messages, enrolments, payments, certificates, installment plans, notices, submissions (`CourseController.php:366-395`).
- Instructor assignment with teaching periods, overlap checks, end-dating, never deletion (`InstructorAssignments.php`, `CourseInstructorsDialog.tsx`, 24 + 8 tests).
- Curriculum editor.

### C. Enrolments
- Paged, sorted, filtered list (search, status, balance, access, course, dates). Detail with payments and the installment schedule. All in the **course's** currency.
- Enrol a student: takes the student's payment lock and a shared platform-currency lock; refuses non-students, restricted accounts, unpublished courses, duplicates and withdrawn enrolments (`EnrollmentAdministration.php:42-144`). No amount is accepted from the client.
- Status changes only along allowed moves (pending→withdrawn; active→withdrawn or completed; withdrawn→active), each with a reason, in an audited transaction (`:146-211`).
- Deletion refused as soon as any payment, submission, certificate, schedule, paid amount or history exists (`:218-275`).
- Withdrawn enrolments keep their money and are excluded from "outstanding"; a payment that settles after withdrawal is recorded and flagged for review.

### D. Payments
- Four tabs: all payments (per-currency totals over the **whole** filtered set), outstanding balances, overdue installments, reconciliation.
- Payment detail with review notes. **Review** adds an append-only note or flag; it never touches the payment (`PaymentAdministration.php`).
- **Reverify** asks Paystack again for a payment that is not confirmed. The answer is applied by the same `PaymentSettlement` code the webhook uses, so amount and currency checks and row locks are identical. A confirmed payment is refused (`409 ALREADY_SUCCESSFUL`); the attempt is audited before the provider is called.
- Currency separation is enforced in totals, outstanding, overdue and reconciliation (`PaymentQuery.php:94-117`, `PaymentReports.php`).

### E. Installment plans
- List, create, edit, activate, retire (never delete). Editor splits evenly, shows what is left to allocate, requires 2 to 24 items, strictly increasing dates, a total equal to the course fee, in the course's currency (`InstallmentPlans.php:290-327`).
- **Issued schedules never change when a plan is edited**: issuing copies the items, and editing a plan rewrites only plan rows and bumps its version (`:93-137`). Re-issuing supersedes the old rows and keeps them as history (`:240-256`).
- Grace days per plan, default from settings (`SettingsRegistry::defaultGraceDays`). An installment is overdue after due date plus grace.
- A plan that no longer adds up to its course's fee cannot be activated or issued (`PLAN_OUT_OF_SYNC`).

### F, G. Notices and announcements (backend)
Create, edit (full edit while draft or merely scheduled; only the expiry once ever live), publish, unpublish, archive, schedule (`publish_at`, `expires_at`), audience rules, validation and audit (`PublicationLifecycle.php`). Notices have a guarded delete (unpublished informational drafts only). Announcements cannot be deleted at all.

### H. Audit log (backend)
Paged, filtered (event, category, actor, subject, target, source, dates, text), sorted, with a detail endpoint and an event-name list. Credential-like keys are redacted on write and again on read. No route writes, edits or deletes an entry (`routes/api.php:249-252`). Rows are protected in code against `update`/`delete`/`truncate` (`AppendOnlyBuilder.php`, `SecurityAuditLog.php`).

### I. Platform settings (backend)
`GET/PUT /api/admin/settings` with a four-key allow-list; unknown keys are refused; never touches `.env`; each change is audited with before and after (`SettingsController.php`, `SettingsRegistry.php`). Platform currency and enrolment fee have their own endpoints, are audited, and the currency change is locked (6.3).

---

## 4. Missing functionality

| # | Missing | Evidence |
|---|---|---|
| M-1 | **Notices screen** (list, compose, schedule, publish, withdraw) | `adminNavigation.ts:44` has no `path`; no page or `adminApi` call |
| M-2 | **Announcements screen** | `adminNavigation.ts:45`; same |
| M-3 | **Student and instructor access to notices and announcements** (read routes, screens, unread state) | No route outside `/admin/...` mentions either; `PublicationLifecycle.php` doc comment: "Nothing here delivers anything"; test pins it |
| M-4 | **Audit log screen** (filters, search, detail, target and reason) | `adminNavigation.ts:46`; the API supports all of it |
| M-5 | **Settings screen** for `/api/admin/settings` | `adminNavigation.ts:62`; no client call |
| M-6 | **Cohorts**: list, create, edit, assign courses, enrolment by cohort, cohort payments | `Cohort` model and three migrations exist; `grep -i cohort backend/routes backend/app/Http` finds nothing |
| M-7 | **User deactivate, reactivate, role change and "cancel invitation" in the new Users screens** | API routes exist (`routes/api.php:196-202`); `grep` shows no call to `deactivate`, `reactivate` or `admin-invitation` anywhere in `src/`; `/role` and `bulk-role` are used only by the older `StudentManagement.tsx` |
| M-8 | **Apply or lift a manual access restriction** | The `restrictions` table, model and `access=restricted` filter exist; no admin route writes a restriction |
| M-9 | **Course capacity enforcement and editing** | `max_students` is validated on create only (`CourseController.php:121`) and read nowhere else except the instructor view; never checked when enrolling |
| M-10 | **Enforcement of overdue installments** | `AppServiceProvider.php:37` binds `NoInstallmentRestrictions`; schedules are informational |
| M-11 | **Server-side pagination, filtering and sorting for users and courses** | `UserController::index` and `CourseController::index` return everything |
| M-12 | **Dashboard panels**: "Waiting for you", "Cohort payments", "Next reminder run" | `Dashboard.tsx:109-126` (placeholders with explanations) |
| M-13 | Payment reminders, CSV export of payments | No reminder command, queue job or export route; the old export button was removed. (A scheduled notice needs no job: whether it is live is worked out from its dates when read) |
| M-14 | Admin profile page and change-password for the signed-in administrator | The profile menu has only Help center and Log out |
| M-15 | A reason for user-lifecycle actions (role change, deactivate, delete) | Enrolment and payment actions require a 3 to 500 character reason; user actions use `confirm()` and record none |

---

## 5. Broken or incomplete functionality

| # | What | Evidence | Effect |
|---|---|---|---|
| B-1 | **Editing a course's capacity does nothing.** The form sends `max_students`; the update endpoint does not validate or save it | `CreateEditCourse.tsx:152`; `CourseController.php:234-248` | An administrator thinks the cap was saved. It was ignored. (It is also never enforced: M-9) |
| B-2 | **`instructor_id` is sent and ignored on every course save** | `CreateEditCourse.tsx:142` | Harmless but misleading. Instructors are assigned in the dialog |
| B-3 | **Saving a curriculum silently severs links.** `$course->modules()->delete()` then recreates modules and lessons with new UUIDs. `course_sessions.module_id` and `quizzes.module_id` are `ON DELETE SET NULL` | `CurriculumController.php:113`; `2026_12_07_000002_create_quiz_tables.php:28`; `2025_11_21_040219_create_course_sessions_table.php:25` | Every curriculum save detaches sessions and quizzes from their module. By inspection; no test |
| B-4 | **Deleting an instructor assigned as a co-instructor ends in a database error, not the friendly 409.** `protectedRecords()` does not count `course_instructors`, `restrictions`, `quizzes.created_by` or `quiz_attempts.student_id`, whose foreign keys are `RESTRICT` | `UserController.php:395-428`; `2026_12_05_000003...:19`; `2026_12_06_000001...:22`; `2026_12_07_000002...:29, 80`; `UserDeletionTest` has no such case | The request reaches `$locked->delete()` and the database refuses: an unhandled exception (500). Nothing is lost. By inspection; not executed |
| B-5 | **The Users search matches `name` and `email` only**, the Users page filter also `full_name`. Typing a student's full name in the top bar can find nobody | `UserController.php:41-44`; `UserManagement.tsx` (client-side `full_name` match) | Inconsistent results between the top-bar search and the page |
| B-6 | **"Confirmed" counts payments by the day they were started.** A payment started on 30 November and confirmed on 1 December is counted in November | `PaymentQuery.php:66-71`; the chart footnote says so, the card hint does not | Month figures can shift between months. `verified_at` exists but the filter does not use it |
| B-7 | **`total_courses` counts `status = 'published'` only** while the rest of the code treats a course as published if `published` **or** `status` says so | `AdminMetricsController.php:25`; `EnrollmentAdministration.php:65` | Counts can disagree. The dashboard no longer shows it, but the API still returns it |
| B-8 | **`GET /api/platform-settings` is public and writes** a setting (and, when no env currency is set, takes the first course's currency as the platform currency) | `PlatformSettingsController.php:29-43` | A public read that mutates configuration |
| B-9 | **Revenue totals use the decimal `amount` column** (`SUM(payments.amount)` rounded) while every other report uses `COALESCE(amount_minor, …)` | `AdminMetricsController.php:144, 155` | Two sources for one number. No longer shown on the dashboard |
| B-10 | **ESLint cannot run** (missing plugin). The Avatar warning noted in an earlier report may still exist | `node_modules/eslint-plugin-jsx-a11y` absent | `npm run lint` fails before checking anything |

---

## 6. Security and data integrity

### 6.1 The six mandatory safeguards

| Rule | Verdict | How it is enforced, and the limit |
|---|---|---|
| 1. No manual payment confirmation | **Holds** | No endpoint accepts a payment status, amount, reference or currency. The status becomes `successful` only inside `PaymentSettlement::settle` (`PaymentSettlement.php:58-86`), reached by the webhook, the browser callback and "Reverify". No frontend control marks a payment paid (grep; the page text says so). **Limit:** enforced by the absence of routes, not by the model. `Payment` has no `updating` guard, so any future route or script could change a confirmed payment |
| 2. Confirmed payments cannot be edited | **Holds at the route level** | Reverify refuses a successful payment (`PaymentAdministration.php`, `ALREADY_SUCCESSFUL`); tested, including the downgrade case. Same limit as rule 1. A review note is a separate append-only table (`PaymentReview`, guarded in code) |
| 3. Editing a plan does not change issued schedules | **Holds** | `InstallmentPlans.php:93-137` writes only plan rows; issuing copies items (`:244-256`). Tested (`InstallmentPlanTest`) |
| 4. Totals never combine currencies | **Holds in the admin reports and dashboard** | Totals, outstanding, overdue, reconciliation and `/api/admin/metrics` revenue each return one entry per currency; the dashboard ignores the legacy single `total_revenue` (`null` when more than one currency exists, `AdminMetricsController.php:37-41`). The reconciliation query sums `amount` across currencies per enrolment but flags `mixed_currencies` instead of presenting it as a total (`PaymentReports.php:163-182`). See 6.3 for the currency-lock edge cases |
| 5. Protected records cannot be deleted | **Holds, with gap B-4** | Enrolments, users, courses, notices, plans, announcements and payments are all guarded with explanations. The user check is incomplete for the newest tables. At database level the 2026-12-04 `restrict_historical_record_deletes` migration is what makes this unconditional, and it is **not confirmed as applied anywhere** |
| 6. Audit entries cannot be edited or deleted through application routes | **Holds** | No route writes the audit table (`routes/api.php:249-252`; `AdminAuditLogTest`). Model events and `AppendOnlyBuilder` refuse update, delete, truncate. **Limit:** this is an application control. `DB::table('security_audit_logs')->delete()`, a database client or an administrator with database access can still alter history. No database-level protection (trigger, revoked privilege, separate sink) is in the repository |

### 6.2 Findings: money and data integrity

| # | Severity | Finding | Evidence |
|---|---|---|---|
| S-1 | High (low likelihood) | **Course currency and price are not protected from a payment that is being started.** The lock-and-count that guards `COURSE_CURRENCY_LOCKED` runs under a row lock on the course. Payment initiation reads the course **without** locking it (`PaymentController.php:327`) and holds only the student and platform-currency locks. A payment that reads the old currency and commits just after the count leaves a payment in a currency the course no longer has. `PaidAmount` counts only payments in the course's currency, so the student's balance would stop reflecting it. Same window applies to enrolling | `CourseController.php:305-329, 341-360`; `PaymentController.php:254, 327`; By inspection. **Addressed 2026-12-07: section 12.** |
| S-2 | ~~High~~ **Corrected: Medium, policy decision** | **Withdrawn as first written.** This row said a price edit re-prices existing enrolments at their next payment. It does not: `fulfillPayment` keeps the enrolment's stored `total_price` when it is set (`PaymentController.php:638-640`). What is true: (1) the price edit is unguarded (`CourseController.php:296-303`); (2) it makes an installment plan for the course stop reconciling (`PLAN_OUT_OF_SYNC`, `PLAN_FEE_MISMATCH`) until the plan is edited; (3) a payment started before an edit and confirmed after it, for a student without an enrolment, creates the enrolment at the new price and leaves the difference owing; (4) an enrolment whose stored total is 0 would be settled as paid in full. **Items 3 and 4 fixed in code, section 13** (decision by Member 5, Member 1 being unavailable). Items 1 and 2 are accepted behaviour under that policy | `PHASE_3_COURSE_PRICING_POLICY_DECISION.md`; sections 12.2, 13 |
| S-3 | Medium | **`GET /api/users` returns every account with every column, unpaginated**, on each Users page load, each detail page that needs a list, and each top-bar search after the debounce. Admin-only, but it grows without bound and returns bios and phone numbers each time | `UserController.php:24-50`; `useAdminUsers.ts`, `useUserSearch.ts` |
| S-4 | Medium | **User delete can end in a database error** (B-4) | above |
| S-5 | Medium | **Enrolling a student creates an active enrolment and activates the account without any payment**, and with no payment deadline unless the course start is in the future (`EnrollmentAdministration.php:98, 118-120`). The student then has course access indefinitely at a balance. A reason and an audit entry are required, but whether an administrator may grant unpaid access, and whether a deadline must be set, is a product decision | By inspection; decision for Member 1 |
| S-6 | Medium | **Audit trail protection is application-level only** (rule 6 limit) | above |
| S-7 | Low | **Refusal records are best-effort.** `AuditTrail::recordRefusal` swallows write failures by design (`AuditTrail.php:136-147`), so a refused administrator action can go unrecorded if the table is unavailable. A reasonable trade-off, worth knowing | `AuditTrail.php` |
| S-8 | Low | **User lifecycle changes carry no reason** (M-15), so the audit trail cannot say why an account was deactivated or its role changed | `UserController.php` |
| S-9 | Low | **Admin can set another user's password without a reason or a second step** (`UserController.php:130-217`). Existing protections (strong-password rule for administrators, protected addresses, session end, audit) are real. Worth a conscious decision | By inspection |
| S-10 | Low | **Redaction is key-name based** (`/pass|token|secret|signature|authorization/i`). Free-text reasons are redacted by `Redactor::text`; a value stored under an innocently named key is not | `AuditTrail.php:26` |
| S-11 | Low | **Settings with no consumer.** `platform_name`, `support_email`, `support_phone` are stored and audited, and nothing reads them. Only `default_installment_grace_days` is used (`InstallmentPlans.php:62`) | `SettingsRegistry.php`; grep |

### 6.3 The currency-lock concurrency implementation

What exists: a shared/exclusive lock on the `platform_currency` settings row (`PlatformCurrencyLock.php`). Payment initiation (`PaymentController.php:254`) and administrator enrolment (`EnrollmentAdministration.php:61`) take it shared; a platform currency change takes it exclusive and refuses while any course **without its own currency** has an enrolment or payment (`PlatformSettingsController.php:132-204`, `409 PLATFORM_CURRENCY_LOCKED`). Lock order is documented (student, intent, currency). It is tested in 11 feature tests (SQLite, single connection) and 7 MySQL concurrency tests that were reported as passing on a scratch MySQL 8.4 (not re-run for this audit).

Remaining concerns, in order of importance:

1. **The lock protected only the platform currency** (when this audit was written). It did not cover a **course's** own currency or price (S-1). *Addressed 2026-12-07: section 12.* Courses with their own currency are the common case in a multi-currency setup.
2. **Two keys for one setting.** `Currency::platform()` and `PlatformCurrencyLock::inForce()` prefer a legacy `currency` key over `platform_currency` (`Currency.php:60`; `PlatformCurrencyLock.php:95-98`). The change endpoint writes only `platform_currency`. On a database that still has a non-empty `currency` row, "changing" the currency is recorded, audited and displayed, but the value in force does not change. Not covered by a test. Whether production has that row is unknown.
3. **A public read writes the locked row.** `PlatformSettingsController::show` (`:41`) calls `Setting::setValue('platform_currency', …)` outside any lock when the value is empty. It can wait on, or race with, an in-progress exclusive change. It is also reachable unauthenticated.
4. **Not examined:** a payment settled by the webhook or "Reverify" after its course's currency changed between initiation and settlement. I did not trace what `PaymentSettlement` compares the provider's currency against in that case; there is no test for it.
5. **SQLite cannot show any of this.** `lockForUpdate` and `sharedLock` are no-ops there. The MySQL concurrency tests are the only evidence and they are opt-in (skipped by default, not part of CI).
6. **The lock row is created lazily** (`ensureRow`) outside a transaction. That is correct and tested, but it makes the first payment or currency change on a new database a write.
7. **`Course` creation uses `Currency::platform()`** which throws `RuntimeException` when nothing is configured (`CourseController.php:130`): a 500 where a validation message belongs.

### 6.4 Authorization

- Every `/admin`, `/users`, `/enrollments`, `/payments` route sits under `permission:admin.manage` (`routes/api.php:185-279`) and has an entry in `config/rbac.php`; `RbacMatrixTest` and `RoleRefusalTest` pass (included in the 246-test run). Controllers also check `isAdmin()` inline, and the form requests check again.
- Two intentional exceptions to route constraints (`GET /users/{id}/payments`, audit log detail) are checked in the controller so an unauthorised caller gets 401/403 before a 404.
- **Gap:** the older controllers (`UserController`, `CourseController`, `PaymentController`, `PlatformSettingsController`, `AdminMetricsController`) use inline `isAdmin()` and inline validation, contrary to `docs/DEVELOPMENT.md` (policies, form requests, controllers under 200 lines). `UserController` is 593 lines, `PaymentController` 764, `CourseController` 447.
- **Frontend guard is navigation only** (`AdminRoute.tsx`). Correct as long as the server enforces, and it does.

---

## 7. Frontend and responsive design

Method: reading Tailwind classes and component structure. **No width was rendered.** Treat every item as a hypothesis to check in a browser.

### 7.1 Breakpoint behaviour (by inspection)

| Width | Sidebar and header | Content |
|---|---|---|
| 1440 px | Fixed 236 px sidebar (`AdminLayout.tsx`, `lg:block`); full header with search, bell, name and email | Dashboard: 4-up cards at `xl`, three-column panel rows at `xl` (`Dashboard.tsx:105, 117`) |
| 1024 px | Sidebar visible (`lg` starts at 1024) | Content is about 740 px wide after the sidebar. Tables with a 900 px minimum (`AllPaymentsView` 900, `CourseManagement` 920) scroll sideways inside their card. Cards at 2-up |
| 768 px | No sidebar; menu button and drawer (`lg:hidden`) | Cards 2-up; tables scroll sideways inside their card |
| 390 px | Drawer; header holds menu, search, bell, avatar. Name and email hidden below `md` | Cards 1-up; every table scrolls sideways |
| 320 px | Header content is about 280 px: a 44 px menu button, 44 px bell, 44 px avatar and gaps leave roughly 115 px for search | Same as 390 px, tighter |

### 7.2 Specific issues

| # | Issue | Where |
|---|---|---|
| R-1 | **Create and edit user modal is not responsive**: `grid grid-cols-2` with no mobile fallback gives two 130 px columns at 320 px, and the modal is not an accessible dialog (no role, no focus trap, no Escape, no scroll lock) | `UserFormModal.tsx:82, 99` |
| R-2 | The older Students page has the same two-column grid in its profile modal | `StudentManagement.tsx:295` |
| R-3 | Two modal systems and four visual styles in one portal: `AdminDialog` (new, accessible), `Modal` (shared UI, modified in the working tree), `UserFormModal` and `StudentManagement` (hand-rolled). Pages built before the redesign (`CreateEditCourse`, `CourseCurriculum`, `ScheduleManagement`, `CertificateManagement`, `PaymentGatewaySettings`, `StudentManagement`) still use `Card`, `glass-panel` and `rounded-2xl` styling | various |
| R-4 | **Tables are scroll containers, not responsive layouts.** At 390 px a user must scroll sideways to reach the action column ("Manage", "Edit/Instructors/Curriculum/Delete" on courses: four actions in one row) | all list pages |
| R-5 | Destructive actions use `window.confirm()` (delete user, delete course, change role) while payment and enrolment actions use a reason dialog | `UserDetail.tsx:111`, `CourseManagement.tsx:82`, `StudentManagement.tsx:77, 131` |
| R-6 | Currency select on the course form stays editable when the course has enrolments or payments; the server refuses (409) and the message appears as a banner at the top, away from the field | `CreateEditCourse.tsx:218-235` |
| R-7 | The dashboard loads about **14 requests** at once: metrics 1, confirmed 2, overdue 1, weekly chart 7, needs-attention 2, recent activity 1, and the **bell repeats the 2 attention requests** (it mounts on every admin page and again each time it is opened). `overdue-installments?per_page=1` still computes the whole report and slices afterwards (`PaymentManagementController.php:79-98`, up to 2,000 enrolments and all their payments). The general API limit is 60 requests per minute | `useAdminAlerts.ts:41-42`, `AdminNotifications.tsx`, `NeedsAttentionPanel.tsx` |
| R-8 | `AdminSearch` finds users only (the placeholder says so) but sits in a global header that looks like site search | `AdminSearch.tsx` |
| R-9 | Disabled sidebar items ("Soon") are conveyed to screen readers, which is good; but four destinations an administrator expects are disabled | `AdminSidebar.tsx` |
| R-10 | Fonts load from Google Fonts at runtime (`AdminLayout.tsx`): a third-party request from the admin shell | `AdminLayout.tsx` |
| R-11 | Test noise: React `act(...)` warnings in `AdminSearch.test.tsx` | tests |

### 7.3 What is good

Skeleton, error and empty states exist on every new list. Filters, tab and page live in the address (`useListParams`). Tables have `scope` headers, buttons have accessible names, status is conveyed in text as well as colour, and the chart bars are buttons with labels.

---

## 8. API integration gaps

Request flow, checked for each module: component → hook or service → endpoint → route → middleware → controller → table.

| Module | Frontend | Endpoint | Status |
|---|---|---|---|
| Dashboard figures | `useAdminMetrics`, `getPaymentTotals`, `getOutstanding` | `/api/admin/metrics`, `/api/admin/payments`, `/api/admin/payments/outstanding` | Connected |
| Dashboard chart | `CollectionsPanel` → `getPaymentTotals` ×7 | `/api/admin/payments?from&to&per_page=1` | Connected, but seven requests for one chart; an aggregation endpoint would replace them |
| Dashboard bell and panel | `useAdminAlerts` | `/api/admin/payments/overdue-installments`, `/reconciliation` | Connected, duplicated, expensive (R-7) |
| Dashboard activity | `RecentActivityPanel` | `/api/admin/audit-logs` | Connected |
| Search | `useUserSearch` | `/api/users?search=` | Connected; unpaginated; client truncates to 6 |
| Users | `useAdminUsers`, `useAdminUserDetail`, `UserFormModal` | `/api/users`, `/api/users/{id}`, `/api/users/{id}/enrollments`, `PUT`, `DELETE`, `POST` | Connected. **Not connected:** `POST /users/{id}/deactivate`, `/reactivate`, `DELETE /users/{id}/admin-invitation`, and (new pages) `PUT /users/{id}/role`, `POST /users/bulk-role` |
| Courses | `useAdminCourses`, `CreateEditCourse`, `CourseInstructorsDialog`, `CourseCurriculum` | `/api/admin/courses`, `POST /api/courses[/{id}]`, `/api/admin/courses/{id}/instructors`, `/api/admin/course-instructors/*`, `/api/admin/courses/{id}/curriculum`, `DELETE /api/courses/{id}` | Connected. `max_students` and `instructor_id` sent and dropped (B-1, B-2) |
| Cohorts | none | none | Not connected; no endpoint |
| Enrolments | `adminApi.ts` | `/api/enrollments*` (no `admin` segment; the rest of the admin API has one) | Connected |
| Payments | `adminApi.ts` | `/api/admin/payments*` | Connected. The legacy `GET /api/payments` (500 rows, raw IDs) is still routed and unused by the new screens |
| Installment plans | `adminApi.ts` | `/api/admin/installment-plans*`, `/api/enrollments/{id}/installments` | Connected |
| Notices | none | `/api/admin/notices*` (8 routes) | **Backend only.** No client call |
| Announcements | none | `/api/admin/announcements*` (7 routes) | **Backend only** |
| Audit log | `listAuditLogs` (one call) | `/api/admin/audit-logs`, `/{id}`, `/events` | Partly connected. `{id}` and `/events` are unused |
| Settings | `PaymentGatewaySettings` only | `/api/payment-gateway`, `/api/platform-settings/*` connected; `/api/admin/settings` **not connected** | Partial |
| Certificates | `CertificateManagement` | `/api/admin/certificates*` | Connected (not in this audit's module list) |
| Schedule | `ScheduleManagement` → `fetchUpcomingSessions` | sessions endpoints | Connected |

### 8.1 Mock or hard-coded data

None found in the admin pages. `ScheduleManagement.tsx` shows a hard-coded "Operating hours" card (Weekdays 09:00 to 19:00 WAT, Saturday 10:00 to 14:00, Sunday closed) that comes from no setting. The Dashboard placeholders are labelled as unavailable and explain why.

### 8.2 Response-shape inconsistency

Four shapes are in use: (a) bare arrays (`/api/users`, `/api/admin/courses` without `per_page`, `/users/{id}/enrollments`); (b) Laravel's default paginator (`/api/admin/courses?per_page=`); (c) the flat `Listing::respond` shape with `data`, `current_page`, `total`… (all new admin lists, which also carry `totals` or `truncated`); (d) `{ metrics, trend, … }` for the dashboard. Errors are mostly `{ message, code }`, but older controllers return `{ message }` only or 403 with a different wording. The client copes (`apiError.ts`), at the cost of per-page glue.

### 8.3 Validation and error-handling observations

- Older controllers validate inline and do not reject unknown fields; the new admin API rejects unknown fields (`422`) by design.
- `GET /api/users?role=` is unvalidated; any value is passed to the query (`UserController.php:34-36`). Harmless (bound parameter) but returns an empty list instead of 422.
- `users` search is `LIKE %term%` with wildcards **not** escaped (`UserController.php:41-44`); the new admin lists escape (`Listing::like`).
- `GET /api/admin/check` is public by design.

---

## 9. Testing gaps

### 9.1 Coverage by module

| Module | Backend | Frontend | Not covered |
|---|---|---|---|
| Dashboard | `AdminRevenueMetricsTest` (5) | `Dashboard.test` 22 (cards, chart, attention, activity, placeholders), `dashboardFigures.test` 10, `AdminNotifications.test` 8, `AdminShell.test` 7, `AdminSearch.test` 8 | Request count; bell and panel sharing one fetch; 429 handling |
| Users | `UserDeletionTest`, `AccountStatusTest`, `AdminProtectionTest`, `AdminPrivilegeTest`, `AdminActivationTest` | `UserManagement` 10, `UserDetail` 12, links 3 | Instructor with a co-instructor assignment; user with a restriction or quiz attempt; `?role=` validation; full-name search; bio preservation through the **form** (not just the API) |
| Courses | `CourseDeletionTest`, `InstructorAssignmentTest` 24, `EnrollmentManagementTest` (one currency-lock case) | `CourseManagement` 9, `CourseInstructorsDialog` 8 | `CreateEditCourse`; price change with enrolments; capacity; curriculum save and its effect on sessions and quizzes. (`COURSE_CURRENCY_LOCKED` is covered by two tests in `EnrollmentManagementTest`, lines 233 and 279, not in a course-focused file) |
| Enrolments | `EnrollmentManagementTest` 33 | list 12, detail 13 | Enrol-without-payment policy; capacity |
| Payments | `PaymentManagementTest` 36 (+ settlement, webhook, concurrency tests elsewhere) | list 19, detail 11 | Reverify against a mock Paystack end to end; month-boundary counting (B-6) |
| Installment plans | `InstallmentPlanTest` 24 | plans 11, editor 23 | Plan after a course price change |
| Notices, Announcements | 20 and 10 | none | Everything on the frontend; delivery (does not exist) |
| Audit log | `AuditLogReaderTest` 18, `AdminAuditLogTest` | panel only (inside Dashboard tests) | Page, filters, detail; database-level immutability |
| Settings | `SettingsManagementTest` 12, `PlatformCurrencyLockTest` 11 | none | Legacy `currency` key interplay; public `GET /platform-settings` writing; settings page |
| Currency lock (concurrency) | 7 MySQL tests, opt-in, plus 12 course-lock MySQL tests added 2026-12-07 | n/a | Not run by default, not in CI. The course-level race is now tested on MySQL (section 12.7) |

### 9.2 Recommended targeted tests (smallest first)

1. `UserDeletionTest`: an instructor with only a `course_instructors` row; a student with a `restrictions` row; a teacher with a quiz. Expect `409 USER_HAS_RECORDS` (currently an exception, B-4).
2. Course update: `max_students` is saved and is checked at enrolment (after M-9 is decided); sending `instructor_id` is ignored.
3. Curriculum save: sessions and quizzes keep their `module_id` (after B-3 is fixed), or the API refuses to save while any are attached.
4. Course currency and price: *done 2026-12-07* for the lock and for today's pricing behaviour (section 12.7). The chosen price rule is tested in `CoursePricingPolicyTest` (section 13).
5. Platform currency: *done 2026-12-07* (`PlatformCurrencyConsistencyTest`, section 12.7).
6. `GET /api/users`: pagination, `role` validation, `full_name` search (after M-11).
7. Frontend: a test that the dashboard issues each request once (bell and panel share data); one that every sidebar item with no `path` is `aria-disabled` (exists in part); a UserDetail test for deactivate and reactivate once they exist.
8. Make `tests/Concurrency` part of an opt-in CI job or at least a documented pre-release step.
9. Install the missing lint plugin and run `npm run lint` (B-10).

---

## 10. Prioritized implementation roadmap

Owners follow `docs/ROLE_ALLOCATION.md`: **M1** product owner, **M2** configuration and releases, **M3** quality and security review, **M4** test lead, **M5** you, **M6** student and instructor portals, **M7** database.

### P0: Critical security or data integrity (before any release)

| ID | Task | Affected | Why | Depends on | Owner | Acceptance criteria |
|---|---|---|---|---|---|---|
| P0-1 | **Close or verify R-00 on production** | Production only; `PHASE_2_10_R00_PRODUCTION_ADMINISTRATOR_AUDIT.md` | The last audit (2026-12-01) found production **VULNERABLE** (running pre-fix code) with the administrator account audit **not done** | Server access and approval; M1 | M1, M2, M3 | Production serves the fixed code; every administrator account on production is verified against the expected list; recorded in a report |
| P0-2 | **Approve and rehearse the pending migrations on MySQL** (seven `2026_12_01_10000N`, cohorts, instructors, restrictions, allocations, quiz, and `2026_12_04_000001_restrict_historical_record_deletes`), and decide the deployment order | `backend/database/migrations/` | Phase 3 was tested on SQLite only. The money screens return errors on a database without the tables | M7 approval; a disposable MySQL | M7, M2 (M5 supports) | Fresh install and upgrade from a copy of production schema succeed on MySQL 8; rollback tested; order written down; the full backend suite and the concurrency tests pass against it |
| P0-3 | **Protect a course's currency and price from concurrent payments** (S-1) and **decide the price rule** (S-2) | `PaymentController.php`, `EnrollmentAdministration.php`, `CourseController.php`, `PaymentSettlement.php` | A payment could be recorded in a currency the course no longer has, or existing enrolments could be silently re-priced | Product decision on price edits (M1) | M5; M3 reviews | A shared lock on the course row (or an equivalent check inside the payment transaction) is taken by initiation and enrolment; a MySQL concurrency test shows the currency change waits or is refused; price edits with enrolments follow the decided rule; both have feature tests | **Status 2026-12-07: lock done (section 12); price rule decided by Member 5 and implemented (section 13). Open: migration approval and verification on production's engine.**

### P1: Essential functionality

| ID | Task | Affected | Why | Depends on | Owner | Acceptance criteria |
|---|---|---|---|---|---|---|
| P1-1 | **Deliver notices and announcements to students and instructors** (read routes, unread state, screens) | New student and instructor routes; `Notice`, `Announcement`; student and instructor portals | An admin can publish something no one can read (M-3) | M1: which audiences, where they appear | M5 (API), M6 (screens) | `GET /student/notices` returns only published, in-window items for that student (own, course, all); instructors see their courses'; withdrawn and expired items vanish; tests for each audience and for another student's private notice |
| P1-2 | **Build the Notices and Announcements admin screens** | `src/pages/admin/`, `adminApi.ts`, `adminNavigation.ts` | The API is complete and unusable (M-1, M-2) | P1-1 design agreed | M5 | List, create, edit, schedule, publish, withdraw, archive; reasons required for state changes; published items show only the expiry as editable; tests mirror the existing admin pages |
| P1-3 | **Build the Audit log screen** | `src/pages/admin/AuditLog.tsx`, `adminApi.ts` | Audit exists and cannot be searched (M-4) | none | M5 | Filters (event, category, actor, target, date, text), paging in the address, detail with target, reason, redacted context; no edit or delete control; tests |
| P1-4 | **Add deactivate, reactivate, role change and cancel-invitation to the Users screens, with a reason** (M-7, M-15) | `UserDetail.tsx`, `UserController.php` (accept `reason`), `adminApi` | Without them an administrator can only delete an account, which the API usually refuses | none | M5 | Buttons honour the API's refusals (`PROTECTED_ADMIN`, `LAST_ADMIN`, `STATUS_NOT_REACTIVATABLE`) with plain messages; a reason is recorded in the audit entry; tests for each refusal |
| P1-5 | **Fix user deletion for the newest tables** (B-4) | `UserController::protectedRecords` | Unhandled 500 | none | M5 | Instructors with assignments, students with restrictions, staff with quizzes get `409 USER_HAS_RECORDS`; tests |
| P1-6 | **Paginate the user list on the server** and fix search (S-3, B-5, M-11) | `UserController::index`, `useAdminUsers`, `useUserSearch`, `UserManagement` | Unbounded response on every keystroke | none | M5 | `per_page`, `page`, `role`, `status`, `search` (name, full name, email, escaped); search returns six at most; page uses the server |
| P1-7 | **Make course capacity real or remove it** (B-1, M-9) | `CourseController`, `EnrollmentAdministration`, `PaymentController`, `CreateEditCourse` | The field is accepted, shown and ignored | M1: enforce, and what happens when full | M5 | Update saves it; enrolment and payment initiation refuse when full with a clear code; tests |
| P1-8 | **Stop the curriculum save from severing sessions and quizzes** (B-3) | `CurriculumController::upsert` | Silent data loss on every save | none | M5 | Update modules and lessons in place by ID (or refuse while attached); sessions and quizzes keep `module_id`; test |
| P1-9 | **Apply and lift manual restrictions** (M-8) and decide whether overdue installments restrict access (M-10) | New admin routes, `EnrollmentAccessService`, `Restriction` | The `Restricted` filter and chip are visible but no one can set it | M1; #63 and #119 context | M5 | An administrator applies and lifts a restriction with a reason; history kept; installment rule decided and implemented or documented as informational |
| P1-10 | **Decide the unpaid-enrolment rule** (S-5) | `EnrollmentAdministration::enrol` | Grants indefinite access at a balance | M1 | M1, M5 | Documented rule: allowed or not; deadline required or defaulted; tests |

### P2: Important improvements

| ID | Task | Affected | Why | Depends on | Owner | Acceptance criteria |
|---|---|---|---|---|---|---|
| P2-1 | **Settings screen** and give the three unused settings a consumer, or remove them (M-5, S-11) | New page; mail templates; public config | Stored but not used | M1 | M5 | Page edits the allow-list; each setting is used or removed |
| P2-2 | **Fix the platform currency edge cases** (6.3 items 2 and 3, B-8) | `PlatformSettingsController`, `Currency`, `PlatformCurrencyLock` | Dual key; public GET writes | M7: does `currency` exist in production data | M5, M7 | One key in force; `GET /platform-settings` never writes (a console command seeds instead); tests | **Status 2026-12-07: done in code (section 12.5, 12.6); the production data question (M7) is open.**
| P2-3 | **Cut the dashboard to a few requests** (R-7) | A summary endpoint or shared fetch for bell and panel; weekly aggregation | ~14 requests, repeated by the bell, with a costly report behind two of them | none | M5 | Bell and panel share one fetch; weekly figures from one request; `overdue-installments?per_page=1` is cheap or replaced by a count |
| P2-4 | **Count "Confirmed" by confirmation date** (B-6) | `PaymentQuery`, `dashboardFigures` | Month figures shift | `verified_at` populated | M5 | The dashboard filters by `verified_at` (falling back to `updated_at` when empty) and says so |
| P2-5 | **Responsive pass on the older admin pages and the user modal** (R-1 to R-6) | `UserFormModal`, `StudentManagement`, `CreateEditCourse`, `CourseCurriculum`, `ScheduleManagement`, `CertificateManagement`, `PaymentGatewaySettings` | Inconsistent look and a modal that does not fit 320 px | none | M5 (M6 shares the shell) | Real-browser check at 1440, 1024, 768, 390, 320: no page-level horizontal scroll; user form uses `AdminDialog`; destructive actions use the reason dialog |
| P2-6 | **Database-level protection for the audit log** (S-6) | MySQL grants or a trigger; `docs/database` | Application control only | M7, M2 | M7 | The application's database user cannot `UPDATE` or `DELETE` the audit table; documented |
| P2-7 | **Server-side listing for courses** and move legacy controllers to form requests and policies | `CourseController`, `UserController`, `PaymentController`, `AdminMetricsController` | DEVELOPMENT.md standards; unbounded lists | none | M5 | Controllers under 200 lines; shared `Listing`; tests unchanged |
| P2-8 | **Install the lint plugin and fix warnings** (B-10) | `package.json`, `Avatar.tsx` | Lint cannot run | M2 | M2, M5 | `npm run lint` passes with `--max-warnings 0` |
| P2-9 | **Run the MySQL concurrency suite before each release** (6.3 item 5) | `tests/Concurrency`, CI | Only evidence of the locks | disposable MySQL | M2, M4 | A documented step or CI job; last result recorded |

### P3: Optional enhancements

| ID | Task | Affected | Why | Depends on | Owner | Acceptance criteria |
|---|---|---|---|---|---|---|
| P3-1 | **Cohorts** (M-6) | New controller, service, screens; dashboard "Cohort payments" | Named in the module list, absent | M1 scope; M7 schema review | M5, M7 | CRUD, course links, enrolment by cohort, payments by cohort |
| P3-2 | Payment reminders and the "Next reminder run" panel (M-13, M-12) | Console command, queue | Placeholder only | Mail setup | M5 | A scheduled command and a truthful panel |
| P3-3 | CSV export of payments and audit entries | Admin routes | Removed button, no replacement | M1 | M5 | Export respects filters and currency |
| P3-4 | Admin profile and change-password page (M-14) | Profile menu | Menu has no profile | none | M5 | Page and tests |
| P3-5 | Global search beyond users (enrolments, payments by reference) | `AdminSearch` | Search is narrow | P1-6 | M5 | Server search endpoint, grouped results |
| P3-6 | Add `updating` guards to `Payment` for confirmed rows (rule 2 hardening) | `Payment` model | Safeguard depends on absent routes | Must not break settlement | M5, M3 | A confirmed payment's status, amount, currency and reference cannot be changed outside `PaymentSettlement`; tests |
| P3-7 | Remove the unused legacy `GET /api/payments` | Routes, controller | 500 rows with raw IDs, unused | none | M5 | Route removed or paginated |
| P3-8 | Revenue totals from `amount_minor` (B-9), `total_courses` definition (B-7) | `AdminMetricsController` | Two sources of one number | none | M5 | One definition, tested |

---

## 11. Release readiness

**Decision: Partially Ready.**

| Level | Verdict | Reasoning |
|---|---|---|
| Ready for Production | **No** | Production is on pre-fix code and was **vulnerable** at the last audit (P0-1). The Phase 3 migrations have not been rehearsed on MySQL or approved (P0-2). The deployed bundle is a different build from `main`. No behaviour here was verified in a real browser or against Paystack |
| Ready for Staging | **No** | Notices, Announcements, Audit log and Settings have no screen, and published notices reach no one. Deactivation, reactivation and role change have no screen. A reviewer on staging would find four disabled menu entries and a payment-adjacent price and currency race (P0-3) |
| Ready for Independent Review | **Yes, for Enrolments, Payments and Installment plans** | The six safeguards hold, 246 backend and 254 frontend tests pass, types are clean, and the code is committed, apart from the dashboard. Reviewers should start with section 6 and the P0 list |
| Partially Ready | **Yes: this is the portal's state** | About half of the modules are finished and tested; the rest are backend-only or absent |
| Not Ready | No | There is no broken core flow and no failing test |

**What would change the answer.** Ready for Staging requires P0-2 and P0-3 (of P0-3, the new migration and the check on production's database engine remain, section 13), P1-1 to P1-5, and a real-browser responsive pass (P2-5). Ready for Production additionally requires P0-1, an agreed deployment order, and a rehearsal on a copy of production data.

**Not independently reviewed.** The committed Phase 3 work was reviewed by an independent pass according to its own report. The uncommitted dashboard work has had no review beyond its own tests. The seven decisions in `PHASE_3_ADMIN_PORTAL_IMPLEMENTATION_PLAN.md` section 15 (Member 1) were not re-checked.

---

## 12. Financial integrity hardening, 2026-12-07

**Written for:** a Laravel backend engineer reviewing the change. Phase 3, Member 5. Nothing was committed, staged, deployed or run against production.

### 12.1 Outcome

| Question | Answer |
|---|---|
| Course price and currency protected against concurrent payment operations? | **Yes in code; verified on a local, disposable MySQL 8.4.8 only.** Not verified on the production database engine and version, which is not known from the repository. |
| Existing enrolment pricing changed? | **No.** Pinned by tests. |
| Legacy currency conflict resolved? | **In code, yes** (one resolver, a currency change cannot leave the two settings disagreeing). **In production data, unknown**: whether a conflicting `currency` row exists was not checked. A read-only query is in 12.5. |
| Public `GET /api/platform-settings` read-only? | **Yes.** Tested on SQLite by counting every write statement. |
| Pricing policy decided? | **No.** Needs Member 1: `PHASE_3_COURSE_PRICING_POLICY_DECISION.md`. |

Because the lock was exercised on MySQL only on a developer machine, with the production engine unconfirmed, this is **not** marked fully complete. The remaining step is the same MySQL tests against the engine and version production uses.

### 12.2 Findings from the inspection

| # | Finding | Evidence |
|---|---|---|
| F-1 | Payment planning, administrator enrolment and settlement read the course **without a lock**. The course edit takes the row exclusively, so the two never coordinated. | `PaymentController::planPayment`, `EnrollmentAdministration::enrol`, `PaymentSettlement::settle` (before) |
| F-2 | On MySQL, inserting a payment or enrolment already takes a **shared lock on the course row** through the foreign key. So an edit already waited for a row that was being recorded. The unprotected window was the **read** of the price before that insert. | `CourseLockConcurrencyTest`: with the shared lock removed, the three "has read the price but not yet recorded it" tests fail and the "waits for a payment being recorded" tests still pass |
| F-3 | `Currency::platform()` and `PlatformCurrencyLock::inForce()` prefer a legacy `currency` setting over `platform_currency`. The change endpoint wrote only `platform_currency`, and `show()` displayed only `platform_currency`. With a legacy value stored, a currency change **did nothing** while the settings page showed the new value, and `show()` displayed a currency that was not the one charged. Nothing in the application writes the legacy key. | `Currency.php`, `PlatformCurrencyLock.php`, `PlatformSettingsController.php` (before) |
| F-4 | `GET /api/platform-settings`, a public route, **wrote** to `settings` when the currency was unset, seeding it from the configured default or, failing that, from **the first course's currency** (`Course::whereNotNull('currency')->value('currency')`). That seed then became the currency every payment used. | `PlatformSettingsController::show` (before) |
| F-5 | **Correction of this report's first draft.** A price edit does not re-price existing enrolments. `fulfillPayment` keeps the stored `total_price`. | `PaymentController.php:638-640` |
| F-6 | A payment started before a price edit and confirmed after it creates a **new** enrolment at the **new** price, with the difference owing. Locks cannot change that: they are two correct transactions. Seen on MySQL in the stress test. | `CourseLockConcurrencyTest`, last test |
| F-7 | An enrolment whose stored `total_price` is 0 is settled as paid in full (`isset(0)` is true). Unknown whether any exist. | `PaymentController.php:638` |
| F-8 | No lock is held during the Paystack call. The three-step structure of `initiate()` already guaranteed it, and `BALANCE_CHANGED` already re-checks amount, currency and gateway after it. | `PaymentController::initiate` |

### 12.3 Changes implemented

| File | Change |
|---|---|
| `app/Support/Payments/CourseLock.php` (new) | `shared()`, `sharedOrNull()`, `exclusive()` on the course row, with the full lock order documented in the class. |
| `app/Http/Controllers/Api/PaymentController.php` | `planPayment` takes the course shared (was an unlocked `findOrFail`), after the platform-currency lock. |
| `app/Services/Admin/EnrollmentAdministration.php` | `enrol` takes the course shared, after the platform-currency lock. |
| `app/Support/Payments/PaymentSettlement.php` | `settle` takes the course shared right after the student lock, before the payment row. |
| `app/Services/Admin/InstallmentPlans.php` | `issue` takes the course shared after the student lock and before the enrolment row (it now reads the enrolment's course first). |
| `app/Http/Controllers/Api/CourseController.php` | `update` takes the course through `CourseLock::exclusive` (same `FOR UPDATE` as before). |
| `app/Support/Currency.php` | New `Currency::resolve($legacy, $platform)`, the one place that decides the platform currency, and the two key names as constants. `platform()` uses it. |
| `app/Support/Payments/PlatformCurrencyLock.php` | `inForce()` uses `Currency::resolve`. Docblock updated. |
| `app/Support/Payments/StudentPaymentLock.php` | Docblock states the full order. |
| `app/Http/Controllers/Api/PlatformSettingsController.php` | `show()` is read-only and uses `Currency::resolve`. `changeCurrency` decides the effective currency with `Currency::resolve` and, when a legacy value is stored, writes it together with `platform_currency` in the same transaction. The audit entry lists both keys. |
| `tests/Concurrency/worker.php` | Actions `update_course`, `inspect_course`; `seed` can share a course and now sets `price_minor`. |
| `tests/Feature/Admin/CourseLockTest.php` (new), `tests/Feature/PlatformCurrencyConsistencyTest.php` (new), `tests/Concurrency/CourseLockConcurrencyTest.php` (new) | See 12.7. |
| `docs/implementation/PHASE_3_COURSE_PRICING_POLICY_DECISION.md` (new) | The pricing decision note. |

**Deliberately not changed:** pricing semantics, payment schedules, balances, the `COURSE_CURRENCY_LOCKED` rule, the platform currency lock and its tests, the verification flow, and anything in the frontend. No migration was written.

### 12.4 Locking strategy and final lock order

Row locks, taken in this order in every transaction that handles money. A step may be absent; the order of those present never changes.

```
1. student            users row, FOR UPDATE                  (StudentPaymentLock)
2. enrollment intent  enrollment_intents row, FOR UPDATE     (payment planning only)
3. platform currency  settings 'platform_currency', SHARED   (payment planning, enrolment)
4. course             courses row, SHARED                    (CourseLock)
5. payment / enrollment rows, FOR UPDATE or inserts
```

| Transaction | Locks, in order |
|---|---|
| Payment plan and record (`initiate`, steps 1 and 3) | student X, intent X, platform S, course S, then payment rows |
| Administrator enrolment | student X, platform S, course S |
| Settlement (`verify`, webhook) | student X, course S, payment X, then the enrolment row |
| Issue a schedule | student X, course S, enrolment X |
| **Course edit** | **course X, nothing else** |
| Platform currency change | platform X, nothing else |

**Why the course goes after the student, the intent and the platform currency.** It is the narrowest lock and the one every writer of the course takes last. A course edit takes only the course; a currency change takes only the platform row. Neither takes anything else, so neither can be one end of a wait cycle. Every other transaction acquires student before platform before course. The two shared locks are compatible with each other, so payments for one course do not queue behind one another (tested).

**Before and after the provider call.** `initiate()` is three steps: plan (transaction), `openCheckout` (the Paystack call, **no transaction, no lock**), record (transaction, plans again). A price or currency edit that commits during the call is caught by the existing `BALANCE_CHANGED` check. Tested on SQLite (the transaction level is 0 during the call) and on MySQL (an edit during the call is not held up and the payment is refused).

**What is not locked.** Installment plan create, update and activate read the course price without the course lock. They are plan edits and take no student lock; a plan that goes out of step is caught at issue time (`PLAN_OUT_OF_SYNC`), which is now under the course lock.

**Tested ordering.** `CourseLockTest` records the locking queries of each path and asserts the sequences above. They show which locks are taken and in what order; they cannot show waiting, because SQLite ignores the lock statements. Waiting is shown on MySQL.

### 12.5 Legacy currency conflict

**Authoritative setting: `platform_currency`**, because it is the one the audited endpoint writes and the one the lock row guards. **But where a legacy `currency` row holds a value, it still wins, exactly as before**, because money may already be priced in it and ignoring it would change the currency of every course without a currency of its own. `Currency::resolve()` is the single decision; `platform()`, `inForce()`, the change check and the public page all use it.

Rules now in force:

1. Nothing is converted or combined. A currency change is still refused (`PLATFORM_CURRENCY_LOCKED`, 409) while any course without its own currency has an enrolment or payment.
2. A change writes `platform_currency` and, **only if a legacy row with a value exists**, the legacy row too, in the same transaction, under the exclusive platform lock. No legacy row is ever created. An empty legacy row is left alone.
3. Asking for the currency already in force repairs a disagreeing `platform_currency` without touching the legacy row.
4. The audit entry lists both keys, before and after.
5. An unusable legacy value (not three letters) is not replaced silently by another currency: resolution returns "not configured", as before.

**Behaviour changes to be aware of:**

- With a legacy value stored, the public page now shows **the currency payments use**. It used to show `platform_currency`. This is visible to the frontend (`platformStore`) in the conflict case only.
- A currency change with a legacy value now **takes effect**. It used to be a silent no-op.
- `show()` no longer seeds the setting, and no longer borrows a course's currency when none is configured. With nothing configured it answers 500, as it did when it had nothing to seed from.

**Production data check (read-only, not run):**

```sql
SELECT `key`, `value`, updated_at FROM settings WHERE `key` IN ('currency', 'platform_currency');
```

| Result | Meaning | Action |
|---|---|---|
| No `currency` row, or it is empty | The legacy key is irrelevant. | None. |
| `currency` equals `platform_currency` | Consistent. | None. |
| `currency` differs from `platform_currency` | The legacy value is what is charged today. After this deploys, the public page shows it too. | Member 1 decides which is right; do not edit either value without checking what the existing payments are in. |

Also compare against what is already recorded: `SELECT p.currency, COUNT(*) FROM payments p JOIN courses c ON c.id = p.course_id WHERE c.currency IS NULL OR c.currency = '' GROUP BY p.currency;`. **No migration or data change is needed for this code, and none was made.** Any data correction is a separate, approved step.

### 12.6 Public settings page

`GET /api/platform-settings` writes nothing. Same four keys in the response. An unset or missing row shows the configured default and is left as it is. The payment and enrolment paths still create the row (empty) before they lock it, which is unchanged and tested. Reading the cached settings can still fill the cache store; that is not a settings write.

### 12.7 Tests and results

| Suite | Engine | Result |
|---|---|---|
| `Feature/Admin/CourseLockTest` (new, 11) | SQLite | pass |
| `Feature/PlatformCurrencyConsistencyTest` (new, 15) | SQLite | pass |
| Whole default backend suite | SQLite in memory | 776 tests, 6,214 assertions: 771 pass, **5 fail**, all in `ProposedRetentionMigrationTest` (since traced to earlier commits with clean-checkout runs: section 13.5) |
| `Concurrency/CourseLockConcurrencyTest` (new, 12) | **MySQL 8.4.8, local, disposable, REPEATABLE READ** | pass, 97 assertions |
| `Concurrency/PaymentConcurrencyTest` (existing, 19) | same | pass, 224 assertions |
| `Concurrency/PlatformCurrencyConcurrencyTest` (existing, 7) | same | pass, 52 assertions |
| `Concurrency/LoginThrottleConcurrencyTest` | not run | unrelated to this work |

The MySQL instance was started from a fresh data directory in a scratch folder on this machine, on its own port, and removed afterwards. It is **not** the production engine or version. It shows that the locking works on InnoDB under REPEATABLE READ; it does not show that production behaves the same.

**Do the tests detect the problem?** Mutation check on MySQL: with the shared lock removed from `CourseLock`, the three tests that pause a payment, an enrolment and a settlement right after they read the price fail (the edit does not wait), and two more fail because a payment and an enrolment read the price while an edit was in progress. With it, all pass. The SQLite order tests fail under the same mutation.

What the MySQL tests cover: an edit waits for a payment, an enrolment and a settlement that have read the price; a payment and an enrolment wait for an edit in progress and use what it wrote; a currency edit during a payment is refused after waiting; an edit during the provider call is not held up and stops the payment; payments and enrolments for one course do not wait for each other; four rounds of ten mixed operations produced no deadlock, no logged error other than the expected refusal, and no course with payments in two currencies. The deadlock counter (`INNODB_METRICS.lock_deadlocks`) did not move.

Safeguards: no code that confirms, edits, deletes or audits payments or plans was changed, and the existing tests for them pass in the whole-suite run above. `CourseLockTest` adds that a confirmed payment is untouched by a price or currency edit.

### 12.8 Remaining limitations

1. **Not verified on the production database engine.** Run `CourseLockConcurrencyTest` and the other two on a disposable database of the same engine and version as production.
2. **The initiation-to-settlement price gap (F-6)** is a pricing decision, not a locking one. *Closed in code, section 13.*
3. **Legacy totals of 0 (F-7)** are unconfirmed in production. *Settlement behaviour fixed, section 13; production data still unchecked.*
4. **Plan create, update and activate** are not under the course lock (12.4).
5. **A price edit is still unguarded** and still silent to the administrator.
6. **The MySQL tests are opt-in** and not part of CI.
7. The five `ProposedRetentionMigrationTest` failures are untouched. *Investigated, section 13.5.*

### 12.9 Decisions required from Member 1

*Superseded: Member 5 decided the pricing policy on 2026-12-07 because Member 1 was unavailable (section 13). The text below is what was open before that; the currency question in its last sentence is still open.*

The pricing note asked for: the option (A, B or C); whether a price decrease also leaves existing enrolments at their agreed price; the rule for a payment started before an edit; whether a price edit may happen while a plan is active; legacy totals of 0; and whether an adjustment process is wanted. Also: which currency is right if the production check in 12.5 finds a conflict (M7).

### 12.10 Migration and production implications

- **No migration was written or applied.** No production access, credential or database was used. Nothing was deployed.
- Deploying this code changes **no stored data** and **no price or currency in force**. The only visible difference is the public currency page in the conflict case, and a currency change taking effect when a legacy row exists.
- The cPanel deployment is by hand and the backend bundle is not rebuilt by this work; both are unchanged and still need their own approval.
- Any pricing option that adds a column or table needs a migration, which needs Member 1's decision first and the usual rehearsal on a copy of production data.


---

## 13. Course pricing policy, 2026-12-07

**Written for:** a Laravel backend engineer reviewing the change. Nothing was deployed or run against production.

**Member 5 made the pricing policy decision because Member 1 was unavailable.** The eight rules, how each is enforced, the edge cases and the deployment steps are in `PHASE_3_COURSE_PRICING_POLICY_DECISION.md`. This section records the change and the evidence.

### 13.1 Outcome

| Question | Answer |
|---|---|
| Existing enrolments keep their agreed total and currency? | **Yes.** They already did; settlement now never writes `total_price`, and tests pin increases and decreases |
| Payments started before a price change keep their price? | **Yes, once the migration has run.** Before that, only "full" payments do |
| Legacy totals of 0? | No longer turned into paid or unpaid. Read-only report added. **Production not examined** |
| Issued schedules unchanged by price and plan edits? | **Yes.** Issuing also locks the plan now (F-9) |
| Administrative price adjustment process? | **Not built.** No application path changes an agreed total |
| Deployed? | **No.** Migration `2026_12_07_000005` needs the database owner's approval |

### 13.2 Changes

| File | Change |
|---|---|
| `database/migrations/2026_12_07_000005_add_agreed_total_to_payments_table.php` (new) | Nullable `payments.agreed_total_minor`. No backfill |
| `app/Support/Payments/PriceContext.php` (new) | Reads the recorded total, chooses the total for a new enrolment, flags payments for review |
| `app/Http/Controllers/Api/PaymentController.php` | Initiation records the total, re-checks it after the provider call, and refuses a payment on a 0-total enrolment. Settlement uses the recorded total, leaves existing totals alone and leaves a 0-total balance alone |
| `app/Services/Admin/InstallmentPlans.php` | `issue` reads the plan with a shared lock |
| `app/Support/Payments/CourseLock.php` | Docblock: where the plan lock sits |
| `app/Console/Commands/ZeroTotalEnrollmentReport.php` (new) | `enrollments:zero-total-report`, SELECTs only |
| `tests/Feature/Admin/CoursePricingPolicyTest.php` (new), `tests/Concurrency/CourseLockConcurrencyTest.php`, `tests/Concurrency/worker.php` | Section 13.4 |

Nothing in the frontend changed. Lock order is as in 12.4, with the plan row shared and **last** when issuing. Plan writers still lock only the plan; giving them the course lock as well would allow a deadlock with issue and a course edit.

### 13.3 Findings

| # | Finding | State |
|---|---|---|
| F-6, F-7 | Section 12.2 | Fixed in code |
| F-9 | `issue` read the plan without a lock, so a schedule could be copied from a plan being edited or retired. Without the new lock, all three plan concurrency tests fail on MySQL | Fixed |
| F-10 | An enrolment stores no currency. It is held by the course and platform currency locks. If `platform_currency` has no stored value and a course has none of its own, changing the server's `PLATFORM_CURRENCY` variable changes the effective currency. Since 12.6 the public page no longer seeds that value | Operator step in the pricing note, section 7 |
| F-11 | On SQLite, `2026_12_06_000003` (#18) rebuilds `payments` and **drops the `status` check constraint**. MySQL 8.4 keeps its `enum`. Not part of this work | Not changed; for the database owner |
| F-12 | `Enrollment::outstandingMinor()` reads `payment_allocations` for scheduled enrolments, and nothing writes an allocation at confirmation yet (#44). No caller was found | Not changed |

### 13.4 Tests and results

| Check | Engine | Result |
|---|---|---|
| `Feature/Admin/CoursePricingPolicyTest` (new, 24) | SQLite | pass |
| Whole default backend suite | SQLite in memory | 800 tests, 6,384 assertions: 795 pass, **5 fail**, all in `ProposedRetentionMigrationTest` (13.5) |
| `Concurrency/CourseLockConcurrencyTest` (16) | **MySQL 8.4.8, local, disposable, REPEATABLE READ** | pass, 120 assertions |
| `Concurrency/PaymentConcurrencyTest` (19) | same | pass, 224 assertions |
| `Concurrency/PlatformCurrencyConcurrencyTest` (7) | same | pass, 53 assertions |
| Migration up, down, up with `db:snapshot-compare` | same, `RehearsalSeeder` loaded on the schema just before the new migration | all comparisons passed |

Mutation checks: pricing new enrolments from the course at settlement fails 8 tests; removing the 0-total guard fails 2; removing the plan lock fails the 3 plan concurrency tests.

**Existing tests changed, because the new work broke them on the first full run:**

| Test | Why | Change |
|---|---|---|
| `AssessmentMigrationTest` (3 failures) | It rolled back a fixed 4 migrations to undo #19; the new migration is now the newest | Counts the migrations from #19's first one onwards |
| `ManualRestrictionTest`, `StudentRestrictionsTest` (1 each) | Their "partial first payment" used the fixture's default type `full`, which the application only ever charges at the whole price | That payment is now an `enrollment_fee`. Assertions unchanged |

**Not verified:** the production database engine and version; MariaDB (the team's rehearsals use 10.11 and none is installed here); a copy of production data; a real Paystack transaction; any screen in a browser.

### 13.5 The five `ProposedRetentionMigrationTest` failures

Run on clean copies of the repository at three commits:

| Commit | Meaning | Result |
|---|---|---|
| `22d13bd` | just before #20 (`e1f78dd`) | 9 of 9 pass |
| `e1f78dd` | #20 | 4 fail |
| `56af059` | `main` before any of the 2026-12-07 money work | 5 fail, the same five as today |

So they predate this work. Two causes:

1. **Four tests:** #20 moved the delete-rules migration from `database/migrations-proposed` to `database/migrations/2026_12_04_000001_…`. The test still points at the old folder, which no longer exists, and still expects `cascade` after a normal migrate.
2. **The fifth** (`test_applying_it_keeps_every_row_constraint_and_index`): F-11. The test expects an invalid payment status to be refused, and on SQLite it no longer is.

Not fixed here. The test belongs with #20 and #18: update it for the promoted migration, and decide whether the constraint should come back (`DB_DESIGN.md` section 13 says new tables use no database check constraints).

### 13.6 Remaining limitations

1. The migration has not run anywhere that matters; until it does, rule 5 holds only for "full" payments.
2. Payments started before it, other than "full" ones, with no enrolment yet, take the course price when confirmed.
3. A checkout's price never expires.
4. No process exists to change an agreed price.
5. After a price change, an enrolment at the old price cannot be given a **new** schedule.
6. Price review flags show on the payment, not in the reconciliation report, and there is no "flagged" filter.
7. Zero-total enrolments in production are unknown.
8. Not verified on production's engine or version.

---

## 14. Individual installment schedules (#43), 2026-12-07

Not committed or deployed when written. Rules and API: [PHASE_3_INSTALLMENT_SCHEDULES.md](PHASE_3_INSTALLMENT_SCHEDULES.md).

- A new enrolment now gets its schedule in the same transaction, from both places that create one (administrator enrolment and payment confirmation).
- A student can read their own schedule through the API. There is still no student screen (#61).
- A course may have only one active plan, and issuing the same plan version twice writes nothing.
- No migration. The six safeguards in section 6.1 are unchanged.
- **Accepted exception:** an enrolment priced differently from the active plan gets no schedule. It is audited and not shown on any screen.
- **Open:** schedules do not control access (#46, #47); payments are not allocated to installments (#44).
- **Tests:** 823 on SQLite, 5 failing (the retention proposal tests, as before); 49 concurrency tests on local MySQL 8.4.8 pass. Not run on MariaDB or production.

## Appendix: the five tasks to do next

1. **P0-3** *Lock and price rule done 2026-12-07 (sections 12 and 13).* Still to do: approve and run migration `2026_12_07_000005`, verify on production's database engine, check production for 0 totals.
2. **P1-1 and P1-2** Make notices and announcements reach students and instructors, then give administrators the screens.
3. **P1-4 and P1-5** Add deactivate, reactivate, role and invitation actions with reasons; stop user deletion ending in a 500.
4. **P1-3** Build the Audit log screen (the API is finished).
5. **P1-6** Paginate users on the server and fix search, then fix capacity and curriculum (P1-7, P1-8).

P0-1 and P0-2 are not code and are not Member 5's alone, but they block every release; raise them with Members 1, 2, 3 and 7 now.
