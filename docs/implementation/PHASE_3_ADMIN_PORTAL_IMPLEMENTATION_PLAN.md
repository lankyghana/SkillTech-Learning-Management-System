# Phase 3: Admin Portal Implementation Plan

**Project:** SkillTech Cohort Enrollment & Management Platform
**Revision:** 2, dated 2026-12-01. Replaces the version of 2026-11-30
**Type:** Preparation and planning only. No application code, schema, migration, configuration or package was changed. Nothing was committed or deployed
**Development:** Authorized in the development environment (Phase 3 preparation brief, 2026-12-01)
**Production deployment:** Blocked until the Phase 2 release conditions are met. It is not part of this plan
**Code verified:** `origin/main` at `a8bd010`
**Design:** Not inspected beyond the Figma cover page (2026-11-30). The Figma connector is still not authorized

## How to read this plan

| Tag | Meaning |
|---|---|
| **[Code]** | Read in the repository at `a8bd010`. Behaviour was not executed unless a test result is cited |
| **[Req #n]** | Recorded requirement in GitHub issue `n` |
| **[DB]** | [docs/database/DB_DESIGN.md](../database/DB_DESIGN.md): a **draft**, not signed off |
| **[Brief]** | Named only in a task brief. Needs product-owner approval |
| **[Cover]** | Read from the thumbnail of the Figma cover page |
| **[Proposed]** | A recommendation of this plan. Not agreed until the named owner approves it |

Status words: **Exists**, **Partial**, **Missing**. "Member n" follows the approved [role allocation](../ROLE_ALLOCATION.md). Links resolve on `main`.

## Contents

1. [Summary](#1-summary)
2. [Scope](#2-scope)
3. [Verified current state](#3-verified-current-state)
4. [Phase 2 review](#4-phase-2-review)
5. [Design reference](#5-design-reference)
6. [Module gap analysis](#6-module-gap-analysis)
7. [Development safeguards](#7-development-safeguards)
8. [Team ownership](#8-team-ownership)
9. [Database dependencies](#9-database-dependencies)
10. [Implementation sequence and API conventions](#10-implementation-sequence-and-api-conventions)
11. [Milestones](#11-milestones)
12. [Technical dependencies and risks](#12-technical-dependencies-and-risks)
13. [Readiness assessment](#13-readiness-assessment)
14. [Recommended first milestone](#14-recommended-first-milestone)
15. [Decisions needing Member 1](#15-decisions-needing-member-1)
16. [Security review tasks for Member 3](#16-security-review-tasks-for-member-3)
17. [Database approvals for Member 7](#17-database-approvals-for-member-7)
18. [Conflicts with the previous plan](#18-conflicts-with-the-previous-plan)

---

## 1. Summary

- **Server foundations exist.** Sign-in, role permissions, administrator protection, payment settlement with row locking, and content restriction are in place and tested.
- **Modules.** Dashboard, User Management, and Cohorts and Courses are partial (cohorts are missing). User Details exists only as API fragments. Enrolments and Notices are missing. The audit log records mainly administrator security events and cannot be viewed.
- **Baseline is not green.** 8 backend tests fail on `main` and CI does not start.
- **Database.** The draft target design supersedes the previous plan's proposals. It is not signed off.
- **Ownership.** The approved allocation gives the Admin Portal, backend and screens, to Member 5.
- **Readiness.** Work can start on milestone M0 and on the backend part of M1. Schema-dependent milestones and new screen layouts cannot start yet ([section 13](#13-readiness-assessment)).

---

## 2. Scope

### 2.1 Modules

| Module | Route | Recorded requirements | Milestone |
|---|---|---|---|
| Admin Dashboard | `/admin` | #28, overview part of #38 | M7 |
| User Management | `/admin/users` | #29, #30, #31 | M2 |
| Individual User Details | `/admin/users/:id` | #29, per-student history of #38; tabs for #32, #33 | M2, completed by M5, M6 |
| Cohorts and Courses | `/admin/cohorts`, `/admin/courses` | #34, #35, #37 (data: #17) | M3 |
| Enrolments | `/admin/enrollments` | #36 | M4 |
| Restrictions (inside Enrolments and User Details) | no own route | #33 | M5 |
| Notices | `/admin/notices` | #32, #40, student API for #62 | M6 |
| Audit Log | `/admin/audit-log` | #9 | M1 |
| Cross-cutting | all | #41, #6, #13, #14 | M1, M8 |

### 2.2 Not in scope unless approved

| Item | Reason |
|---|---|
| User import, audit export | **[Brief]** only |
| Installment plans (#42, #43, #46 to #48) | Recorded, but none of the seven modules. Affects #33 release rules and #38 overdue installments (PD-9) |
| Payment reports (#39) | Recorded, not one of the seven modules |
| Roles and permissions management (#31 second half, [DB] section 3) | Needs a decision (PD-12) |
| Instructor and Student Portal screens | Their frames are not approved references |
| Any deletion of payment, enrolment, submission, grade, certificate, notice, cohort or audit records | Retention rule |
| Production access, configuration, migration or deployment | Excluded |

Existing admin pages (Payments, Payment Gateway, Schedule, Certificates, curriculum editor, Students) must keep working. Their place in new navigation is PD-10.

Database documents cite a requirements specification (SRS v1.0, 24 November 2026, `ADM-…` identifiers) that is **not in the repository**. Those references were not verified (PD-15).

---

## 3. Verified current state

### 3.1 Repository

| Item | Finding |
|---|---|
| `origin/main` | `a8bd010` (merge of #133, 2026-12-01) |
| Local branch | `feature/phase-2-security-and-stability` at `765b257`: 0 commits ahead, 34 behind. **Start Phase 3 branches from `main`** |
| Backend `app`, `config`, `routes`, `database` | Identical on both commits |
| Differences | Tests, documents, and four frontend files |
| Uncommitted tracked changes | **None.** No stash, one worktree |
| Untracked files | Phase 1 and Phase 2.10 reports, this plan, `git-history.txt` |
| Unmerged remote branches | One, a CI branch from 2025-11-17 |
| `main` protection | Not protected. GitHub reports rulesets need a paid plan or a public repository |

### 3.2 Backend [Code]

| Topic | State |
|---|---|
| Stack | Laravel 12, PHP 8.2+ (local 8.4.11), Sanctum bearer tokens, dompdf |
| Layout | 26 API controllers; domain code in `app/Support` and `app/Services`; 4 policies; 6 middleware |
| Validation and output | Inline `validate()`. No form requests or API resources. Several admin endpoints return raw models |
| Standards | [DEVELOPMENT.md](../DEVELOPMENT.md): authorization through policies and middleware, controllers at most 200 lines, classes 300. `UserController` (544 lines), `PaymentController` (723) and inline `isAdmin()` checks do not meet this. **Put new admin behaviour in new controllers and services** |
| Architecture decisions | [ARCHITECTURE_REVIEW.md](../ARCHITECTURE_REVIEW.md): server is authoritative (ADR-001), one frontend toolchain (002), single origin (003), build output not committed (004, **not yet done**), one restriction service (006, done by #120) |

### 3.3 Frontend [Code]

| Topic | State |
|---|---|
| Stack | React 18, TypeScript, Vite 5, Tailwind 3, React Router 6, Zustand, axios |
| Admin routes | `/admin`; courses (list, new, edit, curriculum); students; users; payments; payment gateway; schedule; certificates |
| Navigation | Eight items, listed twice ([AdminSidebar](../../src/components/layouts/AdminSidebar.tsx), [AdminHeader](../../src/components/layouts/AdminHeader.tsx)) |
| Guard | [AdminRoute](../../src/components/auth/AdminRoute.tsx): navigation only |
| API clients | Two: [apiClient.ts](../../src/services/apiClient.ts) (admin pages) and [api.ts](../../src/lib/api.ts) |
| Shared components | `Button`, `Card`, `Input`, `Modal`, `Tabs`, `Loading`, a few cards, `AdminPageHeader`. No data table, menu or confirm dialog |
| Data access | Mostly inside page components. `recharts` is installed and not imported |
| Admin page tests | None |
| Served build | `backend/public/app` last changed in `90d0877`. It has **no administrator activation screen**, so it lags `main` |

### 3.4 Database [Code]

38 migrations in `backend/database/migrations`, one proposed and not run (`restrict_historical_record_deletes`).

| Table | Facts that matter to Phase 3 |
|---|---|
| `users` | Integer ID. `role`; free-text `status` (`pending`, `active`, `suspended`); `has_active_enrollment` |
| `courses` | UUID. One required `instructor_id`. Both `status` and `published`. `price`, `price_minor`, `currency`, `max_students`, unique `slug` |
| `enrollments` | UUID. **Unique (student, course)**. `payment_status`, `total_price`, `amount_paid`, `balance_due`, `payment_deadline`, `access_locked`. No status, cohort or currency |
| `payments` | UUID. `amount`, `amount_minor`, `currency`, `status`, `reference`, `gateway`, `payment_type` |
| `announcements` | `course_id` required. No model or route |
| `security_audit_logs` | `event`, actor and subject **user** IDs and emails, `source`, IP, JSON `context` |
| Missing | Cohorts, instructor assignments, notices, restrictions, notifications, installments |

Known schema problems ([DB_REVIEW.md](../database/DB_REVIEW.md)): deleting a user or course cascades into history; a fresh MySQL install is expected to fail because of migration order; money is stored twice.

### 3.5 Authentication and authorization [Code]

| Area | State |
|---|---|
| Roles | `users.role`: `student`, `instructor`, `admin`. One administrator level |
| Permissions | [rbac.php](../../backend/config/rbac.php) is the source of truth, checked by `RbacMatrixTest` and `RoleRefusalTest`. Every admin route needs `admin.manage` |
| Chain | `auth:sanctum`, `active.enrollment`, `permission:…`, plus policies |
| Sessions | Administrators: 2 hours idle, 12 hours maximum |
| Limits | Sign-in attempt limits; general API limit 60 per minute |
| Administrator safety | Role granted only by emailed activation; protected addresses; one active administrator must remain; refusals audited ([AccountProtection](../../backend/app/Support/AccountProtection.php)) |
| Refused access | Audited **only** for `/api/users…` ([PermissionMiddleware](../../backend/app/Http/Middleware/PermissionMiddleware.php)) |

### 3.6 User management [Code]

| Behaviour | State |
|---|---|
| List | All users in one array. Filters `role` (not validated) and `search` on `name` and `email`, not `full_name`. No status filter or pagination |
| Create, edit, role, bulk role | Exist. Administrator role becomes an invitation |
| Deactivate, reactivate | Deactivate sets `suspended` and ends sessions. Reactivate lifts only `suspended`. **No screen calls either** |
| Delete | 409 `USER_HAS_RECORDS` when academic or financial records exist |
| Enrolments of a user | Four fields; an unknown user returns an empty list |
| Payments of a user | No endpoint |

### 3.7 Course management [Code]

| Behaviour | State |
|---|---|
| List and detail | `GET /api/admin/courses` with `status`, `instructor_id`, `search`, `ids`, `per_page` |
| Create | The creator becomes the instructor. No way to assign one |
| Update | `max_students` and `instructor_id` are ignored. Capacity is not enforced anywhere |
| Delete | 409 `COURSE_HAS_RECORDS` when records exist |
| Curriculum save | **Deletes all modules and lessons and recreates them with new IDs** |
| Audit | None |

### 3.8 Payments and enrolments [Code]

- Enrolments are created and updated only by payment fulfilment ([PaymentController::fulfillPayment](../../backend/app/Http/Controllers/Api/PaymentController.php)), reached through [PaymentSettlement](../../backend/app/Support/Payments/PaymentSettlement.php).
- Fulfilment **recalculates** `amount_paid` and `balance_due` from successful payment rows.
- Administrator enrolment routes exist but their methods are empty: they answer 200 and do nothing.
- `GET /api/payments` returns at most 500 rows with raw student and course IDs.
- Overdue means `balance_due > 0` and the deadline has passed. It is derived on each request. Installment checks are a placeholder (`NoInstallmentRestrictions`).

### 3.9 Restrictions [Code]

| Mechanism | Behaviour |
|---|---|
| [EnrollmentAccessService](../../backend/app/Services/EnrollmentAccessService.php) | Course start date, `access_locked` (`ACCESS_RESTRICTED`), overdue (`OUTSTANDING_BALANCE`), installment placeholder. Administrators and the course instructor pass |
| Where applied | Course dashboard, resources and sessions (middleware); lesson content, files and submissions ([CourseAccess](../../backend/app/Support/CourseAccess.php)). The student dashboard and certificate controllers do not call it; assignment listings call it only for files |
| Account level | Any status other than empty, `pending` or `active` is refused (`ACCOUNT_RESTRICTED`) at sign-in and on protected routes |
| Applying or lifting a lock | **No API, no screen, no history** |
| Legacy flags | Code before `0e048b6` (2026-11-29) set `access_locked` **automatically** for overdue balances. Current code never clears it. Assume any database that ran the older code can hold such flags |

The last row matters: after a release, an old automatic flag would keep a student locked even after payment, and nothing in the application could lift it (M5, PD-14).

### 3.10 Audit logging [Code]

**Recorded:** `admin.created`, `admin.promoted`, `admin.invited`, `admin.invitation_revoked`, `admin.invitation_not_delivered`, `admin.activated`, `admin.activation_refused`, `admin.demoted`, `admin.deleted`, `admin.deactivated`, `admin.reactivated`, `admin.password_changed`, `admin.password_reset`, `admin.email_changed`, `admin.change_refused`, `admin.access_refused`.

**Not recorded:** changes to student and instructor accounts; courses, curriculum and certificates; **payment gateway keys**, currency and enrolment fee; refused access outside `/api/users`.

**Limits:** the model refuses updates and deletes, the database does not; no read route; the subject can only be a user; [AuditTrail](../../backend/app/Support/AuditTrail.php) removes credential-like context keys **at the top level only**.

### 3.11 Notices, announcements and notifications [Code]

No notice or notification table, model, route or screen. `announcements` and `messages` tables are unused. Email is sent for enrolment confirmation, administrator activation and password reset.

### 3.12 Tests and checks (2026-12-01)

Run on an exported copy of `a8bd010` with the installed dependencies. The project folder was not changed.

| Check | Result | Detail |
|---|---|---|
| Backend Unit and Feature | **Failed** | 481 tests: 472 passed, 8 failed, 1 error. The error came from the export lacking `docs/`; that file passed on rerun with it |
| Cause of the 8 failures | | `EnrollmentFeeSettingTest` (3) and `EnrollmentQuoteTest` (5) expect decimals such as `500.0`; the JSON response holds `500`. Added by #133, which shows no review |
| Memory | | The default 128 MB limit stops the run in `UploadHardeningTest`; the run used 1 GB |
| Pint | Passed | 215 files |
| Frontend tests | Passed | 15 files, 95 tests |
| Type check | Passed | `tsc --noEmit` |
| ESLint | Not run | `eslint-plugin-jsx-a11y` is declared but not installed locally |
| Frontend build | Not run | It would overwrite the committed bundle |
| MySQL concurrency suites | Not run | No MySQL environment |
| GitHub Actions | **Failed** | Recent `main` runs end in `startup_failure`; cause not established. The workflow has no frontend test step |

**Coverage gaps for Phase 3:** no test of metric values, user list filtering, or enrolment endpoints; no admin page tests; no browser tests.

### 3.13 Defects that affect Phase 3 (found by code reading, not fixed)

| ID | Defect | Where | Milestone |
|---|---|---|---|
| E-01 | Enrolment write routes report success and do nothing | [EnrollmentController](../../backend/app/Http/Controllers/Api/EnrollmentController.php) | M1 |
| E-02 | "Settled revenue" adds pending and failed payments under "All", over 100 rows | [PaymentManagement](../../src/pages/admin/PaymentManagement.tsx) | M1 |
| E-03 | Hard-coded "+18% vs last cohort" | [Dashboard](../../src/pages/admin/Dashboard.tsx) | M1 |
| E-04 | Buttons with no action: "Last 6 months", "Export data", "View all", "Generate report", "Export CSV" | Admin pages, sidebar | M1 |
| E-05 | Revenue summed across currencies | [AdminMetricsController](../../backend/app/Http/Controllers/Api/AdminMetricsController.php) | M7 |
| E-06 | Maximum students ignored on edit and not enforced; `enrollment_count` never updated | [CourseController](../../backend/app/Http/Controllers/Api/CourseController.php) | M3 |
| E-07 | CSV export does not neutralise spreadsheet formulas and leaves fields unquoted | [StudentManagement](../../src/pages/admin/StudentManagement.tsx) | M2 (security) |
| E-08 | "Select all" includes students hidden by the search | Same file | M2 |
| E-09 | A 401 sends administrators to `/login` | Both API clients | M1 |
| E-10 | `text-text-light` (101 uses) and `to-primary-light` are not defined | Tailwind theme | Track D |
| E-11 | Featured courses query a column no migration creates | `CourseController@featured` | Report to Member 6 |
| E-12 | Course form sends `instructor_id`; the API ignores it | [CreateEditCourse](../../src/pages/admin/CreateEditCourse.tsx) | M3 |
| E-13 | Curriculum save replaces every ID. It would erase planned lesson progress and detach sessions | [CurriculumController](../../backend/app/Http/Controllers/Api/CurriculumController.php) | Before #55 |
| E-14 | User search ignores `full_name`; role filter unvalidated | [UserController](../../backend/app/Http/Controllers/Api/UserController.php) | M2 |
| E-15 | Slug comes from the title with a unique index and no de-duplication; a repeated title is likely to fail | [Course](../../backend/app/Models/Course.php) | M3 |
| E-16 | An instructor who owns courses can be given another role without warning | `UserController` | M2 |

---

## 4. Phase 2 review

### 4.1 Uncommitted changes

The brief states that some Phase 2 changes are uncommitted. **In this clone none are.** Phase 2 was merged into `main` by #118 (`0ca1aeb`, 2026-11-30), with no review recorded. Work held on another machine could not be seen. Anyone holding such work should declare it before M0 closes.

### 4.2 Fixes in place that Phase 3 must not weaken

| Area | Components |
|---|---|
| Administrator accounts | `AdminInvitations`, `AccountProtection`, `AdminPassword`, `User::isProtectedAdmin` |
| Sign-in and sessions | `LoginThrottle`, `SessionPolicy`, restricted-account refusal |
| Authorization | `rbac.php`, `PermissionMiddleware`, policies, owner-scoped queries |
| Payments | `StudentPaymentLock`, `PaymentSettlement`, `GatewaySettings`, webhook signature check, single-use verify link |
| Content access | `EnrollmentAccessService`, `CourseAccess` |
| Files | Signed downloads, upload validation (`UploadRules`) |
| Records | Delete guards for users and courses; `AuditTrail`, `SecurityAuditLog` |
| Network | `EnsureHttps`, trusted proxies (changed again by #124) |

### 4.3 Payment concurrency protections

| # | Protection |
|---|---|
| 1 | One lock per student (the user row), taken as the **first statement** of any transaction that touches payments or enrolment balances |
| 2 | Lock order: student, enrolment intent, payment, enrolment |
| 3 | Rows are found by ordinary reads and locked or updated by primary key |
| 4 | The payment provider is never called while a lock is held |
| 5 | Initiation prices, calls the provider, then re-prices under lock and answers 409 `BALANCE_CHANGED` if terms moved |
| 6 | A confirmed payment is never downgraded; totals are recalculated from successful payments |
| 7 | Verify link and confirmation email are claimed with one conditional update |
| 8 | Settlement transactions retry on deadlock |
| 9 | MySQL concurrency tests in `backend/tests/Concurrency` (not part of the default run) |

### 4.4 New migrations

| Migration | State |
|---|---|
| `2026_11_28_000001_create_admin_invitations_table` | In `backend/database/migrations`. Member 7's approval for production is **blank** (Phase 2.8, section 7; blocker B8) |
| `2026_11_28_000002_create_security_audit_logs_table` | Same |
| `2026_11_28_000001_restrict_historical_record_deletes` | In `backend/database/migrations-proposed`, not run. Awaits Member 7 (#20) |

### 4.5 Outstanding release dependencies

These block **production**, not development. Source: [Phase 2.8](PHASE_2_8_FINAL_RELEASE_READINESS.md) and the previous plan. Statuses without a note below were not rechecked after 2026-11-30.

| Item | Status | Owner |
|---|---|---|
| R-00 production administrator risk | **Open** (audited 2026-12-01). Details are in a restricted, uncommitted report; do not copy them into issues or pull requests | 5, 3, named operator and second checker |
| R-01 to R-04 independent review; merge choices | Pending | 3 (R-01 retest: 9, 4) |
| B2, B3, B11 deployment method, environment record, client addresses | Pending | 5, 2, 3 |
| B4 account, lock and upload audits | Pending | 5, 3 |
| B5 staging tests; B7 backup and restore; B9 mail | Blocked | 4, 9, 5, 2 |
| B6 control of `main` | `main` unprotected (rechecked) | 5, 2 |
| B8 migration approval | Blank (rechecked) | 7 |
| B10 frontend rebuild | Not done (rechecked) | 6, 5 |
| Students cannot upload submission files: the screen uses the staff upload route | Open (rechecked) | 6 |
| No deactivate controls | Open (rechecked); covered by M2 | 5 |
| CI | Failing (rechecked) | 2 |

### 4.6 Where Phase 3 can collide with Phase 2

| ID | Collision | Rule |
|---|---|---|
| X-1 | Fulfilment recalculates paid amounts from payment rows | Phase 3 never types in money. An amount without a payment row is overwritten |
| X-2 | Fulfilment treats a stored `total_price` of 0 as real, giving "paid in full". The column defaults to 0 | An administrator enrolment must set `total_price` |
| X-3 | A late confirmation reactivates the student and updates the enrolment | Withdrawal must be honoured in settlement (M4) |
| X-4 | One row per student and course | Re-enrolment reuses it, so earlier payments count again (PD-5) |
| X-5 | Planned status values (`deactivated`, `closed`) differ from `suspended` | Reactivation would refuse them. Do not change values without changing the account code |
| X-6 | Audit context filtering is top-level only | `before` and `after` need recursive redaction |
| X-7 | Planned role tables versus one configuration source | PD-12 before any change |
| X-8 | New records referencing users or courses | Add them to both delete guards |

---

## 5. Design reference

Official reference: [SkillTech Figma file](https://www.figma.com/design/4tTL7AfEFLkG9FwSYe0rVv/skilltech?node-id=89-2490&p=f&t=xkoFTczsqMkm17sQ-0).

**Known [Cover], read 2026-11-30:** version 2, dated 24 November 2026. The Admin portal page lists **overview, users, user detail, cohorts and courses**. Enrolments, Notices and Audit Log are not listed. House rules: flat, no shadows, glows, blur or gradients; colours only from the Color and Primitives variables; Nunito Sans for text and Geist Mono for codes, timers and money; big numbers lead; status colour means state.

**Unknown:** every frame, component, variable value, measurement and interaction.

**To capture (Members 1 and 6):** frame list with node IDs and version per module; variables; text styles; spacing, radius, grid and breakpoints; components with hover, focus, disabled, loading, empty and error states; navigation and mobile layout; every field, filter, action and chart.

**Rule:** build APIs and behaviour from recorded requirements. Do not invent a layout for a missing frame, and do not use archive frames without Member 1's confirmation (PD-1).

---

## 6. Module gap analysis

Each module: what exists, what the previous plan left out, and what blocks it. Full contracts are in [section 11](#11-milestones).

### 6.1 Admin Dashboard (partial)

- **Exists:** `GET /api/admin/metrics` (students, published courses, enrolments not `failed`, revenue, monthly trend, top courses, recent enrolments).
- **Missing requirements:** users by role, courses by status, cohorts (#28); outstanding and overdue (#38). "Overdue installments" cannot be met without installments. Outstanding by currency has no reliable source, because an enrolment stores no currency and a course's currency can be edited.
- **Contract gaps:** money definitions, handling of the existing mixed-currency total, list sizes.
- **Depends on:** M3, M4, M5, M1; PD-9, PD-11.

### 6.2 User Management (partial)

- **Exists:** list, create, edit, role, bulk role, delete, invitations; deactivate and reactivate on the server.
- **Missing requirements:** pagination, status filter, combined filters, `full_name` search, lifecycle controls, audit of non-administrator changes (#29, #30); limits on who may grant a role and permission management (#31).
- **Contract gaps:** item shape, counts, existing refusal codes, effect on the old frontend.
- **Depends on:** M1; PD-6, PD-12.

### 6.3 Individual User Details (missing screen)

- **Exists:** `GET /api/users/{id}` and a four-field enrolment list.
- **Missing requirements:** payments, balances, access state, cohort (#29, #38), notices and restrictions, history. **#29 cannot close until M3, M5 and M6.**
- **Contract gaps:** payment pagination and minor units; extended enrolment fields.
- **Depends on:** M1; later M3, M5, M6.

### 6.4 Cohorts and Courses (courses partial, cohorts missing)

- **Missing requirements:** cohorts (#34); multiple instructors with periods (#37); publish rules and audit (#35); capacity; instructor portal resolution (#66, #78).
- **Contract gaps:** cohort `code` and response shapes; instructor role and capabilities; date boundary of an ending assignment.
- **Depends on:** #16, #20, #17; PD-2, PD-3.

### 6.5 Enrolments (missing)

- **Missing requirements:** list, filters, administrator enrolment, withdrawal, duplicate refusal, preserved history (#36); an enrolment status; honouring withdrawal everywhere enrolments are read.
- **Contract gaps:** write responses, re-enrolment, cohort correction, effect on payment start and settlement.
- **Depends on:** M3; [DB] 4.2; PD-4, PD-5.

### 6.6 Notices (missing)

- **Missing requirements:** per-user notices with active, resolved and archived states (#32); platform and cohort announcements with edit and withdraw (#40); reading by restricted students; notification delivery (#7).
- **Contract gaps:** the previous plan used one table and one endpoint set; [DB] has two resources.
- **Depends on:** M1, M3; #7; PD-7.

### 6.7 Audit Log (recording partial, viewer missing)

- **Missing requirements:** documented event list, targets that are not users, reason, before and after values, administrator-only viewer (#9); denial auditing for every admin endpoint (#41).
- **Contract gaps:** target fields, reason, redaction, event names.
- **Depends on:** [DB] section 9 for targets and reason; PD-1, PD-8.

---

## 7. Development safeguards

Every Phase 3 pull request must keep these. A change that cannot is stopped and raised, not worked around.

| ID | Safeguard | Rules | Guard |
|---|---|---|---|
| SG-1 | Server-side authorization | Every route has `auth:sanctum`, `active.enrollment`, `permission:…`; listed in `rbac.php` and [RBAC.md](../RBAC.md). The browser guard is never the control | `RbacMatrixTest`, `RoleRefusalTest`, a denial test per endpoint family |
| SG-2 | Payment concurrency | All of section 4.3. Writes touching enrolments or payments call `StudentPaymentLock::acquire` first and are not wrapped in `AccountProtection::change`. Money fields come only from payment calculation | Existing payment tests; new MySQL concurrency tests |
| SG-3 | Administrator protections | Account writes go through `AccountProtection::change`; the admin role comes only from invitation; protected and last administrator rules unchanged; session limits unchanged | `AdminProtectionTest`, `AdminPrivilegeTest`, `AdminActivationTest`, `SessionSecurityTest` |
| SG-4 | Audit integrity | Record inside the same transaction; no update, delete or purge path; never store passwords, tokens or keys; redact nested values | `AdminAuditLogTest`; route test showing no write verb |
| SG-5 | Data retention | No new destructive delete. States instead of deletion. New foreign keys on history use restrict. Existing delete guards extended | Delete-guard tests; migration review |
| SG-6 | Access restrictions | Decided only by `EnrollmentAccessService`. Payments never lift a manual restriction. Payment pages and payment start stay open to payment-restricted students. Legacy flags stay honoured until reviewed | `ManualRestrictionTest`, `EnrollmentAccess…` tests |
| SG-7 | Backward compatibility | Existing response fields and shapes unchanged; add fields; paginate old endpoints only when `per_page` is sent; migrations additive with a tested rollback | Contract tests against current responses |
| SG-8 | Production excluded | No production access, data, configuration, migration or deployment. Feature pull requests contain no build output ([Definition of Done](../DEFINITION_OF_DONE.md), ADR-004) | Review checklist |
| SG-9 | Review | `qd-required` for sign-in, roles, permissions, payments, restrictions, authorization-table migrations and security configuration; the author does not approve | [CODE_REVIEW.md](../CODE_REVIEW.md) |

---

## 8. Team ownership

### 8.1 Members

| Member | GitHub | Role | Phase 3 duty | Issues |
|---|---|---|---|---|
| 1 | `smile-prog-pixel` | Team lead, product owner | Decisions, scope, design approval, acceptance | #26, #27 done; final acceptance |
| 2 | `Queen-lateefah` | Configuration | CI, branching, environments, releases, backups; backup reviewer | #21 to #25, #101, #102, #106 to #108 |
| 3 | `Asiedu-Messiah` | Quality and security | Primary reviewer | #12, #93 to #96, #105; co-owner #41, #78 |
| 4 | `Rocksontech1` | Test lead | Strategy, cases, integration, role and payment testing, acceptance gate | #79 to #85 |
| 5 | `lankyghana` | Modernization lead 1 | **Admin Portal**, audit, payments, restrictions | #6 to #9, #11, #13, #28 to #50, #61 to #63, #78, #98, #99, #119 |
| 6 | `abigailnanama` | Modernization lead 2 | Student and Instructor portals, frontend integration, responsive behaviour | #2, #5, #14, #51 to #60, #64 to #77 |
| 7 | `Dadzie15` | Database | Schema, migrations, data safety | #11, #16 to #20; #43, #44 |
| 8 | `Sika-lab` | Documentation | API, database, architecture, user guides | #109 to #115 |
| 9 | `Saaddo026` | QA | Functional, regression, retest, release validation | #86 to #92 |

### 8.2 Ownership by milestone

Backend and frontend owners follow current issue assignments. The author writes unit and feature tests and updates documents in the same pull request.

| Milestone | Backend | Frontend | Database | Security review | Testing | Documentation |
|---|---|---|---|---|---|---|
| M0 Readiness (accountable: 1; CI: 2) | 5; failing tests: 9 | 5, 6 | 7 | 3 | 9, 4 | 8 |
| M1 Audit foundation | 5 | 5 | 7 | 3 | 9, 4 (#84) | 8 (#110) |
| M2 Users | 5 | 5 | 7 | 3 | 4 (#81, #84), 9 | 8 (#110, #112) |
| M3 Cohorts and courses | 5; #37 with 6 | 5; instructor side 6 (#66) | 7 | 3; 2 for #78 | 4, 9 | 8 (#111) |
| M4 Enrolments | 5 | 5 | 7 | 3 | 4 (#83), 9 | 8 |
| M5 Restrictions | 5 | 5; #63 with 6 | 7 | 3 | 4 (#83, #84), 9 (#90) | 8 |
| M6 Notices | 5; #7 with 6 | 5 (#62) | 7 | 3 | 4, 9 | 8 |
| M7 Dashboard | 5 | 5 | 7 (indexes) | 3 | 4 (#82), 9 | 8 |
| M8 Release readiness | 5 | 5, 6 (#14) | 7 (#20) | 3 | 4 (#85), 9 (#92) | 8 (#115); release setup: 2 |
| Track D Design system | none | 5 (proposed, support 6) | none | none | 9 | 8 |

Testing split: Member 4 owns strategy, cases, cross-cutting validation (#79 to #85). Member 9 owns per-feature testing, regression, defect reports and retest (#86, #87, #89 to #92). Test evidence (#114) is shared by 8, 9 and 4.

### 8.3 Conflicting or unclear ownership

| ID | Issue | Needed from Member 1 |
|---|---|---|
| O-1 | The previous plan gave admin screens to Member 6. The approved allocation assigns them to Member 5, while Member 6 holds "frontend integration" | Confirm Member 5, and what Member 6 supports |
| O-2 | No issue covers the admin design system or restyle | Raise one and name an owner |
| O-3 | #6, #7, #8, #13, #37, #63 have two owners (5, 6); #43, #44 (5, 7). The Definition of Done expects one | Name the lead of each |
| O-4 | #41 and #78 name Member 3 as co-owner and also primary reviewer | Backup reviewer (2) when 3 is an author |
| O-5 | Member 5 owns almost all Admin work and held 39 open issues at the allocation review (concentration accepted) | Confirm the sequence; one feature milestone at a time |
| O-6 | No open issue owns the 8 failing tests; #88 is closed | Assign (proposed: 9, review 3) |
| O-7 | #4, #10 and #15 are closed without recorded approval: the design and review sign-offs are blank and #4's only comment asks to keep it open | Record approval or reopen |
| O-8 | Backups: #108 is Member 2's; Phase 2.8 gives blocker B7 to Member 5 | Name one owner |
| O-9 | #62 and #63 are student screens assigned to Member 5 or shared, without an approved student design | Confirm owner and design source |
| O-10 | No production operator or second checker is named | Name two people |

---

## 9. Database dependencies

**Nothing here has been created.** Member 7 approves every change. [DB] is the intended source of truth; this plan follows it where the previous plan differed.

### 9.1 Reconciliation

| Subject | Previous plan | [DB] draft | This plan |
|---|---|---|---|
| Cohorts | name, dates, state | adds unique `code`, `description`, `archived_at` | Follow [DB] |
| Cohort courses | unique pair | cascade delete | Follow [DB]; API refuses removal while enrolments exist |
| Withdrawal | `withdrawn_at`, `withdrawn_by`, reason | `status` plus moment columns | Follow [DB]; actor and reason in the audit log (confirm) |
| Restrictions | `access_restrictions`; flag stays effective | `account_restrictions`; flag deprecated | Follow [DB] after legacy review; read both during transition |
| Notices | one `notices` table | `account_notices`, extended `announcements`, reads | Follow [DB] |
| Audit targets | `subject_type`, `subject_ref` | `target_type`, `target_id`, `reason` | Follow [DB] |
| Instructors | `starts_at`, `ends_at` | dates, `role`, `capabilities` | Follow [DB] |
| Permissions | configuration only | role and permission tables | Undecided (PD-12) |

### 9.2 Order needed by Phase 3

| Order | [DB] build step | Change | For | Note |
|---|---|---|---|---|
| 1 | 9 (#9) | Audit `target_type`, `target_id`, `reason` | M1 | **Proposed to move ahead**: it changes no existing data |
| 2 | 1 (#16) | Migration order fix | M3 | Needed for fresh MySQL installs |
| 3 | 2 (#20) | Restrict historical deletes | M3 | `qd-required` |
| 4 | 4 (#17) | Cohorts, `cohort_course`, `course_instructors`, `enrollments.cohort_id` | M3 | Backfills lead instructors |
| 5 | 4 (#17) | Enrolment `status` and moments | M4 | Separate migration. `paid` → `active`; `pending`, `failed` → `pending` |
| 6 | 7 (#18, #33) | `account_restrictions`, legacy flags | M5 | The design links it to `student_installments` (step 6). Add that key later, or build step 6 first |
| 7 | 8 (#7, #40) | `account_notices`, `announcements` changes, reads, `notifications` | M6 | `account_notices` sits in step 7; `qd-required` |

Rules for each: one concern per migration; never edit a migration that has run; up and down on MySQL or MariaDB; backfills checked on a copy of production data before merge (a request for that copy is an operator action, outside development).

---

## 10. Implementation sequence and API conventions

### 10.1 Sequence

```
M0 Readiness ─> M1 Audit foundation ─┬─> M2 Users and details ──────────────┐
                                     └─> M3 Cohorts and courses ─> M4 Enrolments ─> M5 Restrictions ─┤
                                              └─> M6 Notices ───────────────┤
                                                                            └─> M7 Dashboard ─> M8 Release readiness
Track D Design system: runs beside M1 to M7, starts when frames are available
```

Order of delivery with one backend and screen owner: M0, M1, M2, M3, M4, M5, M6, M7, M8. M3 schema review can run while M2 is built. If a decision or design is late, move that milestone later; do not substitute an invention.

Screens follow their frame. Where a frame is missing, deliver the API and tests and hold the screen.

### 10.2 API conventions [Proposed]

| Topic | Rule |
|---|---|
| Paths | New admin endpoints under `/api/admin/…`; existing paths unchanged |
| Access | `permission:admin.manage` unless stated |
| Errors | `{ message, code?, errors? }`. 401; 403 `FORBIDDEN` or `ACCOUNT_RESTRICTED`; 404 `NOT_FOUND`; 409 with code; 422; 429 |
| Lists | Laravel paginator (`data`, `current_page`, `per_page`, `total`, `last_page`); `per_page` 1 to 100, default 25 |
| Search | Trimmed, at most 100 characters, `%` and `_` escaped; sort columns allow-listed |
| Money | Existing fields unchanged; new fields integer `*_minor` with `currency` |
| Time | ISO 8601 UTC; calendar dates `YYYY-MM-DD` |
| Sensitive writes | `reason` required, 3 to 500 characters |
| Writes | One transaction including the audit record. No `DELETE` of records: use `POST …/{action}` |
| Output | Named fields only; never secrets, tokens or gateway payloads |

---

## 11. Milestones

Every milestone also meets the [Definition of Done](../DEFINITION_OF_DONE.md) and section 7.

### M0: Readiness

| Field | Detail |
|---|---|
| **Objective** | A trustworthy starting point |
| **Features** | None |
| **Backend** | Fix the 8 failing tests; agree section 10.2 and the M1 and M2 contracts |
| **Frontend** | Each developer installs declared dependencies so lint runs; frame export (5, 6) |
| **Database** | Review and sign the [DB] parts needed by M1 to M3 |
| **API contracts** | Agreement only |
| **Permissions** | None |
| **Security** | Start tasks S-1 and S-2 |
| **Acceptance** | Backend and frontend suites pass on `main`; CI starts, runs both and reports; PD-13 and O-6 answered; any Phase 2 work held elsewhere declared; branches start from `main` |
| **Tests** | Full baseline recorded, including MySQL concurrency |
| **Owners** | 1 accountable; 2 (CI), 9 (tests), 7, 3, 5, 6 |
| **Depends on** | Nothing |

Until CI runs, each pull request records local results in the Definition of Done format (PD-16).

### M1: Audit foundation and truthful admin screens

| Field | Detail |
|---|---|
| **Objective** | Every later admin action is recorded and viewable; admin screens stop showing false information |
| **Features** | **M1a (no schema):** audit list and detail API; audit of account, gateway, currency and fee changes; refused access on all admin routes; remove the empty enrolment routes (E-01); fix E-02, E-03, E-04, E-09. **M1b (after approval):** targets, reason, before and after; course, curriculum and certificate events; Audit Log screen |
| **Backend** | New audit controller; recursive redaction in `AuditTrail`; instrumentation; widen refusal recording in `PermissionMiddleware`; remove `apiResource('enrollments')` and its matrix rows |
| **Frontend** | Remove or disable inert controls and the false figure; sum only successful payments per currency and label the row limit; administrators return to `/admin-login` on 401; Audit Log screen and a reusable history list when a frame is confirmed |
| **Database** | M1a none. M1b: `target_type`, `target_id`, `reason`, index |
| **Permissions** | `admin.manage`, read only |
| **Security** | No write route; no credential values (gateway events list changed field names only); decide IP visibility and retention (PD-8); optional database-level append-only |
| **Acceptance** | A documented event list is implemented, each producing one entry; only administrators read; no route changes or removes an entry; denied admin calls recorded; removed routes no longer answer 200; no fabricated or mixed-currency figure remains in the screens touched |
| **Tests** | One per event; refusal for student, instructor and guest; nested redaction; filters and pagination; route list has no write verb; component tests |
| **Owners** | 5 (backend, screens), 7, 3, 9, 4, 8 |
| **Depends on** | M0 tests. M1b: Member 7 (order 1 in 9.2), frame (PD-1) |

**API contracts**

```
GET /api/admin/audit-logs
    ?event&category&actor_id&subject_id&email&source=api|console|seeder
    &target_type&target_id            (M1b)
    &from&to&page&per_page            newest first
200 paginator of
    { id, event, category, actor:{id,email}|null, subject:{id,email}|null,
      target:{type,id}|null, reason|null, source, ip_address|null, created_at }
GET /api/admin/audit-logs/{id}
200 item plus context (before?, after?, other safe keys)      404 NOT_FOUND
422 invalid filter or date range
```

`category` is the event prefix. Event names are `<area>.<action>`, at most 64 characters: `user.created|updated|role_changed|deactivated|reactivated|deleted`, `settings.gateway_updated|currency_updated|enrollment_fee_updated`, `course.created|updated|published|unpublished|archived|deleted`, `course.curriculum_saved`, `certificate.issued`. Existing `admin.*` names stay.

Export only if PD-8 approves: `GET /api/admin/audit-logs/export` with the same filters, required date range, row limit (422 `EXPORT_TOO_LARGE`), formula neutralisation, own rate limit, and an `audit.exported` entry.

### M2: User Management and User Details

| Field | Detail |
|---|---|
| **Objective** | Find any user and act safely on the account |
| **Features** | Server search, filters, pagination and counts; detail page with profile, enrolments, payments and history; deactivate, reactivate, cancel invitation; fix E-07, E-08, E-14, E-16; merge the Students page if PD-10 approves |
| **Backend** | Extend list and enrolments responses; new per-user payments endpoint; audit through M1; warn or refuse when an instructor with courses changes role |
| **Frontend** | Rebuild list; new `/admin/users/:id` with tabs; confirm dialogs showing server refusals; safe export; files within size limits; admin service layer |
| **Database** | None required. Index on `users.role`, `status` if Member 7 agrees |
| **Permissions** | `admin.manage` |
| **Security** | SG-3 on every write; no direct admin role; deciding whether to show protected status; payment data to administrators only; import (if approved) cannot create administrators |
| **Acceptance** | Partial name and email matches; role and status filters work alone and combined; 5,000 seeded users served one page per request without per-row queries; lifecycle actions audited; a deactivated user cannot sign in and keeps all records; reactivation restores access; escalation attempts refused |
| **Tests** | Filters, pagination, old response shape without `per_page`, escalation, CSV safety, component tests |
| **Owners** | 5, 3, 4, 9, 8 |
| **Depends on** | M1a; PD-6, PD-10, PD-12 |

**API contracts**

```
GET /api/users?role&status&search&per_page&page
    without per_page: unchanged array
    with per_page: paginator plus counts:{ by_role, by_status }
    item: existing fields plus pending_invitation:{expires_at}|null
GET /api/users/{id}                         existing fields plus the same addition
GET /api/users/{id}/enrollments             existing 4 fields plus course:{id,title}, currency,
    total_price, amount_paid, balance_due, payment_deadline, access:{overdue,manually_restricted}
GET /api/users/{id}/payments?per_page&page  (new)
    { id, course:{id,title}, amount, amount_minor, currency, status, payment_type, reference, created_at }
History: GET /api/admin/audit-logs?subject_id={id}
```

Existing writes keep their contracts: create, update, role, bulk role, deactivate, reactivate, cancel invitation, delete. Preserve 202 `ADMIN_ACTIVATION_REQUIRED`, 502 `INVITATION_NOT_SENT`, 403 `PROTECTED_EMAIL`, `PROTECTED_ADMIN` (400 on deactivate), 409 `LAST_ADMIN`, `USER_HAS_RECORDS`, `STATUS_NOT_REACTIVATABLE`, and 400 for acting on one's own account.

Import only if PD-6 approves: `POST /api/admin/users/import` (CSV: `name`, `email`, `role` student or instructor, `phone`; `dry_run`; at most 1 MB and 500 rows; no password column; all or nothing). Response `{ dry_run, total, created, errors:[{row,field,message}] }`. Needs working email.

### M3: Cohorts, courses and instructor assignment

| Field | Detail |
|---|---|
| **Objective** | Cohorts exist and instructor access follows dated assignments |
| **Features** | **M3a (no schema):** E-06 editing, E-12, E-15, course screen gaps. **M3b:** cohorts and course links. **M3c:** instructor assignments |
| **Backend** | Cohort and assignment models and controllers; **one instructor resolver** used by `CoursePolicy`, `AssignmentPolicy`, `AssignmentController`, `CourseController`, `EnrollmentAccessService`, the `Course` model and the user delete guard |
| **Frontend** | Cohort list, detail and form; instructor picker; course status and publish controls; instructor portal changes by Member 6 |
| **Database** | Orders 2 to 4 in 9.2 |
| **Permissions** | `admin.manage`; teaching routes keep `teaching.manage` plus the resolver |
| **Security** | Instructor boundary (#78); instructors never receive financial data; `courses.instructor_id` kept equal to the current lead in the same transaction. Capacity enforcement changes the payment path and needs a course-level locking design reviewed first |
| **Acceptance** | Create, edit, activate and archive cohorts; archived cohorts leave active lists and stay retrievable; archive keeps enrolments; assigning shows the course to the instructor; ending removes portal and API access; unpublishing keeps enrolments; admin start-date override preserved and documented; all audited |
| **Tests** | Backfill counts; access gained and lost on courses, assignments, submissions and files; duplicate and archived refusals; delete guards; migration up and down |
| **Owners** | 5, 6 (#37, #66), 7, 3, 4, 9, 8 |
| **Depends on** | M1; Member 7 approvals; PD-2, PD-3 |

**API contracts**

```
GET  /api/admin/cohorts?status&search&per_page      default: draft and active
GET  /api/admin/cohorts/{id}                        includes courses
     { id, code, name, description, starts_on, ends_on, status, archived_at,
       courses_count, enrollments_count }
POST /api/admin/cohorts  { code(max 32, unique), name, description?, starts_on, ends_on? }  201 draft
PUT  /api/admin/cohorts/{id}                        409 COHORT_ARCHIVED
POST /api/admin/cohorts/{id}/activate               409 INVALID_STATE
POST /api/admin/cohorts/{id}/archive {reason}       409 INVALID_STATE
POST /api/admin/cohorts/{id}/courses {course_id}    409 ALREADY_IN_COHORT, COHORT_ARCHIVED
DELETE /api/admin/cohorts/{id}/courses/{courseId}   409 COHORT_COURSE_HAS_ENROLLMENTS
GET  /api/admin/courses/{id}/instructors
POST /api/admin/courses/{id}/instructors
     { instructor_id, role: lead|assistant, starts_on, ends_on?, capabilities? }
     422 not an active instructor     409 ASSIGNMENT_OVERLAP
POST /api/admin/courses/{id}/instructors/{assignmentId}/end {ends_on, reason}
     409 LEAD_REQUIRED (the course would have no lead)
```

`DELETE` here removes a link, not a record of history. Proposed boundary: access while `starts_on <= today` and (`ends_on` is empty or after today). `capabilities` is stored but enforces nothing until its meaning is agreed.

### M4: Enrolments

| Field | Detail |
|---|---|
| **Objective** | Administrators see, create and withdraw enrolments without harming payments or history |
| **Features** | List and filters, detail, enrol, re-enrol, withdraw, correct cohort |
| **Backend** | New admin controller and service. **Enrol:** lock first; set `total_price`, `amount_paid` from successful payments, `balance_due`, deadline, `payment_status`, `status`, `has_active_enrollment`; activate a pending student, never a restricted one. **Settlement:** write `status` for new rows; never reactivate a withdrawn one. **Initiation:** refuse withdrawn enrolments. **Reads:** honour status in `EnrollmentAccessService` (it allows access when no row exists, so deny explicitly), `CourseAccess`, `PaymentController`, `BalanceController`, `CertificateController`, `StudentCoursesController`, `StudentAssignmentController`, `StudentDashboardController`, `AdminMetricsController`, `EnrollmentController`, `UserController`, `CourseController`, the `Course` model and `AppServiceProvider`. Delete guards still count withdrawn rows. Recalculate `has_active_enrollment` after withdrawal |
| **Frontend** | Enrolments screen, enrol and withdraw dialogs; link from user detail |
| **Database** | Order 5 in 9.2 |
| **Permissions** | `admin.manage` |
| **Security** | `qd-required`: changes the protected payment path |
| **Acceptance** | Filters by course, cohort and payment status; duplicate refused; withdrawal keeps submissions, grades and payments retrievable; withdrawn students lose course access; after every operation balance equals total less successful payments, never below zero; all audited |
| **Tests** | MySQL concurrency: enrol and withdraw against settlement and initiation; late confirmation after withdrawal; re-enrolment; each read site; backfill |
| **Owners** | 5, 7, 3, 4, 9, 8 |
| **Depends on** | M3; PD-4, PD-5 |

**API contracts**

```
GET /api/admin/enrollments?search&course_id&cohort_id&status&payment_status
    &access=ok|overdue|restricted&from&to&per_page&page
    { id, student:{id,name,email,status}, course:{id,title}, cohort:{id,code,name}|null,
      status, payment_status, enrolled_at, activated_at, withdrawn_at, completed_at,
      currency, total_price, amount_paid, balance_due, payment_deadline,
      access:{overdue,manually_restricted} }
GET  /api/admin/enrollments/{id}            item plus payments[]
POST /api/admin/enrollments {student_id, course_id, cohort_id?, payment_deadline?, reason}
     201 new, 200 re-enrolled
     409 ALREADY_ENROLLED
     422 NOT_A_STUDENT, ACCOUNT_RESTRICTED, COURSE_NOT_IN_COHORT, COHORT_ARCHIVED
POST /api/admin/enrollments/{id}/withdraw {reason}          409 INVALID_STATE
POST /api/admin/enrollments/{id}/cohort {cohort_id, reason} 422 COURSE_NOT_IN_COHORT
```

No money field is accepted. No update or delete route.

### M5: Restrictions

| Field | Detail |
|---|---|
| **Objective** | Restrict and release learning access, reversibly and with a record |
| **Features** | Apply, view, release a manual payment restriction; override only if PD-6a defines it; history on user detail and enrolment |
| **Backend** | Restriction service; `EnrollmentAccessService` honours **an active restriction or the legacy flag** until the transition ends; release clears both in one transaction under the student lock; payments never write either |
| **Frontend** | Restrict and release dialogs with reason; history; student explanation screen is #63 |
| **Database** | Order 6 in 9.2; legacy classification first |
| **Permissions** | `admin.manage` |
| **Security** | Never implemented as `users.status`, which would block sign-in and payment. Deactivation and security suspension stay with the account flows |
| **Acceptance** | The blocked functions are written and agreed, including assignment text, student dashboard and certificates; a restricted student signs in, sees payments and notices and can pay; each blocked function refused by the API; release restores access with data intact; apply, override and release record actor and reason |
| **Tests** | Allowed and denied per function; payment never lifts a manual restriction; legacy flag still honoured; backfill counts; concurrency with settlement |
| **Owners** | 5, 6 (#63), 7, 3, 4, 9, 8 |
| **Depends on** | M1, M4; PD-6a, PD-14 |

**Legacy flags (decide before any backfill).** [DB] converts every `access_locked = true` row to a manual restriction with `manual_only` release. Rows set automatically by old code would then never lift on payment. First count and classify them from a read-only copy, then choose to clear, convert with a payment release condition, or keep.

**API contracts**

```
GET  /api/admin/restrictions?user_id&enrollment_id&type&status&per_page
     { id, user:{id,name}, enrollment_id|null, type, source, reason, release_condition,
       starts_at, ends_at, status, applied_by, released_by, released_at, release_reason }
POST /api/admin/restrictions
     { user_id, enrollment_id|null, type:"payment", reason, starts_at? }      201
     manual restrictions release manually    409 ALREADY_RESTRICTED   422 ENROLLMENT_MISMATCH
POST /api/admin/restrictions/{id}/release  {reason}                           409 INVALID_STATE
POST /api/admin/restrictions/{id}/override {reason, ends_at?}                 only with PD-6a
```

Student refusal codes stay: `ACCESS_RESTRICTED`, `OUTSTANDING_BALANCE` with `manually_restricted`. Overriding an overdue block, which today has no record, is not covered until PD-6a. Automatic restriction and release (#47, #48) follow installments (PD-9).

### M6: Notices and announcements

| Field | Detail |
|---|---|
| **Objective** | Reach one user, one cohort or everyone, with a lifecycle |
| **Features** | Per-user notices; platform and cohort announcements; student read APIs; notification delivery through #7 |
| **Backend** | Models, admin and student controllers; delete guards |
| **Frontend** | Notices screen; user-detail tab; student display (#62) when its design is approved |
| **Database** | Order 7 in 9.2 |
| **Permissions** | `admin.manage`; new `notice.read.self` and `announcement.read`, added to `rbac.php` and RBAC.md |
| **Security** | Each user sees only items addressed to them; plain text; restricted students keep notice access. The `active.enrollment` chain blocks pending students (PD-7) |
| **Acceptance** | #32: place, read, update, resolve, archive; archived retained; audited. #40: platform items reach every active user, cohort items only members; edit and archive change what recipients see. **#40 stays open** until notifications (#7) and the dashboard display (#51) exist |
| **Tests** | Isolation between users and cohorts; states; expiry; restricted reading; script content shown as text |
| **Owners** | 5, 6 (#7), 7, 3, 4, 9, 8 |
| **Depends on** | M1, M3; PD-7; #7 |

**API contracts**

```
GET  /api/admin/notices?user_id&category&status&search&per_page
POST /api/admin/notices { user_id, category, title(max 191), message(max 5000),
       expires_at?, related_type?, related_id? }                         201
PUT  /api/admin/notices/{id}                    active only: 409 INVALID_STATE
POST /api/admin/notices/{id}/resolve | /archive
     category: informational|payment_reminder|payment_overdue|account_restriction
GET  /api/student/notices?per_page              own, active and unexpired
GET  /api/admin/announcements?audience&cohort_id&status&per_page
POST /api/admin/announcements { audience: platform|cohort, cohort_id?, title, content,
       publish_at?, expires_at? }                                        201 draft
PUT  /api/admin/announcements/{id}
POST /api/admin/announcements/{id}/publish | /archive
GET  /api/student/announcements
POST /api/student/announcements/{id}/read
```

Course announcements by instructors (#75) belong to Member 6.

### M7: Dashboard

| Field | Detail |
|---|---|
| **Objective** | Accurate platform state from one request |
| **Features** | Counts for users, courses, cohorts, enrolments; money per currency; overdue list; recent activity; quick actions that work |
| **Backend** | Extend metrics; fix E-05; SQL portable across SQLite and MySQL |
| **Frontend** | Dashboard to the confirmed frame; stop using the mixed total |
| **Database** | Indexes only where measured. Enrolment currency decision (D-7) |
| **Permissions** | `admin.manage` |
| **Security** | Financial figures to administrators only; no personal data beyond what lists need |
| **Acceptance** | Counts match the database for a seeded set; one API call; non-administrators refused; currencies never added together; collected totals reconcile with successful payments |
| **Tests** | Reconciliation, mixed currencies, overdue boundary, withdrawn enrolments excluded, both database engines |
| **Owners** | 5, 7, 3, 4, 9, 8 |
| **Depends on** | M1 to M5; PD-9, PD-11 |

**API contract** (existing keys unchanged; `total_revenue` kept but deprecated)

```
GET /api/admin/metrics?months=1..24
{ metrics:{ …existing, users_by_role, courses_by_status, cohorts_by_status, enrollments_by_status },
  money:[{ currency, collected_minor, outstanding_minor, overdue_minor, overdue_enrollments }],
  overdue:[ up to 10: { enrollment_id, student:{id,name}, course:{id,title}, currency,
                        balance_minor, payment_deadline } ],
  recent_activity:[ up to 10: { id, event, actor_email, created_at } ],
  trend, top_courses, recent_enrollments }
```

### M8: Integration and release readiness

| Field | Detail |
|---|---|
| **Objective** | Phase 3 is demonstrably ready for a release decision. **It does not deploy** |
| **Features** | None new |
| **Backend** | Inventory of admin endpoints with their checks (#41) |
| **Frontend** | Responsive and accessibility pass (#14), including the zoom lock in `index.html` |
| **Database** | Migration and rollback rehearsal on a copy (#20) |
| **API contracts** | `docs/API.md` and RBAC.md complete (#110) |
| **Permissions** | Review of all new routes |
| **Security** | Open findings resolved or accepted by a named owner |
| **Acceptance** | Every selected issue's criteria pass or are formally deferred; denial case for each endpoint family; build, deployment and rollback plan written |
| **Tests** | Full regression, MySQL suites, workflow cohort → course → enrol → pay → restrict → notice → release (#91), acceptance (#85), release validation (#92) |
| **Owners** | 4, 9, 3, 2, 7, 8, 5, 6 |
| **Depends on** | All selected milestones |

Production release additionally requires every item in section 4.5. A new bundle against an old backend, or the reverse, breaks screens: backend, bundle and migrations are released together.

### Track D: Design system and admin shell

| Field | Detail |
|---|---|
| **Objective** | Admin screens match the approved design |
| **Features** | Tokens, Nunito Sans and Geist Mono, one navigation list, table, chip, dialog, filter, empty and error components; E-10 |
| **Backend, database, API** | None |
| **Frontend** | Tokens as CSS variables read by Tailwind; admin area only until other portals are approved; fonts loaded in `index.html` and `app.blade.php` |
| **Permissions and security** | Existing guard unchanged |
| **Acceptance** | Matches confirmed frames at agreed widths; keyboard and contrast checks; other portals visually unchanged |
| **Tests** | Component and visual regression |
| **Owners** | 5 (proposed), support 6; 9, 8 |
| **Depends on** | Frames (PD-1); issue and owner (O-2). Do not take colours or sizes from the old theme or the preview image |

---

## 12. Technical dependencies and risks

### 12.1 Dependencies

| Needs | Blocks |
|---|---|
| Green tests and working CI | Reliable review of every milestone |
| Design frames | Track D and new screen layouts |
| [DB] sign-off and migrations | M1b, M3 to M7 |
| #7 notifications | Closing #40 |
| #66 instructor resolution (Member 6) | M3c acceptance |
| Installments (#18, #42 to #46) | Automatic restriction (#47, #48), overdue installments (#38) |
| Working email | Invitations, import |
| Join of backend and bundle release (#101) | Any release |

### 12.2 Risks

| Level | Risk | Mitigation |
|---|---|---|
| Critical | R-00 remains open on production | Handle under its own authorization, now |
| High | Enrolment or restriction writes corrupt balances | SG-2; MySQL tests |
| High | Legacy lock flags become permanent restrictions | PD-14 before backfill |
| High | Withdrawal missed at one read site leaves access open | Test each site; consider one query scope |
| High | `main` red, unprotected, without CI | M0 |
| High | Unreviewed merges (#118, #133) | S-1, S-10 |
| High | Building from unseen or archived frames | Section 5 rule |
| Medium | Member 5 is the single owner of most work | Sequence; name support (O-1) |
| Medium | Instructor change widens or removes access | One resolver; security review |
| Medium | Audit log gathers personal data | Redaction and retention |
| Medium | Dependency advisories noted on #106 (2026-11-29, not rechecked) | Members 2 and 3 triage |

---

## 13. Readiness assessment

**Result: partly ready.** Development may start on M0 and M1a. Other work has named blockers. Production is **blocked**.

| Area | State | Blocker |
|---|---|---|
| Authorization to develop | Ready | Record it in the repository (PD-18) |
| Code foundation | Ready | |
| Test and CI baseline | **Not ready** | 8 failures; CI does not start |
| Design | **Not ready** | Cover page only; three modules not listed |
| Database design | **Not ready** | Draft, unsigned |
| Product decisions | **Not ready** | Section 15 |
| Ownership | Mostly ready | Section 8.3 |
| Production release | **Blocked** | Section 4.5; R-00 open |

| Milestone | Can start? |
|---|---|
| M0 | Yes |
| M1a | Yes (merge after the baseline is green) |
| M1b | After Member 7's approval; screen after a frame |
| M2 | Backend after M1a; screen after frames |
| M3a | Yes, after M1a |
| M3b, M3c, M4, M5, M6 | No: approvals and decisions |
| M7 | No: depends on M3 to M5 |
| M8 | No |

---

## 14. Recommended first milestone

**M1a, audit foundation without schema change**, beside the M0 baseline repair.

| Step | Work | Owner |
|---|---|---|
| 1 | Fix the 8 failing tests and restore CI (M0) | 9, 2 |
| 2 | Recursive redaction and the documented event list | 5, review 3 |
| 3 | Read-only audit list and detail API | 5 |
| 4 | Audit account and payment-setting changes; refused admin access | 5 |
| 5 | Remove the empty enrolment routes; fix the false and inert controls | 5 |

Why first: #30 and #33 depend on audit recording (#9); it needs no new table and no design frame for its server work; it closes the gap that payment gateway changes leave no record; and it changes neither payment logic nor access rules.

---

## 15. Decisions needing Member 1

| ID | Decision | Recommendation | Needed by |
|---|---|---|---|
| PD-1 | Authoritative frames, including Enrolments, Notices, Audit Log; provide access or export | Export v2 frames | M1b screen, Track D |
| PD-2 | Cohort rules: several courses per cohort, retake in a later cohort, cohort price or dates | Follow [DB]; no cohort pricing | M3b |
| PD-3 | Several instructors with periods now, or one first | Follow #37 and [DB] | M3c |
| PD-4 | Administrator enrolment without payment: price, deadline, email, approval | Course price, deadline defaults to course start | M4 |
| PD-5 | Withdrawal: access, balance, money paid, later payment, re-enrolment credit | Record money, never auto-reactivate | M4 |
| PD-6 | Is user import wanted, and for which roles | Defer | M2 |
| PD-6a | Blocked learning functions; may an overdue block be overridden | Write the list; defer override | M5 |
| PD-7 | Notice categories and expiry; may pending students read; who "every active user" is | Follow [DB] categories | M6 |
| PD-8 | Audit export, retention, who sees IP addresses | No export yet | M1 |
| PD-9 | Are installments (#42 to #48) and payment reports (#39) in Phase 3 | Separate phase; mark the dependent #38 and #47 criteria deferred | M5, M7 |
| PD-10 | Navigation for existing pages; merge Students into Users | Merge once covered | M2 |
| PD-11 | Metric definitions, currencies, which students count | Per currency | M7 |
| PD-12 | Permission levels and role tables (#31, [DB] section 3), or keep the configuration matrix | Keep configuration in Phase 3 | M2 |
| PD-13 | Admin frontend owner and Member 6's support (O-1, O-2, O-3) | Member 5, as approved | M0 |
| PD-14 | Treatment of legacy lock flags (with 3, 7) | Classify before converting | M5 |
| PD-15 | Add the SRS to the repository | Yes (Member 8, #109) | M0 |
| PD-16 | Branch protection cost; evidence rule while CI is down | Local evidence on each pull request | M0 |
| PD-17 | Resolve O-4 to O-10 | As proposed in 8.3 | M0 |
| PD-18 | Record that development is authorized while release stays blocked | Record on a tracked issue | M0 |

---

## 16. Security review tasks for Member 3

| ID | Review | When |
|---|---|---|
| S-1 | Outstanding Phase 2 reviews: R-01 to R-04, merge choices, #118, the later proxy change #124 | Now; blocks release |
| S-2 | R-00 containment and account audit, with a named operator and second checker, under separate authorization | Now |
| S-3 | Audit read API: exposure, IP addresses, nested redaction, retention, database-level append-only | M1 |
| S-4 | Refused-access recording and the admin endpoint inventory (#41) | M1, M8 |
| S-5 | User lifecycle and roles: escalation, protected status display, export injection (E-07), import | M2 |
| S-6 | Instructor boundary and assignment resolver (#78); backup reviewer where co-author | M3 |
| S-7 | Enrolment writes and changes to the payment path; capacity locking design | M3, M4 |
| S-8 | Restrictions, legacy flag transition, unrestricted student endpoints | M5 |
| S-9 | New student permissions, audience isolation, script injection | M6 |
| S-10 | Retrospective review of #133 | M0 |
| S-11 | Policy: password re-confirmation for high-impact actions, multi-factor sign-in, limits for export and import | Before M2 |
| S-12 | Every migration marked `qd-required` | M3 to M6 |

---

## 17. Database approvals for Member 7

| ID | Approval or decision | Needed by |
|---|---|---|
| D-1 | Sign the [DB] sections used by Phase 3 (also needs Member 3 and the modernization leads) | M0 to M3 |
| D-2 | Move the audit columns (step 9) ahead of steps 1 to 8 | M1b |
| D-3 | Migration order fix (#16) and `restrict_historical_record_deletes` (#20) | M3 |
| D-4 | Cohort, assignment and enrolment migrations with backfills; one concern per file | M3, M4 |
| D-5 | Restrictions: handle the `student_installments` dependency; legacy flag classification | M5 |
| D-6 | Notice, announcement, read and notification migrations | M6 |
| D-7 | Enrolment currency: store it, or define outstanding by currency another way | M7 |
| D-8 | Whether withdrawal actor and reason need columns or the audit log is enough | M4 |
| D-9 | The two Phase 2 migrations (blocker B8, approval blank) | Release |
| D-10 | Indexes for list screens: users, payments, audit log | M1, M2, M7 |
| D-11 | New history foreign keys restrict, and join both delete guards | M3 to M6 |
| D-12 | Account status values: agree timing with code changes (X-5) | Before any value change |
| D-13 | Correct "Laravel 11" in [DB] section 13 to Laravel 12 | Sign-off |

---

## 18. Conflicts with the previous plan

| # | Previous plan (2026-11-30) | Verified now | Handled by |
|---|---|---|---|
| 1 | Assessed `765b257`; `main` differed by documents only | `main` is `a8bd010`, 34 commits later, with test and frontend changes | Section 3.1 |
| 2 | Implementation not authorized | Development authorized; release blocked | Header, section 13 |
| 3 | Allocation unsigned; no definition of done | Both recorded on 2026-11-30 | Section 8 |
| 4 | Member 6 builds admin screens | Approved allocation gives them to Member 5 | O-1, PD-13 |
| 5 | Proposed its own tables M1 to M8 | [DB] draft differs on most | Section 9.1 |
| 6 | No parallel permission mechanism | [DB] adds role and permission tables | PD-12 |
| 7 | One `notices` table and endpoint set | Two resources | M6 |
| 8 | Audit `subject_type`, `subject_ref` | `target_type`, `target_id`, `reason` | M1 |
| 9 | Restriction routes under an enrolment; flag remains effective | Account-wide restrictions possible; flag deprecated | M5 |
| 10 | Noted old lock flags as a labelling risk | Old code set them automatically; the draft backfill would make them permanent | PD-14 |
| 11 | Administrator enrolment sets `has_active_enrollment` | Also needs `total_price`, recalculated amounts, settlement and read-site changes | M4 |
| 12 | Enrolment routes at `/api/enrollments` | Empty routes removed in M1; new ones under `/api/admin/enrollments` | M1, M4 |
| 13 | Dashboard overdue and money from existing data | Enrolments have no currency; installments absent | D-7, M7 |
| 14 | Did not record the curriculum replace-all, slug or ignored instructor behaviour | E-12 to E-16 | Section 3.13 |
| 15 | Cited 438 backend and 20 frontend tests passing | 481 backend with 8 failing; 95 frontend passing | Section 3.12 |
| 16 | Zoom block described as affecting the app | Found in `index.html`; not in the served `app.blade.php` | M8 |
| 17 | Start conditions made all of Phase 2 a gate for development | The gate now applies to release only | Section 4.5 |
| 18 | The brief (not the plan) says Phase 2 changes are uncommitted | None in this clone | Section 4.1 |
