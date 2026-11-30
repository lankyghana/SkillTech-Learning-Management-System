# Phase 2: Critical Backend Fixes

**Project:** SkillTech Cohort Enrollment & Learning Management Platform
**Prepared for:** Member 5 (Modernization Lead 1) and the development team
**Date:** 2026-11-28
**Base:** branch `main`, commit `d7ac41c`. Changes are in the working tree; nothing is committed or pushed.
**Builds on:** [PHASE_1_BACKEND_ASSESSMENT.md](PHASE_1_BACKEND_ASSESSMENT.md) (finding IDs below come from it)

## 1. Status

All seven issues were reproduced by new tests on the unfixed code and are fixed in application code. **Do not deploy before the actions in section 2 are done.**

| # | Task | Severity | Status | Still open |
|---|---|---|---|---|
| 1 | Signed-in payment initiation | Critical | **Fixed** | Frontend retest |
| 2 | Signed-in payment verification | Critical | **Fixed** | Not tested against real Paystack or under real concurrency |
| 3 | Destructive course deletion | Critical | **Fixed in the API** | Database cascades remain (Member 7) |
| 4 | Instructor ownership | Critical | **Fixed** | Frontend retest |
| 5 | Manual restrictions | High | **Fixed** | Release decision on old lock flags; no screen or API to set or lift a manual restriction |
| 6 | Paid lesson content | High | **Fixed** for lessons, resources, sessions | Assignments not payment-gated; uploaded files are public URLs |
| 7 | Admin escalation by registration | High | **Fixed** | Existing admin accounts need an audit |

No database migration, dependency, environment variable or frontend file was changed. No real payment transaction was made.

## 2. Before deployment

### 2.1 Review old `access_locked` flags (Member 5 to decide, Member 7 to execute)

The old code set `enrollments.access_locked` automatically when a student was overdue, and cleared it on payment. The new code treats the flag as **manual only** and never changes it on payment. Flags set automatically by the old code therefore **stay set after the student pays**, and the two kinds cannot be told apart from the data.

Read-only review query:

```sql
SELECT id, student_id, course_id, balance_due, payment_deadline, updated_at
FROM enrollments
WHERE access_locked = 1
ORDER BY updated_at;
```

The current application has no screen or endpoint that sets this flag by hand. If administrators confirm that nobody has set it directly in the database, every existing flag is automatic and can be cleared with a one-time, approved update after a backup. Overdue students remain blocked after such an update, because overdue status is now calculated on each request. **No data has been modified.**

### 2.2 Audit administrator accounts

The fix stops new escalations but does not demote anyone. The old code could have promoted whoever registered an allowlisted email.

```sql
SELECT id, email, role, created_at, updated_at FROM users WHERE role = 'admin';
```

Confirm each account belongs to the right person. For any that does not, change the role **and delete its access tokens**. If its email is in `ADMIN_EMAILS`, remove it from that list first, otherwise the API will refuse to demote it.

### 2.3 First-admin setup has changed

`ADMIN_EMAILS` no longer grants admin rights. It now only protects existing admins from demotion. Create or promote an admin from the server:

```
php artisan app:bootstrap-admin --email=<address> --password=<new password> --force
```

An allowlisted account that is not already `role = 'admin'` loses the admin access it previously had through the list.

### 2.4 Coordinate the frontend release (Member 6)

See section 6. The instructor delete button and `AdminRegister.tsx` will misbehave against the new API.

## 3. Fixes

### Task 1: Signed-in payment initiation (SEC-01)

- **Root cause:** `/api/payments/initiate` is public, so the default `web` guard ran and `$request->user()` ignored bearer tokens. Signed-in students got 401, and the frontend then logged them out. The existing test used `Sanctum::actingAs()`, which changes the default guard and hid the problem.
- **Fix:** the controller asks the Sanctum guard explicitly. Guest checkout with an enrollment intent is unchanged.
- **Security and rules now enforced:**
  - A signed-in user cannot use another user's enrollment intent.
  - Only student accounts can pay; restricted accounts cannot, and their status is never reset to `pending`.
  - Without an intent, the student must be active and enrolled. Locked or overdue students can still pay.
  - An existing enrollment cannot be charged the enrollment fee again.
- **Newly reachable:** an active student can now start payment for a second course.

### Task 2: Payment verification (SEC-01, SEC-09, SEC-10, part of SEC-15)

- **Root causes:** the same guard problem on `/api/payments/verify`; every provider result other than `success` (including in-progress states and provider errors) was stored as `failed`; payment status and fulfilment were saved separately without locks.
- **Fix:** verification and webhook now share `PaymentSettlement`:
  - Status comes only from the server-side Paystack call. Amount and currency are checked.
  - `failed` and `reversed` mark the payment failed. Other unfinished states leave it unchanged.
  - If Paystack cannot be reached or returns an error, nothing changes.
  - The payment row is locked, a successful payment is never downgraded, and status plus enrollment are saved in one transaction, so a failed fulfilment can be retried.
  - The confirmation email is claimed once and queued after commit. If queuing fails, the payment stands and a later verification retries.
  - The redirect link signs a guest in at most once (including old links without a state token), and only into an active student account.
- **Preserved:** payment records, references, the Paystack integration, and the early 200 for already-successful webhooks.

### Task 3: Course deletion (SEC-02)

- **Root cause:** hard delete with cascading foreign keys; owner instructors could delete their published courses.
- **Fix:** only administrators can delete. Deletion is refused with 409 if the course has any enrollment, payment (any status), certificate or submission. The response lists the counts and suggests archiving. Archiving uses the existing `PUT /api/courses/{id}` with `status: archived`.
- A course with none of those records can still be deleted; its modules, lessons, sessions and resources go with it.
- **Not fixed:** the database still cascades. Deleting a user (SEC-07) or an assignment with submissions still destroys records.

### Task 4: Instructor ownership (SEC-03)

- **Root cause:** assignment and grading endpoints checked the role only.
- **Fix:** new `CoursePolicy` and `AssignmentPolicy`, applied to list, create, view, update, delete, view submissions and grade.

| Action | Instructor rule (admins can do all) |
|---|---|
| View assignment and submissions, grade | Teaches the assignment's course |
| List | Only those courses' assignments |
| Create, or move into a course | Teaches the target course |
| Update, delete | Teaches the assignment's course (changed on 2026-11-29 by team decision; before, only its creator while still teaching the course) |
| Assignment with no course | Creator only |

### Task 5: Manual restrictions (SEC-08, part of SEC-06)

- **Root cause:** one column served both automatic and manual locks, and every payment overwrote it. Payment also forced the account to `active`.
- **Fix:** overdue status is calculated on each request (balance owed and deadline reached). `access_locked` is the manual flag and payments never change it on an existing enrollment. Payment activates only `pending` or blank account statuses; any other status is treated as an administrative restriction and left alone.
- Both balance middlewares, the balance summary and the curriculum use one class, `CourseAccess`.
- **Limits:** no application path now sets or removes a manual restriction, so only someone with database access can. Management endpoints and a proper restriction table are later work (CH-09). Payment still records the money for a restricted account.

### Task 6: Paid lesson content (SEC-04)

- **Root cause:** the public curriculum endpoint returned lesson `content`; resource and session controllers allowed any instructor (not reachable through current routes).
- **Fix:** the course outline stays public (titles, descriptions, topics, outcomes). `content` is returned only to admins, the assigned instructor, or a student who is enrolled, active, past the start date, not overdue and not restricted. Resource and session controllers now check course ownership or enrollment. The public catalogue is unchanged.
- **Not fixed:** assignments are not payment-gated (SEC-12); resource files on the public disk are reachable by anyone with the URL (SEC-20).

### Task 7: Admin escalation (SEC-05, part of SEC-19)

- **Root cause:** registration and login promoted any allowlisted email to admin, and `isAdmin()` trusted the allowlist on its own.
- **Fix:** promotion removed from both; admin rights come only from `users.role`. Role endpoints protect only existing allowlisted admins (now including `PUT /api/users/{id}`) and no longer promote allowlisted non-admins. The CLI command requires a password to promote an existing account and revokes its tokens, so a pre-registered account cannot keep its credentials.
- **Not fixed:** an admin can still demote themselves or the last non-allowlisted admin.

## 4. API behaviour changes

| Endpoint | Situation | Before | After |
|---|---|---|---|
| `POST /payments/initiate` | Signed-in student, no intent | 401 | 200 |
| | Token belongs to someone other than the intent owner | 200 | 403 |
| | Non-student account | 200 with intent | 403 |
| | Restricted account | 200 or 422 with intent | 403 `ACCOUNT_RESTRICTED` |
| | Signed in, not activated, no intent | 401 | 403 with `next_step` |
| | Enrollment fee on existing enrollment, no intent | 401 | 422 `ALREADY_ENROLLED` |
| `POST /payments/verify` | Signed-in owner, no state token | 403 | 200, `token: null` |
| | Signed in as another user, with a valid state | 200 | 403 |
| | Payment unfinished or abandoned | 402, marked failed | 402 `PAYMENT_PENDING`, stays pending |
| | Paystack error or unreachable | Marked failed, or 500 | 502, unchanged |
| | Guest, account not an active student | 200 with token | 200, `token: null` |
| | Second guest use of an old link without state token | New token | 409 `VERIFY_LINK_USED` |
| `POST /webhooks/paystack` | Provider does not yet confirm | 400, marked failed | 409, stays pending |
| | Provider or fulfilment error | 400 marked failed, 502, or 500 half saved | 502, rolled back |
| `DELETE /courses/{id}` | Instructor | 200 for own published course | 403 |
| | Admin, course has records | 200 | 409 `COURSE_HAS_RECORDS` with `records` |
| `/assignments*`, `POST /submissions/{id}/grade` | Instructor outside the rules in Task 4 | Allowed | 403; list is filtered |
| `GET /courses/{id}/curriculum` | Not entitled | Content returned | `content: null` |
| | All callers | - | New `content_access: {allowed, reason}` |
| | Unpublished course | 404 even for admins with a token | Admin, assigned instructor, enrolled users |
| Resources and sessions | Manual lock, not overdue | 403 `OUTSTANDING_BALANCE` | 403 `ACCESS_RESTRICTED` |
| | Overdue | 403 `OUTSTANDING_BALANCE` | Same, plus `manually_restricted` |
| `GET /courses/{id}/balance-summary` | `access_locked` | Stored flag | Overdue **or** manual; new `manually_restricted` |
| `POST /register`, `POST /login` | Allowlisted email | Promoted to admin | Ordinary student; admin login gives 403 `ROLE_MISMATCH` |
| `GET /admin/check` | Allowlisted non-admin exists | `exists: true` | `exists: false` |
| `PUT /users/{id}` | Role change on allowlisted admin | Applied | Role ignored, other fields saved |

`content_access.reason` values: `UNAUTHENTICATED`, `NOT_ENROLLED`, `ENROLLMENT_INCOMPLETE`, `COURSE_NOT_STARTED`, `OUTSTANDING_BALANCE`, `ACCESS_RESTRICTED`.

## 5. Files

All paths are under `backend/`.

| File | Change | Task |
|---|---|---|
| `app/Http/Controllers/Api/PaymentController.php` | Guard, initiation rules, verification, fulfilment, email claim | 1, 2, 5 |
| `app/Http/Controllers/Api/WebhookController.php` | Uses shared settlement | 2 |
| `app/Support/Payments/PaymentSettlement.php` (new) | Shared outcome rules and transaction | 2 |
| `app/Support/Payments/GatewayUnavailableException.php` (new) | "Outcome unknown" error | 2 |
| `app/Support/Payments/PaystackGateway.php` | Errors no longer read as failed payments | 2 |
| `app/Http/Controllers/Api/CourseController.php` | Deletion guard | 3 |
| `app/Policies/CoursePolicy.php`, `AssignmentPolicy.php` (new) | Ownership rules | 4, 6 |
| `app/Http/Controllers/Api/AssignmentController.php`, `SubmissionController.php` | Apply policies | 4 |
| `app/Support/CourseAccess.php` (new) | Overdue, manual lock and content rules | 5, 6 |
| `app/Http/Middleware/EnsureEnrollmentBalanceCleared.php`, `EnsureSessionEnrollmentBalanceCleared.php` | Use `CourseAccess` | 5 |
| `app/Http/Controllers/Api/BalanceController.php` | Effective and manual lock fields | 5 |
| `app/Http/Controllers/Api/CurriculumController.php` | Content gating | 6 |
| `app/Http/Controllers/Api/CourseResourcesController.php`, `CourseSessionsController.php`, `SessionsController.php` | Ownership or enrollment | 6 |
| `app/Http/Controllers/Api/AuthController.php`, `UserController.php` | Escalation removed, role protection | 7 |
| `app/Models/User.php` | Admin by role only; restriction helper | 5, 7 |
| `routes/console.php` | Safer admin bootstrap | 7 |
| `tests/TestCase.php` | Blocks all unfaked outbound HTTP in tests | Safety |
| `tests/Concerns/CreatesPlatformData.php` and 7 test files (new) | Regression tests | All |
| `tests/Feature/SessionsApiTest.php` | Unique course titles in the test helper | Test only |

## 6. Coordination required

### Member 6: frontend

The committed bundle in `backend/public/app/` was not tested against these changes.

| Item | Action |
|---|---|
| Instructor course deletion (`services/instructor.ts`) now returns 403 | Hide or disable the control |
| `pages/auth/AdminRegister.tsx` still offers to create an admin; it now creates a pending student and the following admin login fails. A text search of the committed bundle found no `/admin/check` call | Remove the page or replace it with CLI instructions |
| New code `ACCESS_RESTRICTED` is not handled by either API client | Show a "contact an administrator" message |
| `ACCOUNT_RESTRICTED`, `ALREADY_ENROLLED`, `PAYMENT_PENDING`, `COURSE_HAS_RECORDS` | Show suitable messages; offer retry for pending payments and archive for blocked deletion |
| A leftover token from another account in the browser now blocks guest checkout with 403 | Clear the stored token when onboarding starts |
| A link opened while signed in as another account gets 403 | Ask the user to sign out |
| Balance payment (`PayBalance.tsx`) | Retest end to end |
| Admin curriculum editor | Retest load and save. Source and bundle send the token on load, so admins should still receive content |
| Any view of lesson content | Handle `content: null` and `content_access` |

### Member 7: database (none created; each needs approval)

| Change | Reason |
|---|---|
| Restrict instead of cascade deletes on payments, enrollments, certificates, submissions and grades (CH-01) | The API guard does not protect other deletion paths |
| Restriction records with source, reason and actor; retire `access_locked` (CH-09) | Manual restrictions need history and management |
| Approved cleanup of old lock flags (section 2.1) | Data change, not schema |
| Defined `users.status` values (CH-03) | Any value other than `pending`, `active` or blank now counts as restricted |

### Member 3: security and design review

Please review `PaymentSettlement`, the single-use sign-in link in `verify`, `CourseAccess`, the two policies and the admin changes. Decide whether assignments should be payment-gated, how files should be protected, and whether payment links should sign users in at all.

### Members 4 and 9: testing

Run a Paystack test-mode checkout and webhook, concurrent verify and webhook on MySQL or PostgreSQL, and the frontend flows in the table above.

### Member 8: documentation

Update API and payment documents from section 4, and the deployment guide from section 2.3.

## 7. Testing

### 7.1 How tests were run

One file per command with PHPUnit 11.5 and in-memory SQLite. Paystack was faked; `tests/TestCase.php` rejects any unfaked HTTP request. New tests that check authentication send real bearer tokens.

```
php vendor/bin/phpunit --do-not-cache-result tests/Feature/<File>.php
```

### 7.2 Results on the final code

| File | Tests | Assertions | Result | On unfixed code |
|---|---|---|---|---|
| `PaymentInitiationAuthTest` (new) | 10 | 30 | Pass | 7 of 10 failed |
| `PaymentVerificationTest` (new) | 14 | 67 | Pass | 10 of 12 failed (2 tests added later) |
| `CourseDeletionTest` (new) | 5 | 28 | Pass | 3 of 5 failed |
| `InstructorOwnershipTest` (new) | 9 | 39 | Pass | 7 of 9 failed |
| `ManualRestrictionTest` (new) | 5 | 24 | Pass | 4 of 5 failed |
| `LessonContentAccessTest` (new) | 8 | 86 | Pass | 8 of 8 failed (see note) |
| `AdminPrivilegeTest` (new) | 7 | 33 | Pass | 6 of 7 failed |
| `BalancePaymentInitiationTest` | 1 | 7 | Pass | Passed |
| `PaymentBalanceTest` | 1 | 9 | Pass | Passed |
| `PaymentInitiationIdempotencyTest` | 1 | 11 | Pass | Passed |
| `SessionsApiTest` | 5 | 13 | Pass | 1 error |
| `AuthTest` | 1 | 5 | Pass | Passed |
| `AuthRoleMismatchTest` | 3 | 10 | Pass | Passed |
| `Feature/ExampleTest` | 1 | 1 | Pass | Passed |
| `Unit/ExampleTest` | 1 | 1 | Pass | Passed |
| **Total** | **72** | **364** | **All pass** | |

Notes:

- Some failures on unfixed code were caused by an earlier defect hiding the behaviour under test (for example, signed-in verification returned 403 before reaching the status checks). The count is not a count of separate defects.
- In the lesson content run, one failure came from a missing currency setting in the test itself. The test was corrected afterwards.
- The two tests added after the fix (unreachable provider, email queue failure) were not run against the unfixed code.
- The `SessionsApiTest` error was the duplicate course title defect (BUG-04). Only the test data was changed; **BUG-04 is still open**.
- All 32 changed or new PHP files passed `php -l`.

### 7.3 Not run or not verified

- The suite as a single command (every backend test file was run individually).
- Frontend tests, Playwright or Cypress, application builds, static analysis, security scans, dependency audits, benchmarks.
- Real Paystack calls.
- Concurrency: SQLite ignores row locks, so the locking added here is **untested**.
- MySQL or PostgreSQL behaviour.
- The frontend, including the committed production bundle, against the new API.

## 8. Remaining risks

| Risk | Ref |
|---|---|
| Deleting a user, or an assignment with submissions, still destroys records | SEC-07, DB-01 to DB-03 |
| A superseded checkout can still be paid; overpayment, refunds and disputes are not tracked | SEC-14 |
| No reconciliation job: a pending payment is settled only by verification or webhook. Payments wrongly marked failed before this fix can be re-verified but are not revisited automatically | SEC-09 |
| Two simultaneous requests for a course with no enrollment yet may still create two pending payments (untested) | - |
| Sign-in state token has no expiry and travels in the callback URL | SEC-15 |
| Webhook signature compared with `!==` rather than `hash_equals` | SEC-23 |
| Payment list still returns raw provider data and token hash to admins' browsers | SEC-16 |
| Assignments, submissions and course dashboard (module titles) ignore balance restrictions | SEC-12 |
| Uploaded resource files are public | SEC-20 |
| No account deactivation endpoint; status is not enforced for staff | SEC-06 |
| `ADMIN_EMAILS` is read with `env()`; with cached config the demotion protection is lost | SEC-22 |
| Admin can demote themselves | SEC-19 |
| `PaymentSettlement` calls fulfilment on the controller; move both into a payment service later | TD-02 |

No Phase 3 features (installments, notifications, new portal functions) were started.
