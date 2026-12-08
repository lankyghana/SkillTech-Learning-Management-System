# Issues #3, #30, #41 and #45: implementation and stabilization report

Status date: 2026-12-07. **Nothing here is merged, deployed or run in production.** The frontend changes are source only: the served bundle in `backend/public/app` was not rebuilt.

Behaviour is described in [AUTHENTICATION.md](../AUTHENTICATION.md), [API.md](../API.md), [RBAC.md](../RBAC.md) and [SECURITY_CONTROLS.md](../SECURITY_CONTROLS.md).

## Review status

| Issue | Stabilization result | Tests | Remaining work | Review status |
| --- | --- | --- | --- | --- |
| #3 Authentication | Two MySQL deadlocks that returned `500` fixed. A sign-in overlapping a deactivation could leave a session behind: fixed. Verified status now shown on the student profile | 83 backend tests; both MySQL sign-in suites; registration, profile and verification page tests | Run the migration, prove mail delivery, rebuild the frontend | **Ready for independent review.** Not ready to close |
| #30 Account lifecycle | Rules confirmed. Deactivation creates no restriction record. Two administrators deactivating each other leaves one active | 65 backend tests; 1 MySQL test; user page and Students link tests | Rebuild the frontend; restriction records belong to #33 | **Ready for independent review.** Not ready to close |
| #41 Admin permissions | Coverage and logging rules confirmed. Storage growth bounded per account and documented | 76 backend tests | Security review; decide monitoring or retention for the audit log | **Ready for independent review.** Not ready to close |
| #45 Payment verification | All settlement paths follow the accepted mismatch policy; documents aligned | 124 backend tests; MySQL payment suite; reconciliation view tests | Paystack test-mode run on staging; security review | **Ready for independent review.** Not ready to close |

## Original findings and implementation

### #3 Authentication

Already there: register, sign-in per portal, sign-out with token revocation, current user, role-mismatch refusal, student-only public registration, password reset, session expiry.

Added: email verification (hashed single-use tokens, 24-hour expiry, rate-limited resend, safe delivery failure), a working `/verify-email` page, and notices after registration and on the student profile. No operation requires a verified address, so existing unverified administrators and students keep their access.

A paused course and a deactivated account are different: the first can still sign in and pay, the second cannot sign in and loses its sessions. The table is in AUTHENTICATION.md.

### #30 Account creation and deactivation

Already there: create and edit in the portal, the deactivate and reactivate endpoints, protected and last-active administrator rules, session revocation, audit events.

Added: Deactivate and Reactivate controls on the user page with a required reason; a "Manage account" link from Students; `reason` required and recorded (**breaking change** for any other client); self-deactivation recorded as refused; `is_protected` on a single account; an account restriction already on record is released on reactivation; users with restriction history are reported as not deletable instead of failing with a server error.

Not done: deactivation does not write a `restrictions` row, which would make every once-deactivated student impossible to delete. The issue also mentions several administrator roles; the platform has one.

### #41 Admin permissions

Already there: the endpoint inventory with a named check for each (`config/rbac.php`), refusal tests for every role, and recording of refusals on user management only.

Added: refusals recorded for every administrative route, for restricted and unfinished accounts, signed-out attempts (capped) and administrator-only course fields. Scope and exclusions are in RBAC.md.

### #45 Payment verification

Already there: server-side verification on every path, signature checking, idempotent settlement under locks, refusal of short or wrong-currency payments, write-only provider secrets.

Added: mismatches recorded (audit entry and flagged review, once), listed in reconciliation and counted in the alerts bell; overpayments noticed; currency checked before amount; `POST /api/payments/verify` documented as it is.

Accepted policy: a short or wrong-currency payment is not confirmed; an overpayment is confirmed for the expected amount only and flagged. The issue's wording says a payment that "does not match" is rejected, so a reviewer should know overpayments are a deliberate exception.

Settlement is reached from three places only: the browser return, the Paystack webhook and the administrator re-check. There is no manual confirmation.

## Stabilization work

1. Fixed two cache deadlocks on MySQL (below).
2. Sessions are now created with the account row locked (`SignInSession`), used by sign-in and by the guest payment return. Before this, a sign-in that had passed its checks could create a session just after a deactivation removed them. The session was unusable while the account was deactivated but, for students and instructors, would have worked again on reactivation. A test showed one such surviving session before the fix and none after. Sign-in can now answer `409 ACCOUNT_CHANGED`.
3. The student profile says when the address is verified.
4. Added the missing tests and aligned the documents.

## Deadlock investigation

Environment: local MySQL 8.4.8, `REPEATABLE-READ`, `innodb_print_all_deadlocks=ON`, database cache store. Both cycles come from InnoDB duplicate-key locking when requests arrive together.

| Statement | Reach | What happened to the request | Fix |
| --- | --- | --- | --- |
| `insert into cache_locks` against itself | Sign-in | Nothing: the framework catches it | None needed |
| `insert ignore into cache` against itself | **Every API route** (global `throttle:api`), not only sign-in | `500` | `RetryingRateLimiter` |
| `update cache_locks` against `insert into cache_locks` | Sign-in | `500` | Lock taking is retried in `LoginThrottle` |

**First deadlock.** In 30 rounds of 12 simultaneous sign-ins, 7 of 360 responses were `500`, matching 7 logged deadlocks on the same counter key one for one. Each side held a shared lock on the row and waited for an exclusive one. A test that forces the collision returned `500` before the fix and `401` after. A later run of 720 requests had no `500`, while MySQL still reported 8 such deadlocks, all absorbed.

**Second deadlock.** Found after the first fix: 19 of 20 repeated suite runs passed and one failed. The loop kept only the summary line. The MySQL log held one deadlock, among 1,882, in which the framework's fallback `update cache_locks` was rolled back, on an address used by one test only, and the failed run's assertion count (69 of 72) matches that test failing. That link is an inference: the failing response itself was not captured. A test that injects the error at that statement failed before the fix and passes after.

Both retries use `RetryOnDeadlock`: at most 3 attempts, never inside a transaction, only for concurrency errors. Only the failed statement is repeated. The request is still counted and must still hold the lock, and the limit stayed exact in the tests (5 attempts allowed, no more).

**Remaining uncertainty**

- The second deadlock is rare and was not forced on MySQL; its fix is proven with an injected error.
- Releasing the lock was never seen to deadlock and is not retried.
- If three attempts in a row deadlock, the request still fails.
- MariaDB was not tested.

## New tests in the stabilization pass

| Test | Covers |
| --- | --- |
| `Concurrency/SignInConcurrencyTest` (9) | Forced counter collision; one account and many accounts at once; right passwords while wrong ones are counted; the last allowed attempt; paused-course student; deactivation arriving at three points of a sign-in |
| `Concurrency/AccountLifecycleConcurrencyTest` (1) | Two administrators deactivating each other |
| `RetryingRateLimiterTest` (6), `SignInSafeguardsTest` (2) | Retry bounds, the lock deadlock, session issue rules |
| `AccountAccessRulesTest` | Paused course against deactivated account, verified and unverified |
| `EmailVerificationTest`, `AccountLifecycleTest`, `AdminRefusalLogTest` | Roles unchanged by verification; delivery failure leaves the account intact; history kept with no restriction row; per-account bound on refusal entries |
| `PaymentMismatchTest` (now 12) | Overpayment found by an administrator check; a reviewed mismatch stays listed and is not recorded twice |
| Frontend | Registration notice, profile status, Students link, reactivation needs a reason and refreshes status |

## Test results

| Run | Result |
| --- | --- |
| Full backend suite (SQLite) | 880 tests, 7932 assertions, 5 failures: the known `ProposedRetentionMigrationTest` ones, present before this work |
| All concurrency suites, MySQL 8.4 | 76 tests, 630 assertions, passed |
| Sign-in concurrency suites repeated 10 times on the final code | 20 of 20 suite runs passed (14 and 9 tests each) |
| Frontend | 47 files, 483 tests, passed |
| `tsc --noEmit` | Clean |
| Pint | No new findings. Seven changed files already failed it before this work and were left as they were |
| ESLint | No errors, one warning. Run without `jsx-a11y`, which is not installed locally |

Across the last two rows MySQL logged 897 deadlocks: 879 on `cache_locks` inserts, which the framework catches, and 18 on counter inserts, which the retry absorbed. The `update cache_locks` case did not occur again, so its fix was not exercised on MySQL.

SQLite results do not show production behaviour.

## Remaining security and operational risks

- **Unverified addresses.** An account can be registered with an address its creator does not control.
- **Audit log growth.** One signed-in account can add 60 refusal entries a minute (86,400 a day); signed-out attempts are capped per network address, not in total. Nothing prunes the log, by design.
- **Provider response without a currency** is still accepted if the amount is sufficient.
- **No refund path.** Excess money is returned by hand.
- **Webhook and verification are Paystack-only.** The other gateway cannot verify.
- **MariaDB and shared hosting** behaviour is unproven.

## Migration requirements

`2026_12_08_000001_create_email_verification_tokens_table.php` adds one table. It is proposed for review and has not been run in production. Without it, verification reports itself unavailable and nothing else changes. No other migration belongs to this work.

## Production verification requirements

1. Review and run the migration; confirm mail delivery and an `https` `FRONTEND_URL`.
2. Rebuild and verify the frontend bundle. Until then the portal has no Deactivate control, and the verification link opens the old placeholder page.
3. Check no other client calls deactivate or reactivate without a `reason`.
4. Run a Paystack test-mode payment on staging, including the webhook.
5. Record the production database engine and cache store. With the database cache, run the concurrency suites against a copy of that engine and watch the logs for `Deadlock found`.
6. Watch the size of `security_audit_logs`.

## Branching note

This work is on `feat/issues-3-30-41-45`, stacked on PR #154 (`feat/course-pricing-policy`). **Merge PR #154 first**, then point this pull request at `main`: merging it earlier would add this work to PR #154. CI runs only for pull requests into `main` or `develop`, so it does not run until then.
