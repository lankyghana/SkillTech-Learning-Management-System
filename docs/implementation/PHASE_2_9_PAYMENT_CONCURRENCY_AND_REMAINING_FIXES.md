# Phase 2.9: Payment Concurrency and Remaining Fixes

Date: 2026-11-29. Base: `main` at `d7ac41c`, with the uncommitted Phase 2 to 2.8 work preserved.

## 1. Outcome

**Phase 2.9 is not complete, and the platform is still NOT READY.** The code fixes are in the working tree and pass local tests. The independent review of R-02 that the completion criteria require has not happened.

All work and testing was done by one author on one Windows machine. Nothing here is an independent review.

### 1.1 Fixed in the working tree (not committed, not deployed, not independently reviewed)

| ID | Finding | Result |
|---|---|---|
| R-01 | Concurrent payment confirmations lose a payment; related deadlocks | Fixed. Verified on MySQL 8.4.8 with concurrent processes |
| R-04 | Simultaneous sign-ins exceed the limits | Fixed. Verified on MySQL with the database and file caches |
| R-04, new part | Accented spellings of an address gave unlimited extra guesses on MySQL | Found in this phase and fixed |
| R-03 | Gateway screen can destroy `.env` settings | Fixed: the application no longer writes `.env` |
| F3 | A leftover sign-in token blocks guest checkout | Fixed in source. **The served frontend bundle is unchanged**, so users do not have it yet |
| R-02 | Forged visitor addresses | Further hardening added. **Review still pending** |
| R-08 | Payment start held locks during the gateway call and failed the earlier payment even when the new one could not start | Resolved by the R-01 change |

### 1.2 Still needs a person's approval or action

| Item | Who |
|---|---|
| Independent review of R-02, and of the R-01, R-04 and R-03 changes | 3 |
| Review of database locking; production database engine and version | 7 |
| Review and build of the frontend change for F3 | 6 |
| Independent concurrency and regression verification | 9, 4 |
| Read-only check for balances already damaged by R-01; any correction of them (section 14) | Release lead, 5 |
| Pre-deployment checks in section 10.3 | 5 |
| Decisions in section 15 | As listed |

## 2. Initial inspection

- Branch `main` at `d7ac41c`; 40 modified and 90 untracked entries; nothing staged or stashed. All were preserved.
- Remote branches: `main` (`d7ac41c`) and `copilot/update-github-actions-workflow` (`d9ec09b`). No other member's work on these findings was found in the repository or on those branches. Work held elsewhere is unknown.
- Read: Phase 2.8 report, including sections 13 and 13.2, and the related Phase 2 to 2.7 notes on these findings.

## 3. R-01: payment concurrency

### 3.1 Root cause

Reproduced on MySQL (`REPEATABLE-READ`) before any change. There were three separate problems.

| Problem | Cause | Observed before the fix |
|---|---|---|
| Lost payment | The confirmation transaction read data before it locked the student. MySQL fixes what a transaction can see at its first ordinary read, so the total missed payments confirmed while it waited | All five pairs lost a payment (for example 80 recorded of 100). Eight payments of 10 recorded 10 |
| Deadlock between starting and confirming a payment | Starting locked the enrollment or intent and then needed the student row; confirming locked in the opposite order | 500, in both the balance and the guest flow |
| Deadlock between different students | A locking search for an enrollment that did not exist locked a gap that other students' inserts needed | 502 on several webhooks arriving together |

### 3.2 The Phase 2.8 two-line change is not enough

It addresses only the first problem. Each part of the final fix was removed in a scratch copy, one at a time:

| Removed | Tests that then failed |
|---|---|
| Student lock at the start of settlement | All 6 selected lost-payment tests |
| Enrollment found by ordinary read, locked by primary key | Several students confirmed together: deadlock |
| Student lock at the start of payment initiation | 2 of 3 selected tests: deadlock |

The several-students test first passed with the gap lock restored, because the transaction retry hid the deadlock. The test now forces the overlap and checks MySQL's deadlock counter.

### 3.3 Database locking strategy

New helper: `backend/app/Support/Payments/StudentPaymentLock.php` (`SELECT ... FOR UPDATE` on the student's row).

1. The student lock is the **first statement** of every transaction that reads or changes that student's payments or balances.
2. Lock order: student, then enrollment intent, payment, enrollment.
3. Under the lock, rows are found by ordinary reads and locked or updated **by primary key**.
4. No row lock is held while the payment provider is called.
5. Settlement and both initiation transactions are retried up to three times on deadlock.
6. Totals are recomputed from successful payment records, never added to a stored figure.

**Rule for future code:** anything that writes `payments` or `enrollments` must take this lock first. Today only `PaymentController` and `PaymentSettlement` do such writes (the `EnrollmentController` write actions are empty).

### 3.4 Implementation

- `PaymentSettlement::settle`: takes the student lock first.
- `PaymentController::fulfillPayment`: same lock; no locking search for a missing enrollment; the confirmation email is claimed by primary key.
- `PaymentController::initiate` now runs in three steps:
  1. A short transaction checks the request and works out the amount.
  2. The checkout is opened at the provider with no transaction open.
  3. A second transaction repeats the checks. If amount, currency or gateway changed, it answers 409 `BALANCE_CHANGED` and records nothing. Otherwise it fails the earlier pending payment and saves the new one.

Unchanged: payment history is kept; provider status is verified on the server; a confirmed payment is never downgraded; manual restrictions (`access_locked`) and restricted account statuses are not changed by payments; the balance never goes below zero; `amount_paid` records all confirmed money; a superseded checkout that is paid later is still honoured.

## 4. R-04: sign-in limits

### 4.1 Root causes

1. **Counter race.** The framework's rate limiter is not exact under concurrency. With the database cache, requests arriving together can restart a new counter. With the file cache, they overwrite each other's count.
2. **Spellings (new).** MySQL's collation treats many accented characters as equal to plain letters. The login query found the account, while the limiter counted each spelling separately. A variant spelling with the correct password signed in (200) on the old code. A comparison with MySQL 8.4.8 found 625 such characters usable in an address under `utf8mb4_unicode_ci` (the project default) and 1,959 under `utf8mb4_0900_ai_ci`. The 5 and 20 attempt limits could be bypassed, leaving only the per-address limit.

Before the fix, with 12 to 28 simultaneous wrong passwords:

| Cache | Case | Limit | Checked |
|---|---|---|---|
| File | One account and address | 5 | 12 |
| File | One account, many addresses | 20 | 28 |
| File | One address, many accounts (test setting) | 8 | 20 |
| File | Spellings differing in capitals | 5 | 12 |
| Database | One account, many addresses | 20 | 28 |

With the database cache and a limit of 5, this run did not exceed the limit; Phase 2.8 had seen up to 8 pass.

### 4.2 Implementation

- `LoginThrottle`: each counter is changed under a lock for that counter. Database, Redis and Memcached caches use the framework's cache lock. The file cache locks one of 16 lasting files, because its own locks produced 500 errors on Windows during testing.
- An attempt that cannot be counted within 5 seconds is refused: 429 with `retry_after` 5.
- Login only checks the password when the typed address equals the stored one apart from capitals and surrounding spaces (`EmailKey::matches`). Anything else is answered exactly like an unknown account.
- Password reset requests follow the same rule, so variant spellings cannot send extra emails to one inbox.
- Limits, window and account behaviour are unchanged (5 per account and address, 20 per account, 50 per address, 15 minutes).

### 4.3 Hosting requirements

| Cache setting | Status |
|---|---|
| `database` (project default) | Tested. **Needs the `cache_locks` table**; without it every sign-in fails |
| `file` | Tested on Windows. Single server only |
| `redis`, `memcached` | Supported by design, not tested |
| Several web servers | All must share one cache, or each has its own limits |
| `array` | Not usable in production: nothing persists |

### 4.4 Performance (development machine, local MySQL, database cache)

| Load | Median before → after | Slowest before → after |
|---|---|---|
| One sign-in at a time | 0.16 s → 0.17 s | not recorded |
| 40 at once, one address and account | 0.56 s → 2.6 s | 1.3 s → 3.8 s |
| 40 at once, 40 addresses, one account | 0.60 s → 1.4 s | 0.9 s → 2.2 s |

The burst cost falls on requests that share a counter. Many users behind one network address share the address counter. A larger burst than tested is expected to receive some "busy" refusals.

## 5. R-03: gateway settings

### 5.1 Root cause

Saving the screen wrote the database **and** rewrote `.env` with incomplete escaping, so a value containing a space and ending in a backslash could swallow every later line. It then cleared the application cache, which also reset rate limits. The database writes were separate, so a failure could leave half a change.

The `.env` copy was unnecessary: stored settings already take precedence over `.env`, both here and in the committed code, so rolling back keeps saved settings in effect.

### 5.2 Implementation

- The application no longer writes `.env` or clears caches. `app/Support/EnvEditor.php` is deleted.
- Validation: public keys must be `pk_test_` or `pk_live_`, secret keys `sk_test_` or `sk_live_`, followed by letters, digits, `_` or `-`. A pair must not mix test and live when a key changes. The Bulkclix address must be `https`; its key must be visible ASCII.
- A missing or empty field keeps the stored value. Paystack cannot be saved without both keys.
- All changes are written in one transaction; the settings cache is cleared only after commit.
- On a failed write: 500 "Nothing was changed". Only the error type is logged, because database error messages repeat the values.
- The secret key is never returned. A secret key stored by mistake as the public key is no longer shown.
- Authorization is unchanged (sign-in, administrator route middleware and a controller check) and now has tests for guests, students and instructors.

Neither the local nor any production `.env` was written. The tests assert the files are unchanged.

## 6. F3: leftover sign-in token

### 6.1 Root cause

Both API clients attach any stored token to every request. A new student registering in a browser where someone else had signed in was redirected from course selection to that person's dashboard, or had checkout refused (403). The backend refusal itself is correct. Expired, revoked and unknown tokens do not block guest checkout (now tested).

### 6.2 Implementation (Member 6 to review)

| File | Change |
|---|---|
| `src/store/authStore.ts` | A successful registration, or a sign-in that leads to course selection, ends the previous local session. A refused registration or wrong password does not |
| `src/pages/onboarding/EnrollmentSuccess.tsx` | On `ACCOUNT_MISMATCH`: explains, and offers "Sign out and confirm payment", keeping the enrollment reference |
| `PaymentController` | Both mismatch refusals now return 403 `ACCOUNT_MISMATCH` with a readable message |

No other checkout screen was changed. A signed-in owner's checkout is unchanged, and a signed-in user still cannot start or confirm another user's payment.

Limits:

- `backend/public/app` was not rebuilt. The old bundle keeps the old behaviour and shows a generic error on the confirmation page.
- Ending the session removes the token from the browser; it is not revoked on the server and lasts until it expires.
- If another account signs in from a second tab during course selection, the page shows the server message but has no sign-out button.

## 7. R-02: trusted proxy review

**Author self-review only. Member 3's independent review is PENDING.**

| Check | Result |
|---|---|
| No setting: forwarded headers ignored, including on `.on-forge.com` and `.on-vapor.com` hosts | Confirmed by tests |
| Changing `X-Forwarded-For` does not escape the sign-in limit | Confirmed by tests |
| Only configured callers are believed | Confirmed by tests |
| Address added by the visitor ahead of the proxy's entry is ignored | New test |
| Rate limits use `request()->ip()`; no application code reads forwarding headers itself | Code review |
| Broad values | **Gap found.** Only `*` and `**` were removed. `REMOTE_ADDR`, `0.0.0.0/0`, `::/0` and similar passed |

**Fix:** `config/trustedproxy.php` accepts only an IP address, or a range no wider than /8 (IPv4) or /16 (IPv6). Several wide ranges listed together can still cover much of the address space; that needs deliberate configuration.

Hosting configuration still required:

1. Confirm what actually sits in front of PHP. If nothing does, leave `TRUSTED_PROXIES` unset.
2. List only that infrastructure's confirmed addresses. Invalid entries are **silently dropped**, so all visitors would then share the proxy's address and one sign-in allowance.
3. A trusted proxy is also believed for host, port, protocol, prefix and AWS load balancer headers. It must overwrite or remove what visitors send. Whether to trust fewer headers is a decision for Member 3.
4. Rebuild the configuration cache, then check that the audit log shows a tester's real address and ignores a forged header (Phase 2.8, section 9).

## 8. Payment and authentication interaction review

| Interaction | Result | Evidence |
|---|---|---|
| Browser verification with webhooks | One transaction counts once; one email; the return link signs in at most once | MySQL |
| Initiation with confirmation | No stale price, no deadlock | MySQL |
| Partial payments, several students | Totals match confirmed payments | MySQL |
| Failed then successful | Only successful money counts | MySQL |
| Manual restriction | Survives confirmation | MySQL, SQLite |
| Deactivated account; deactivation during confirmation, either order | Money recorded; account stays deactivated; no token issued or kept | MySQL, SQLite |
| Restricted account starting a payment | Refused | SQLite |
| Course and user deletion | Still refused when records exist; user deletion locks the same row | Code review, `UserDeletion` tests; concurrent course deletion not tested |
| Administrator protection | It locks user rows briefly, so confirmations can wait | Code review |
| Guest and authenticated checkout | Own enrollment only | SQLite |

No Phase 3 functionality was added.

## 9. Files changed in this phase

| File | Change |
|---|---|
| `backend/app/Support/Payments/StudentPaymentLock.php` | New |
| `backend/app/Support/Payments/PaymentSettlement.php` | R-01 |
| `backend/app/Http/Controllers/Api/PaymentController.php` | R-01, F3 |
| `backend/app/Support/LoginThrottle.php`, `app/Support/EmailKey.php` | R-04 |
| `backend/app/Http/Controllers/Api/AuthController.php`, `PasswordResetController.php` | R-04 address matching |
| `backend/app/Http/Controllers/Api/PaymentGatewayController.php`, `app/Models/Setting.php` | R-03 |
| `backend/app/Support/EnvEditor.php` | Deleted |
| `backend/config/trustedproxy.php`, `backend/.env.example` | R-02 |
| `backend/tests/Concurrency/` (`ConcurrencyTestCase`, `worker`, `PaymentConcurrencyTest`, `LoginThrottleConcurrencyTest`) | New |
| `backend/tests/Feature/PaymentGatewaySettingsTest.php` | New |
| `backend/tests/Feature/PaymentInitiationAuthTest.php`, `LoginThrottleTest.php`, `TrustedProxyTest.php` | Added cases |
| `src/store/authStore.ts`, `src/pages/onboarding/EnrollmentSuccess.tsx` | F3 |
| `src/__tests__/LeftoverSession.test.tsx` | New |
| This report | New |

## 10. API, frontend and deployment changes

### 10.1 API

| Endpoint | Change |
|---|---|
| `POST /api/payments/initiate` | New 409 `BALANCE_CHANGED` (current screens show the message; retrying works). Provider unreachable: 502 with a message. A start that fails no longer fails the earlier pending payment |
| `POST /api/payments/initiate`, `/verify` | Wrong signed-in account: 403 `ACCOUNT_MISMATCH` (was `Unauthorized`) |
| `POST /api/login` | Variant spellings: 401. A busy counter: 429, `retry_after` 5 |
| `POST /api/password/reset-request` | Variant spellings: same answer, no email |
| `PUT /api/payment-gateway` | Stricter validation (422); 500 on failed write; no `.env` write or cache clear |
| `GET /api/payment-gateway` | A secret stored as the public key is shown as empty |

### 10.2 Behaviour users or administrators may notice

- Someone who types their address with different accents, or in another Unicode form, than stored can no longer sign in that way. Capitals and surrounding spaces still work.
- A stored public key that is not in `pk_test_` / `pk_live_` form must be corrected at the next save, because the screen always sends it.
- Gateway values in `.env` are no longer updated by the screen. After rotating keys, remove old ones from `.env`.

### 10.3 Before deployment

No schema change, migration or data change is introduced.

1. With `CACHE_STORE=database`, confirm both `cache` and `cache_locks` exist (the standard cache migration creates both).
2. Read-only: find addresses that contain non-ASCII characters (`SELECT id FROM users WHERE LENGTH(email) <> CHAR_LENGTH(email);`) or unexpected spaces, and decide whether they need correction.
3. Check that the production `.env` is complete, in case an earlier save damaged it.
4. Check any `TRUSTED_PROXIES` value against the narrower rule.
5. Run Phase 2.8 query P (see section 14).

## 11. MySQL concurrency results

Environment: MySQL 8.4.8, InnoDB, `REPEATABLE-READ`, a temporary local server. Each request is a separate PHP process going through the real routes, released at the same moment. The payment provider and mail are faked; no real transaction was made.

| Suite | Before the fix | After |
|---|---|---|
| Payments | 11 failing cases of the 18 first written | 19 tests, 224 assertions: passed 3 consecutive runs, 120 to 138 s each |
| Sign-in limits | 5 of 12 failed; both spelling tests added later also failed on the old sign-in code | 14 tests, 72 assertions: passed 3 runs, the last on the final code, 72 to 150 s each |

| Required scenario | Test |
|---|---|
| 1. 20 and 80 against 100 | Both orders, overlap forced |
| 2. Two partial payments | 30 and 25; 60 and 60; eight at once; four students |
| 3. Duplicate confirmation | Confirmed again later: nothing changes |
| 4. Simultaneous confirmations of one transaction | Three webhooks and three verifications |
| 5. Payment after the balance is settled | 100 then 20: balance 0, paid 120 |
| 6. Failed then valid | Sequential and concurrent |
| 7. Manual restriction | Balance correct; restriction kept |
| 8. Deactivated account | Already deactivated, and deactivated during confirmation |

Rerunning (3.5 to 5 minutes in total on the development machine). The database must already exist on this machine, end in `_concurrency_test`, and be disposable, because all its rows are deleted:

```bash
cd backend
CONCURRENCY_DB_PORT=3306 CONCURRENCY_DB_DATABASE=skilltech_concurrency_test \
CONCURRENCY_DB_USERNAME=... CONCURRENCY_DB_PASSWORD=... \
php vendor/bin/phpunit tests/Concurrency/PaymentConcurrencyTest.php
# then tests/Concurrency/LoginThrottleConcurrencyTest.php
```

These tests are outside the default suites and are skipped without `CONCURRENCY_DB_DATABASE`. They create the schema themselves, running `course_modules` after `courses`: the repository's migration order still cannot build a new MySQL database (known since Phase 2.3, unchanged).

## 12. Other test results

Backend: in-memory SQLite, one file per run.

| Files | Tests | Assertions |
|---|---|---|
| `PaymentVerification`, `PaystackWebhook`, `PaymentBalance`, `PaymentInitiationAuth`, `PaymentInitiationIdempotency`, `BalancePaymentInitiation` | 42 | 219 |
| `LoginThrottle`, `Auth`, `AuthRoleMismatch`, `PasswordReset` | 36 | 307 |
| `PaymentGatewaySettings`, `Configuration`, `CachedConfiguration`, `TrustedProxy` | 78 | 329 |
| `AccountStatus`, `ManualRestriction`, `LessonContentAccess`, `AdminProtection`, `UserDeletion`, `SessionSecurity`, `AdminActivation`, `AdminAuditLog`, `AdminPrivilege` | 110 | 887 |
| **23 of 40 backend test files; all passed** | **266** | **1,742** |

Frontend:

| Check | Result |
|---|---|
| `LeftoverSession.test.tsx` (new) | 6 passed |
| `LoginForm.test.tsx` | **1 failed.** Its search for "password" also matches the "Show password" button. The test and the page were not changed in this phase |
| Lint on the three changed frontend files | No errors; one existing hook-dependency warning |
| Type check limited to those files and their imports | Passed |

Most commands finished within 30 seconds. Concurrency runs, the frontend test start-up (about 40 s) and one slow rerun of an initiation file took longer.

## 13. Tests skipped

- 17 backend files: `ProductionSeeding`, `ResourceFileAccess`, `SessionsApi`, `SubmissionFile`, `GradedSubmission`, `UploadHardening`, `UploadValidation`, `LessonFileAccess`, `ProtectedMaterial`, `DownloadLimitAndLink`, `InstructorOwnership`, `AssignmentDeletion`, `CourseDeletion`, `ProposedRetentionMigration`, `Unit/DeploymentWorkflow` and the two `ExampleTest` files.
- The complete backend or frontend suite, full build, full static analysis, security scan, dependency audit, benchmarks, browser tests.
- MariaDB, PostgreSQL, a production data copy, Redis, Memcached, Linux, several web servers.
- Real or test-mode Paystack, real email, staging, production.

## 14. Remaining risks

| Risk | Detail |
|---|---|
| Data already affected by R-01 | **Not repaired.** Query P (Phase 2.8, section 6) lists enrollments whose paid amount differs from confirmed payments. It is read-only. With the new code, any later confirmation for that student and course recalculates the enrollment (from code reading), which also overwrites manual adjustments. Review each row before any correction; changing financial records needs approval |
| Overpayment | Two paid checkouts can exceed the price. The money is recorded; no refund process exists |
| Database engine | Locking is verified only on MySQL 8.4.8. Production engine and isolation level are unconfirmed |
| Long lock waits | A confirmation that waits past the database limit fails (webhook 502, browser 500) and relies on Paystack or the browser trying again. Not tested |
| Other rate limits | General, reset-request, account-link and download limits use the framework's limiter, which is not exact under simultaneous requests. Not changed or tested here |
| Targeted lockout | Twenty wrong passwords still lock an account for 15 minutes for everyone (existing design); a password reset clears it |
| Gateway secrets | Stored unencrypted in the database; changes are not audit-logged and need no password confirmation (existing) |
| Settings cache | A read arriving exactly during a save could cache old values until the next save (existing, narrow) |
| F3 | Not live until the frontend is rebuilt and released with the backend |
| R-00 and earlier blockers | Unchanged (section 17.2) |

## 15. Decisions requested

| Decision | Who |
|---|---|
| Trust fewer forwarded headers (section 7) | 3 |
| Revoke the previous server token when a new student starts in the same browser | 3, 6 |
| Encrypt gateway secrets, audit-log changes, require the password again | 3, release lead |
| How to review and correct rows found by query P, and handle overpayments | Release lead, 5 |

## 16. Team review requirements

All rows are **PENDING**. Nothing is marked done on another member's behalf.

| Member | Needed |
|---|---|
| 3, security | Independent review of R-02, payment authorization, sign-in changes and gateway settings |
| 4, regression and staging | Review payment tests; test-mode checkout and webhook on staging, including `BALANCE_CHANGED` |
| 5, backend and release | Own the changes; commit and review process; section 10.3; query P |
| 6, frontend | Review the two changed files; handle the second-tab case; fix `LoginForm.test.tsx`; rebuild |
| 7, database | Review section 3.3; confirm engine, version, isolation level and cache tables |
| 8, documentation | Update payment, API and deployment documents from sections 4.3, 7 and 10 |
| 9, independent testing | Rerun section 11 on another machine and on the production engine |

## 17. Completion criteria and release blockers

### 17.1 Phase 2.9 criteria

| # | Criterion | Status |
|---|---|---|
| 1 | R-01 fixed and verified with MySQL concurrency tests | Met locally; independent check pending |
| 2 | R-04 fixed and verified under concurrent attempts | Met locally; independent check pending |
| 3 | R-03 cannot corrupt unrelated settings | Met: the application no longer writes `.env` |
| 4 | F3 no longer causes guest checkout failures | Met in source and tests; **not in the served bundle** |
| 5 | R-02 independently reviewed | **Not met** |
| 6 | Earlier payment and authorization protections intact | Targeted tests pass; full suite not run |
| 7 | Targeted regression tests pass | Backend and new tests pass; one older frontend test fails |
| 8 | Report complete | Met |

### 17.2 Release blockers

| Blocker (Phase 2.8) | Status now |
|---|---|
| B1 uncommitted, unreviewed, no security review | PENDING; this phase adds to the unreviewed changes |
| B2 backend deployment and rollback | PENDING |
| B3 production environment record | PENDING |
| B4 account, lock and upload audits | PENDING |
| B5 staging payment, browser and database tests | BLOCKED |
| B6 deployment triggers and `main` control | PENDING |
| B7 backup and restore | BLOCKED |
| B8 Member 7 migration approval | PENDING |
| B9 mail, `FRONTEND_URL`, delivery | BLOCKED |
| B10 frontend rebuild and joint deployment | FAILED; now also carries F3 |
| B11 real client addresses | PENDING |
| R-00 possible live administrator escalation | PENDING verification |
| R-01 | Fixed here; review and check of existing data pending |
| R-02 | Independent review PENDING |

## 18. Safety record

- No commit, push, reset or deployment. Nothing is staged.
- No production access, configuration change, account change, migration or financial record change.
- `backend/public/app` and the local SQLite database are unchanged.
- Concurrency tests used a temporary MySQL server on this machine only, and refuse any database that is not local and named `*_concurrency_test`. The server and its data were removed after testing.
- Mutation checks ran in a scratch copy outside the repository.
