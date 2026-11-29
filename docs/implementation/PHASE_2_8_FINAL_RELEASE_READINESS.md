# Phase 2.8: Final Release Readiness

**Date:** 2026-11-28
**Decision: NOT READY.** Not approved for staging promotion or production.
**State:** Nothing committed, pushed or deployed. No production system, data or configuration was accessed or changed. Phase 3 not started.
**Related:** [Phase 2.4](PHASE_2_4_DEPLOYMENT_READINESS.md), [Phase 2.5](PHASE_2_5_CRITICAL_RELEASE_FIXES.md), [administrator audit procedure](PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md), [Phase 2.6](PHASE_2_6_FINAL_SECURITY_REMEDIATION.md), [Phase 2.7](PHASE_2_7_AUTHENTICATION_AND_ADMIN_SECURITY.md), [Member 6 handoff](PHASE_2_4_MEMBER_6_FRONTEND_CONTRACTS.md)

Status words: **COMPLETE** verified with evidence. **PENDING** assigned, not verified. **BLOCKED** waiting on a dependency. **FAILED** verification exposed a problem.

## 1. Release decision

### 1.1 Why NOT READY

1. A payment defect was reproduced on MySQL: two payments confirmed together can leave a fully paid student recorded as owing (R-01). Not fixed.
2. No independent security review has taken place. The work is uncommitted.
3. The administrator audit has not been run. Production may still run code that lets anyone become an administrator (R-00).
4. The committed frontend bundle lacks the new screens, and required frontend work is not done.
5. No staging environment, no tested backup and restore, no recorded production environment or backend deployment method.

### 1.2 Urgent, independent of this release

**Run the [administrator audit](#6-administrator-audit-pending) now.** It reads existing accounts and needs no deployment. R-00 stays open on any server running the committed code until it is fixed there.

### 1.3 Conditions to reach READY FOR STAGING

| # | Condition | Owner |
|---|---|---|
| S1 | Someone with the dashboards confirms what a push triggers (cPanel, Vercel, Railway, GitHub) | 5 |
| S2 | Project owner approves committing to a release branch that cannot deploy to production | 5 |
| S3 | R-01 fix approved and applied | 5, 3, 4 |
| S4 | Isolated staging server with test Paystack keys, test mail and a database (sanitised production copy, or Member 7's fresh-install fix) | 5, 7 |
| S5 | Member 7 reviews the two migrations | 7 |
| S6 | Frontend built from the release branch for staging | 6 |

### 1.4 Completion criteria for this phase

| Criterion | Status |
|---|---|
| 1. B1 to B11 have verified statuses | COMPLETE (statuses recorded; none is cleared) |
| 2. Administrator audit by an authorized operator | PENDING |
| 3. Member 7 reviewed the migrations | PENDING |
| 4. Email and frontend integration verified | Email BLOCKED, frontend FAILED |
| 5. Production server and proxy assessed | PENDING |
| 6. Backup and restore tested in staging | BLOCKED |
| 7. Independent security review documented | PENDING (author review only, section 11) |
| 8. Deployment and rollback documented | COMPLETE as a document; not exercised |
| 9. Evidence-based decision | COMPLETE |

**Phase 2.8 is therefore not complete.** The open criteria need people, access or infrastructure that were not available.

## 2. Initial inspection

| Item | Finding |
|---|---|
| Branch | `main` at `d7ac41c`. Nothing staged, no stash |
| Uncommitted | 40 modified and 89 untracked files, none deleted (before this report): all of Phases 2 to 2.8, plus `git-history.txt` (unrelated, leave out of commits) |
| Dependencies and live bundle | `composer.json`, `composer.lock`, `package.json`, lock file and `backend/public/app` unchanged |
| Other members' work | None found locally or in the remote branch heads. The only other branch is an automated one (draft pull request 1, no review) |
| GitHub (read only) | Private, personal-account repository. `main` unprotected. No `production` environment, no Actions secrets or variables, no webhooks. Latest runs failed to start: account locked for billing. Deployment records from Railway only (2025-11, 2026-01) |
| Issue tracker | 114 open issues, none closed or commented, all "status: todo". None is evidence of completed work |
| Role allocation | Issue #26 shows the nine-member allocation as unsigned, yet issues are assigned from it. Issues #108 (backup and recovery) and #22 (branch protection) belong to Member 2, whom this phase's team list omits; it gives backups to Members 5, 4 and 9. **The project owner should settle this** |

## 3. Changes made in this phase

One application change, to meet the requirement that only known proxies are trusted (R-02). **It needs independent review.**

| File | Change |
|---|---|
| `backend/config/trustedproxy.php` | New. Trusted proxy list from `TRUSTED_PROXIES`; empty by default; wildcard ignored |
| `backend/tests/Feature/TrustedProxyTest.php` | New, 9 tests |
| `backend/.env.example` | Documents `TRUSTED_PROXIES` |
| This report | New |

No other defect found here was fixed. R-01 and others carry recommendations only.

**Local side effects:** a first concurrency probe was misconfigured and wrote six rate-limit rows into the local development SQLite cache. Those six rows were deleted; the two older rows were left. The probe was corrected to refuse any connection except the temporary MySQL server, which was then stopped and its data deleted.

## 4. Consolidated blocker register

B1 to B7 keep their Phase 2.4 wording. All eleven are open.

| ID | Description | Owner | Status | Blocks |
|---|---|---|---|---|
| B1 | Work is uncommitted and unreviewed; no security review | 5, 3, 4 | PENDING | Production |
| B2 | Backend deployment method and rollback unknown | 5 | PENDING | Production |
| B3 | Production environment unrecorded, including cache state | 5 | PENDING | Production |
| B4 | Account, lock and upload audits not run | 5, 3 | PENDING | Production |
| B5 | No Paystack test-mode run, browser smoke test or production-engine test | 4, 9 | BLOCKED | Production |
| B6 | Deployment triggers unconfirmed; push to `main` not controlled | 5 | PENDING | Both |
| B7 | No verified backup and restore | 5 (support 4, 9) | BLOCKED | Production |
| B8 | Member 7 reviews the two new migrations and approves their application before the new code runs | 7 | PENDING | Both |
| B9 | Configure mail and HTTPS `FRONTEND_URL`, then verify real email delivery | 5 (support 6) | BLOCKED | Production |
| B10 | Rebuild the frontend and deploy the new bundle together with the backend | 6, 5 | FAILED | Both |
| B11 | Verify that the production server correctly identifies visitors' real IP addresses | 5, 3 | PENDING | Production |

| ID | Evidence required to clear | Depends on | Risk if unresolved |
|---|---|---|---|
| B1 | Approved pull request; Member 3's report with every critical and high finding resolved or accepted by a named owner | Commit approval, B6 | Unreviewed security and payment code reaches users; work exists on one machine |
| B2 | Written method and rollback (section 12) filled with real server facts and rehearsed on staging | B3, staging | Failed or half-finished release with no way back |
| B3 | Completed record from section 9 | Server access | Wrong PHP version, missing extension, broken cache or file paths |
| B4 | Signed audit record (section 6), lock snapshot, upload folder results | Server access | Unauthorized administrators, wrongful lock-outs, unsafe files persist |
| B5 | Staging results: test-mode checkout and webhook, browser smoke test, production database engine | B2, B8, B10, staging | Payment or screen failures first seen by users |
| B6 | Dashboard evidence for cPanel, Vercel, Railway; merged manual-only `deploy.yml`; branch control or a written rule | Owner access, billing | A push releases unreviewed or mismatched code |
| B7 | Dated restore log from staging with the checks in section 10 | Staging, authorization | Permanent loss of payments, accounts or student work |
| B8 | Signed approval (section 7) and `migrate:status` from staging | Production engine and version, `users.id` type | Account administration returns errors (section 7.3) |
| B9 | Received reset and activation emails from staging, then from production with operator-owned accounts | Mail provider, domain DNS, staging | Nobody can reset a password or become an administrator |
| B10 | Reviewed bundle whose hash matches the served files; section 8 items passed or accepted | B1, Member 6 | New backend with old screens (section 12.3) |
| B11 | Staging and production records showing the real caller address and ignored forged headers | B3, staging | One shared limit for all users, or limits bypassed |

## 5. Findings that add to the register

| ID | Severity | Finding | Blocks | Owner |
|---|---|---|---|---|
| R-00 | Critical | Committed code grants administrator rights to a listed address on registration or sign-in. Fixed in the working tree only | Live exposure | 5, 3 |
| R-01 | High | Concurrent payment confirmations lose a payment from the balance | Staging and production | 5, 3, 4 |
| R-02 | High if reachable | Caller can forge their address with certain host names. Fixed here | Review needed | 3 |
| R-03 | Medium | Saving the gateway screen can destroy later `.env` settings | Release lead decides | 5, 3 |
| F3 | Medium | New backend behaviour: a leftover sign-in token blocks guest checkout; the frontend does not clear it | Recommended for production | 6 |

Details are in section 11.

## 6. Administrator audit: PENDING

Not performed. No production database was accessed. Follow the [procedure](PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md); this is its execution checklist. Name an operator and a second checker.

**Rules:** read only until written approval. No automatic or bulk promotion or demotion. **Do not clear existing restrictions.** Keep one verified administrator. Record no passwords, tokens or keys.

| # | Check | Query or action | Done |
|---|---|---|---|
| 1 | Which code is running | Search the server's `AuthController.php` for `syncEnvAdmin` (present means vulnerable) | [ ] |
| 2 | Listed addresses | Read `ADMIN_EMAILS` and `ADMIN_EMAIL`. A listed address with no account is open to anyone on the old code | [ ] |
| 3 | Existing administrators and sessions | Procedure query A | [ ] |
| 4 | Accounts holding a listed address | Query B | [ ] |
| 5 | Unexpected privileges | Queries C and E (includes instructors) | [ ] |
| 6 | Each administrator belongs to the right person | Procedure step 3, by a channel outside the platform | [ ] |
| 7 | `test@example.com` | Query D. The committed seeder creates it with the password `password` | [ ] |
| 8 | Other test or demonstration accounts | Query H below | [ ] |
| 9 | Status inconsistencies | Queries I1 to I3 below | [ ] |
| 10 | Existing manual restrictions (snapshot) | Query J below | [ ] |
| 11 | Payment totals (R-01) | Query P below | [ ] |
| 12 | If any unauthorized administrator existed | Procedure step 6: treat as an incident, rotate the Paystack secret key | [ ] |
| 13 | Close and sign | Procedure step 7 | [ ] |

Queries H to J and P are read only. They ran on the current schema in SQLite, not on production. A match is a question to answer, not proof of misuse.

```sql
-- H. Possible test or demonstration accounts
SELECT id, email, name, role, status, created_at FROM users
WHERE LOWER(email) LIKE '%test%' OR LOWER(email) LIKE '%demo%' OR LOWER(email) LIKE '%@example.%'
   OR LOWER(name) LIKE '%test%' OR LOWER(name) LIKE '%demo%' ORDER BY role, email;

-- I1. Unusual account states
SELECT id, email, role, status, has_active_enrollment FROM users
WHERE status IS NULL OR status NOT IN ('', 'pending', 'active')
   OR (role = 'student' AND status = 'active' AND has_active_enrollment = 0)
   OR (role IN ('admin', 'instructor') AND status = 'pending')
ORDER BY role, id;

-- I2. Students marked as enrolled who have no enrollment
SELECT u.id, u.email, u.status FROM users u
WHERE u.role = 'student' AND u.has_active_enrollment = 1
  AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.student_id = u.id);

-- I3. One address on several accounts
SELECT LOWER(email) AS address, COUNT(*) AS accounts FROM users
GROUP BY LOWER(email) HAVING COUNT(*) > 1;

-- J. Manual restrictions: keep as the "before" snapshot, change nothing
SELECT id, student_id, course_id, balance_due, payment_deadline, updated_at
FROM enrollments WHERE access_locked = 1 ORDER BY updated_at;

-- P. Enrollments whose paid amount differs from confirmed payments
SELECT e.student_id, e.course_id, e.total_price, e.amount_paid, e.balance_due,
       SUM(p.amount) AS confirmed_payments
FROM enrollments e
JOIN payments p ON p.student_id = e.student_id AND p.course_id = e.course_id AND p.status = 'successful'
GROUP BY e.id, e.student_id, e.course_id, e.total_price, e.amount_paid, e.balance_due
HAVING ABS(SUM(p.amount) - COALESCE(e.amount_paid, 0)) > 0.005;
```

`--password` on `app:bootstrap-admin` stays in shell history: clear it.

### Evidence the operator must return

| Evidence | Content |
|---|---|
| Header | Operator, checker, date, server, code version found, database engine |
| Results | Output or row counts of A to E, H to J and P, stored privately (personal data) |
| Decisions | The procedure's step 3 table, one row per privileged or listed account |
| Actions | Each approved change, who approved it, the commands used, and backup reference |
| Restrictions | The query J snapshot and a statement that none was cleared |
| Closing state | Queries A, B and E after actions, signed by both people |
| Incident | Whether one was declared, and key rotation if so |

## 7. Database migrations: technical check done, approval PENDING

### 7.1 The two migrations

| File (`backend/database/migrations/`) | Table | Keys and indexes |
|---|---|---|
| `2026_11_28_000001_create_admin_invitations_table.php` | `admin_invitations` | `id`; `user_id` to `users`, delete cascades; `invited_by` to `users`, set null; unique `token_hash`; `email` 191; date-time `expires_at`, `accepted_at`, `revoked_at` |
| `2026_11_28_000002_create_security_audit_logs_table.php` | `security_audit_logs` | `id`; indexes on `event`, `actor_id`, `subject_id`, `created_at`; JSON `context`; deliberately no foreign keys |

Both only create new tables. Neither changes existing rows or tables. They sort after `2026_07_19_235650`. The proposed retention migration in `migrations-proposed/` is a separate decision (D2) and is **not** part of this release.

### 7.2 Verification (by the author, not Member 7)

| Check | Result |
|---|---|
| MySQL 8.4.8, strict mode, InnoDB, utf8mb4 | Applied in their own batch. Columns, indexes and foreign keys as above |
| Delete behaviour | Deleting the inviter set `invited_by` to null; deleting the invitee removed the invitation |
| `expires_at` after an update | Unchanged |
| Rollback with both `--path` options | Dropped only the two new tables; older migration records kept; re-apply succeeded |
| Concurrency | Mutual demotion, self-demotion, one invitation accepted twice, inviter demoted during acceptance, one reset link used twice: all behaved correctly |
| Older migrations | Applied from a **reordered scratch copy**: the repository still cannot build a new MySQL database |
| MariaDB, PostgreSQL, a production data copy, `--pretend` | Not tested |

Points for Member 7:

- `users.id` on production must be unsigned big integer, or the foreign keys fail. Check first.
- MySQL does not roll back schema changes. If the second migration fails, the first stays applied.
- `users.email` is 191 characters on MySQL but the API accepts 255 (existing).
- Rolling back deletes audit history: do it only while the tables are unused.

### 7.3 The application needs these tables immediately

Status codes with the tables missing (scratch test, SQLite):

| Action | Both missing | Only invitations | Only audit |
|---|---|---|---|
| Sign in, register, student password reset, create a student, edit a name | Works | Works | Works |
| Delete or deactivate a user; change a user's email or role; bulk role change | 500 | 500 | Works |
| Invite or demote an administrator | 500 | 500 | 500 |
| Administrator password reset | 500 | Works | 500 |
| Open an activation link | 500 | 500 | Normal refusal |

This corrects Phase 2.7 section 11, which understated the effect.

### 7.4 Execution sequence

Run on staging first, then production, by an authorized operator, from the backend folder.

1. Record Member 7's approval below. Take and verify a backup.
2. `php artisan db:show` and `php artisan migrate:status`. **Stop** if any migration other than these two is pending, or either table already exists.
3. Confirm `users.id` type, and that `password_reset_tokens` exists (`cache` too when `CACHE_STORE=database`).
4. Copy **only the two migration files** into `database/migrations/`. The old code ignores the new tables, so this precedes the code release.
5. Review the SQL:
   `php artisan migrate --pretend --path=database/migrations/2026_11_28_000001_create_admin_invitations_table.php --path=database/migrations/2026_11_28_000002_create_security_audit_logs_table.php`
6. Apply: the same command with `--force` in place of `--pretend`.
7. `php artisan migrate:status`: both shown as run, in one batch. Inspect with `SHOW CREATE TABLE`.
8. Only then deploy the code (section 12).

Undo, only before the new code is used and while this is the latest batch:
`php artisan migrate:rollback --path=<first file> --path=<second file> --force`

| Member 7 decision | Name | Date | Approve or reject | Notes |
|---|---|---|---|---|
| | | | | |

## 8. Email and frontend

### 8.1 Email and password reset: configuration PENDING, delivery BLOCKED

| Setting | Requirement |
|---|---|
| `APP_ENV` | `production`. `local` or `testing` accepts `http` links and relaxes server password checks |
| `APP_NAME` | The platform's name (appears in mail) |
| `FRONTEND_URL` | `https://` address of the web application |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` or `MAIL_URL` | From the chosen provider. None invented or stored here |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | A verified sender; set SPF, DKIM and DMARC with the provider |
| `QUEUE_CONNECTION` and a worker | Needed for the queued enrollment confirmation. Reset and activation mail are not queued |

| Property | Evidence |
|---|---|
| Reset link `FRONTEND_URL/reset-password#token=…&email=…`; activation link `FRONTEND_URL/activate-admin#token=…` | Code; both routes exist in `App.tsx` and pass the server's page fallback |
| Reset: 60 minutes, single use, one new request a minute per account | Configuration; `PasswordResetTest`; MySQL double use gave one success |
| Activation: 24 hours, single use | `AdminActivationTest`; MySQL double acceptance gave one success |
| No disclosure | Same reset answer for any address; generic activation refusal; token after `#`; mail errors logged by type only |
| Refused when undeliverable | 503 when the mailer is `log` or `array`, SMTP has no host, or the link base is not `https` |

Limits: the check reads configuration only, so **wrong credentials still return the success message**. Reset mail is sent after the response; confirm on the real server that this does not delay the reply for existing accounts only.

#### Staging delivery test

Use mailboxes the team controls and a staging database. No production recipients.

| # | Step | Expected |
|---|---|---|
| 1 | Request a reset for a test student | Generic message; email arrives (note delay and spam folder) |
| 2 | Open the link | `https`, staging host, reset screen |
| 3 | Set a password; open the link again | Success, then "invalid or expired" |
| 4 | Request twice, use the older link | Refused |
| 5 | Request for an unknown and a restricted account | Same message, no email; compare response times |
| 6 | Invite a test account as administrator; accept | Role only after a new 12-character password; sign in at `/admin-login` |
| 7 | Reuse; cancel another invitation (API) then use it | Both refused |
| 8 | Let one reset link pass 60 minutes | Refused |
| 9 | Use wrong mail password once | Log shows the send failure; no token or address in the log |
| 10 | Review queries F and G | Events recorded with real client addresses; no tokens |

Evidence: dated results, message headers showing SPF and DKIM results, redacted screenshots.

### 8.2 Frontend: FAILED

Source review and scripted checks only. **No browser testing.**

| Item | Status | Finding |
|---|---|---|
| Password reset screen | Source and unit tests pass; browser PENDING | |
| Administrator activation screen | Source and unit tests pass; browser PENDING | |
| Invitation messages | Mostly done | Sent and not-sent messages shown. No screen cancels an invitation |
| Refusal and validation messages | FAILED | New account screens show them. Resources, course management, assignment and payment-return screens show generic or request-library text |
| Student file submissions (F1) | FAILED | Uploads through a staff-only route (403), then sends `file_url`, which is refused |
| Instructor course selection (F2) | FAILED | No `course_id`: students never see the assignment; failures look successful |
| Leftover token (F3) | FAILED | Not cleared |
| Grading and submissions (F4) | FAILED | Files and outdated flag not shown; a refused grade closes as saved |
| Signed link expiry (F5) | FAILED | No refresh; an expired link shows raw JSON |
| Thumbnails (F6) | FAILED | Both forms accept `image/*`; instructor course creation loses the thumbnail |
| Deactivate and reactivate (F7) | FAILED | No controls |
| Account restriction messages (F8) | FAILED | `ACCESS_RESTRICTED` and `ACCOUNT_RESTRICTED` not handled consistently |
| Cleanup (F9) | PENDING | `AdminRegister.tsx` present; `dompurify` undeclared |
| Type check and scratch build | Pass | Includes Phase 2.7 screens. Output went to a temporary folder |
| Committed bundle | FAILED | Last changed 2026-07-20; has no activation route or new codes |

Contract check: 72 API calls compared with backend routes; the one unmatched call is a form `_method=PUT` update, which Laravel accepts. Other mismatches (existing unless noted):

- Instructor "Students" and "Certificates" screens call administrator-only routes (403).
- Both API clients redirect every 401 to `/login`. A wrong password reloads the page and loses the message; administrators whose session expires (new two-hour idle limit) land on the participant sign-in.
- The two clients read different variables (`VITE_API_BASE_URL`, `VITE_API_URL`). Leave both unset for a same-origin build. The build reads `backend/.env` on the building machine.

## 9. Production server and proxy: PENDING

Not inspected. Phase 2.4 observed LiteSpeed serving the site; it was not rechecked. Record answers; change nothing without approval.

| # | Check | How | Expected or recorded |
|---|---|---|---|
| 1 | Web server and host | Hosting panel, response headers | Provider, plan, LiteSpeed or other |
| 2 | Proxy or CDN | DNS records, panel | None, or its published address ranges |
| 3 | Address seen by PHP | On staging, POST to `/api/admin-invitations/accept` a made-up `token` with any 12-character `password` and matching `password_confirmation`; read the newest `security_audit_logs.ip_address` | Refused with `INVALID_ACTIVATION`; the recorded address is the tester's public address |
| 4 | Forged headers | Repeat with `X-Forwarded-For: 203.0.113.9`, then also `Host: x.on-forge.com` | Address unchanged both times |
| 5 | Arbitrary host names | Send a made-up `Host` to the server address | Note whether the application answers |
| 6 | `TRUSTED_PROXIES` | Only if check 3 shows a proxy address: set that proxy's real ranges, never `*` | Checks 3 and 4 pass |
| 7 | Sign-in limit | Six wrong passwords for one test account from one network; one from another | Sixth refused (429); other network unaffected |
| 8 | HTTPS | Certificate, HTTP to HTTPS redirect; open a download link | Links begin `https` |
| 9 | PHP | `php -v`, `php -m`, for web and command line | 8.2 or newer; ctype, curl, dom, fileinfo, filter, hash, iconv, json, libxml, mbstring, openssl, pcre, PDO with the database driver, session, tokenizer, zip |
| 10 | Upload limits | PHP, web server, ModSecurity | `upload_max_filesize` at least 10M, `post_max_size` about 12M, other limits above |
| 11 | Storage | Phase 2.4 section 9.3 | `storage/`, `bootstrap/cache/` writable by the web user only; scripts cannot run from storage |
| 12 | Document root | Panel | `public/` only; `.env`, `storage/app/private`, archives unreachable |
| 13 | Cache, queue, mail | `php artisan about`, cron | Persistent cache; worker or cron; section 8.1 |
| 14 | Configuration cache | Does `bootstrap/cache/config.php` exist? | Recorded; Phase 2.5 section 5.1 |

Behind an HTTPS-terminating proxy with no `TRUSTED_PROXIES`, generated file links would use `http` and all visitors would share one rate limit.

## 10. Backup and restore: BLOCKED

No backup was created, downloaded or restored. Needs authorization and a staging server. **A backup counts only after a successful restore.**

### 10.1 What to back up

| Item | Location (confirm on the server) | Note |
|---|---|---|
| Database | `DB_*` settings | Holds personal data and gateway secrets stored in plain text in `settings` |
| Private uploads | `storage/app/private` | Student work and course files. Older installs may also use `storage/app` directly: copy the whole folder |
| Public uploads | `storage/app/public` | Images and older material |
| Environment | `.env` | `APP_KEY`, database, mail and payment secrets |
| Code and bundle | Deployed folder, commit identifier, `public/app` | For rollback |
| Server settings | Cron, PHP settings, `.htaccess` | Record |

### 10.2 Procedure

1. Authorization recorded; enough disk space; note time and code version.
2. For a consistent set, `php artisan down` (or accept and record that uploads may be newer than the database).
3. Database (MySQL or MariaDB; password from a protected option file, not the command line):
   `mysqldump --single-transaction --routines --triggers <database> > db.sql`
4. Files: archive `storage/app`, `.env`, and the deployed code with `public/app`.
5. Write checksums (`sha256sum`) and row counts of `users`, `payments`, `enrollments`, `submissions`.
6. Encrypt each file (for example `gpg --symmetric --cipher-algo AES256`, or public-key encryption). Remove plain copies.
7. Store two copies, one off the server, access limited to named people. Keep the decryption key apart from the backups, held by two people.
8. `php artisan up`.

**Proposed retention (owner approval needed):** daily 14 days, weekly 8 weeks, monthly 6 months, pre-release 90 days. Delete expired copies and record it.

### 10.3 Restore test (isolated staging)

1. Staging must not reach real users or money: block outbound mail and the live payment account.
2. Decrypt, verify checksums, restore code, database, files.
3. **Before starting the application:** replace the restored `.env` secrets with staging values; overwrite or delete the gateway rows in `settings` (stored keys override `.env`); empty `jobs`, `personal_access_tokens`, `password_reset_tokens`, `sessions`; revoke open invitations.
4. `php artisan config:clear`, `php artisan storage:link`, `php artisan migrate:status`.
5. Verify: row counts match; a test sign-in works; a private file and a public image open; totals from query P match the source; the log is clean.
6. Record duration (recovery time), backup age (data loss), problems, and two signatures.
7. Destroy staging copies of personal data when finished.

A production restore additionally brings back revoked sessions, roles and restrictions: repeat step 3's session cleanup and the administrator audit, and reconcile Paystack payments made after the backup.

## 11. Security and regression review

### 11.1 Status: independent review PENDING

The reviewer in this phase **also wrote the changes**, so this is not independent and does not satisfy Members 3, 4 and 9. Passing tests do not close it. Not re-read in this pass: `FileContent` rule, `AdminMetricsController`, `StudentDashboardController`, gateway manager and Bulkclix classes, both CORS classes beyond a brief look, and part of the curriculum save.

| Area | Author result | Start here | Independent review |
|---|---|---|---|
| Authentication | R-04 | `AuthController`, `LoginThrottle` | PENDING (3) |
| Administrator promotion | No new finding | `AdminInvitations`, `routes/console.php` | PENDING (3) |
| Administrator protection | No new finding | `AccountProtection`, `UserController` | PENDING (3) |
| Password reset | No new finding | `PasswordResetController` | PENDING (3) |
| Session expiry | Expired tokens are kept | `SessionPolicy` | PENDING (3) |
| Login rate limiting | R-02, R-04 | `config/trustedproxy.php` | PENDING (3, 9) |
| Authorization and permissions | R-05; frontend mismatches | `routes/api.php`, `app/Policies` | PENDING (3, 4) |
| Payment initiation and verification | R-01, R-08 | `PaymentController`, `PaymentSettlement` | PENDING (3, 4) |
| Paystack webhooks | R-07 | `WebhookController` | PENDING (3, 4) |
| Uploads and downloads | No new finding; D5, D7, D10 open | `UploadRules`, `ResourceFiles`, `LessonFiles`, `DownloadLinks` | PENDING (3, 9) |
| Course access restrictions | Known SEC-12 | `CourseAccess` | PENDING (4) |
| Assignment submissions | Simultaneous first submissions untested on MySQL | `SubmissionController` | PENDING (4, 9) |
| Grading protections | R-06 | `SubmissionController::grade` | PENDING (4) |
| Database retention | Cascades remain until D2 | `migrations-proposed/` | PENDING (7, 9) |
| Audit logging | Records changeable with database access | `AuditTrail` | PENDING (3) |
| Gateway settings | R-03 | `PaymentGatewayController`, `EnvEditor` | PENDING (3) |

### 11.2 Findings

**R-00, Critical, existing, not deployed fix.** In `d7ac41c`, `ADMIN_EMAILS` addresses become administrators on registration or sign-in without proof of ownership. Fixed in Phases 2 to 2.7. Whether production runs this code is unconfirmed (audit step 1). Interim option, with approval: remove the listed addresses and clear the configuration cache, after confirming a stored administrator exists.

**R-01, High, reproduced, not fixed.** Two different payments (20 and 80 of a price of 100) confirmed at once on MySQL 8.4.8 (`REPEATABLE-READ`) both succeeded, yet the enrollment recorded 80 paid, 20 due, status pending. The second transaction reads before it holds the student lock, so its total is stale. Effect: a paid student can be blocked or pay again. SQLite tests cannot show this. The committed code has no student lock either (not tested). Detect with query P.
Recommended change, verified from a scratch copy in two runs (both 100 paid, 0 due), **not applied**:

```diff
--- a/backend/app/Support/Payments/PaymentSettlement.php
         return DB::transaction(function () use ($payment, $reference, $gateway, $result) {
+            // First, so that totals read later include every payment confirmed before this one.
+            User::query()->whereKey($payment->student_id)->lockForUpdate()->first();
+
             /** @var Payment $locked */
```

It needs a regression test on MySQL and review.

**R-02, High if reachable, fixed here, review needed.** Without a trusted proxy setting, Laravel 12.39 trusts the caller when the request's host ends in `.on-forge.com` or `.on-vapor.com`. In a scratch test, 12 wrong passwords with changing `X-Forwarded-For` values all passed the limit (the 20-per-account limit was not reached). The address-based limits and audit addresses were forgeable. The framework version matches the committed code. Reachability depends on whether the server routes such a host to the application (section 9, check 5). Fix: section 3; with the setting removed, the Forge and Vapor sign-in tests fail.

**R-03, Medium, existing (unchanged since commit `3e8cb40`), not fixed.** Saving the gateway screen writes values into `.env` without escaping backslashes. A value containing a space and ending in `\` caused every later setting to be dropped when parsed (in the test: `APP_KEY`, `DB_PASSWORD`, `ADMIN_EMAILS`). `${NAME}` in a value is also expanded when the file is read. Requires an administrator; a mistake is enough. Recommendation: stop writing `.env` from the web (stored settings already take precedence), or accept only key characters. The same action clears the application cache, which resets rate limits.

**R-04, Low, reproduced, not fixed.** The first simultaneous sign-in attempts can exceed the limit: with 12 at once and a limit of 5, more than 5 passed in 5 of 6 rounds, up to 8 (MySQL, database cache). With a counter already present, the limit held. Cause: the framework's counter can reset to 1 while being created. This **corrects** the Phase 2.7 claim that parallel requests cannot slip past. A cache lock around each count held 5 of 12 in four completed rounds (a fifth was cut off by the time limit) but added up to about 3 seconds under contention.

| ID | Severity | Finding (from code reading unless stated) | Recommendation |
|---|---|---|---|
| R-05 | Low | Public course responses include instructor email addresses (existing) | Remove the field |
| R-06 | Low | A score may exceed the maximum score (existing) | Validate |
| R-07 | Low | Webhooks share the general 60-per-minute limit | Separate limit |
| R-08 | Low | Payment start holds database locks during the gateway call and marks the earlier pending payment failed even if the new one cannot start. A later confirmation is still honoured | Review |
| R-09 | Info | Course file checks scan all course material per download (scale) | Review later |
| R-10 | Info | Unrouted `SubmissionController::show`; certificate code allows instructors on administrator-only routes | Clean up |

## 12. Deployment and rollback plan

Method **unconfirmed**: nothing in the repository ships the backend. `.cpanel.yml` copies only the committed frontend bundle. **Treat a push to `main` as able to deploy** (committed `deploy.yml` runs on every push; cPanel, Vercel and Railway settings unseen). GitHub Actions is not the only possible route.

### 12.1 Before the window

| # | Step | Record |
|---|---|---|
| 1 | Confirm hosting provider, plan, shell access, document root | Section 9 |
| 2 | Confirm how backend code reaches the server (Git, panel upload, file transfer) and who can do it | Written steps |
| 3 | Confirm how the frontend reaches it (cPanel Git deploy of `public/app`, or other) | Written steps |
| 4 | Confirm every trigger: cPanel repository settings and hooks, Vercel and Railway connections, cron jobs; disable or document automatic ones | Screenshots |
| 5 | Record environment variable **names** and that each is set (section 8.1; `ADMIN_EMAILS`, `TRUSTED_PROXIES`, `CORS_ALLOWED_ORIGINS`, `PLATFORM_CURRENCY`, payment settings) | No values |
| | Rehearse sections 7.4, 12.2 and 12.4 on staging, including rollback | Dated log |
| | Approvals: Members 3, 4, 7; project owner; named person able to roll back | Signatures |

### 12.2 Release window

| # | Step |
|---|---|
| | `php artisan down`, so the backup is consistent. Webhooks refused now are retried by Paystack; keep the window short |
| 6 | Back up database, `storage/app`, `.env`, current code and bundle (section 10); record the server's current version and bundle file names |
| 7 | Apply the approved migrations (section 7.4) |
| 8 | Transfer the reviewed backend, including new files in `app/`, `config/`, `resources/`, `routes/`. Keep `.env` and `storage/`. Run `composer install --no-dev --optimize-autoloader` (dependencies unchanged, autoloader must update). Never run `composer setup` on a server. Do not upload `public/app.zip`, `vendor.zip` or local databases |
| 9 | Publish the matching frontend bundle, built into a separate folder and reviewed; keep the previous `manifest.json` and assets |
| 10 | `php artisan config:clear`, `route:clear`, `view:clear`; apply Phase 2.5 section 5.1 before any `config:cache`; restart queue workers |
| | `php artisan up` |
| 11 | Payments: keys present (check without printing); webhook address in Paystack; a test-mode run belongs on staging. No real test charge without approval |
| 12 | Email: reset and invitation with operator-owned accounts |
| 13 | Authentication: student, instructor, administrator sign-in; session expiry settings; audit entries show real addresses |
| 14 | Files: entitled access works; unentitled and signed-out access refused; then, with approval, `resources:secure-files` (Phase 2.4 section 9.6) |
| 15 | Watch `storage/logs/laravel.log`, `failed_jobs`, Paystack webhook deliveries and rates of 429 and 500 for at least 24 hours. Log lines to search: "could not be sent", "Invalid Paystack webhook signature", "could not start because of server configuration", "could not be processed". Reconcile payments; run query P |

### 12.3 Keeping backend and frontend compatible

| Combination | What breaks |
|---|---|
| New backend, old bundle | No activation screen (invitations unusable); old reset screen calls only the request route; expired links and new refusals shown poorly |
| Old backend, new bundle | Password reset and activation routes missing (the old reset request claims success without sending); creating an administrator fails because the old backend requires a password |

Rules:

1. One release identifier for both; the bundle is built from the released commit.
2. Both change inside one maintenance window (steps 8 and 9). Do not `up` between them.
3. Do not merge or push a new `public/app` to a branch cPanel deploys until the backend step is ready; otherwise the bundle can go live alone.
4. Verify after release: served script names match the new `manifest.json`; the request in section 9, check 3, returns 422 `INVALID_ACTIVATION` (new backend).

### 12.4 Rollback (step 16)

Trigger when sign-in, payment confirmation or file access fails and cannot be fixed inside the window.

1. `php artisan down`; stop automatic deployments.
2. **First remove `ADMIN_EMAILS` and `ADMIN_EMAIL` values** (after confirming a stored administrator exists): old code grants rights from them.
3. `php artisan config:clear` **before** restoring old code.
4. Restore the previous backend **and** previous bundle together; update the autoloader; clear route and view caches.
5. Move relocated files back to their public paths.
6. **Keep the two new tables.** The old code ignores them and they hold history.
7. With approval, delete all sign-in tokens: old code would honour expired ones.
8. `php artisan up`; smoke test; reconcile Paystack.

Accept or handle: old code restores the earlier security defects; deactivated staff regain access; files uploaded after release may not be served. Do not restore the database over newer payments without reconciliation. If the old version cannot safely run, staying in maintenance mode and fixing forward may be better.

## 13. Tests

### 13.1 Executed in this phase

In-memory SQLite, one file per run, fake mail, storage and gateway. All passed.

| Files | Tests | Assertions |
|---|---|---|
| `TrustedProxy` (new), `Configuration`, `CachedConfiguration`, `LoginThrottle`, `SessionSecurity` | 48 | 275 |
| `AdminActivation`, `PasswordReset`, `AdminAuditLog`, `AdminPrivilege`, `AdminProtection`, `UserDeletion` | 102 | 838 |
| `PaymentVerification`, `PaystackWebhook`, `PaymentBalance`, `PaymentInitiationAuth`, `PaymentInitiationIdempotency`, `BalancePaymentInitiation` | 37 | 201 |
| `SubmissionFile`, `GradedSubmission`, `UploadHardening`, `UploadValidation`, `LessonFileAccess`, `LessonContentAccess`, `ProtectedMaterial`, `DownloadLimitAndLink`, `ManualRestriction` | 78 | 755 |
| `InstructorOwnership`, `AssignmentDeletion`, `CourseDeletion`, `ProposedRetentionMigration` | 28 | 157 |
| **30 of 39 backend files** | **293** | **2,226** |

| Other check | Result |
|---|---|
| `src/__tests__/AccountLinks.test.tsx` | 7 passed |
| TypeScript check; build into a temporary folder | Passed; committed bundle unchanged |
| MySQL 8.4.8 temporary server: migrations; five account concurrency cases | Passed |
| MySQL: simultaneous sign-ins; simultaneous payments | **Failed** (R-04, R-01) |
| Scratch probes: missing tables, forwarded headers, `.env` writing, report queries | Results in sections 6, 7.3 and 11 |
| Frontend calls against backend routes | Section 8.2 |

### 13.2 Not executed

- Backend files not run today: `AccountStatus`, `Auth`, `AuthRoleMismatch`, `ProductionSeeding`, `ResourceFileAccess`, `SessionsApi`, `Unit/DeploymentWorkflow` (passed in Phase 2.7, before today's proxy change), and the two `ExampleTest` files.
- The full suite in one run; other frontend tests; lint; browser, Playwright or Cypress tests.
- Full static analysis, security scan, dependency audit, benchmarks.
- MariaDB, PostgreSQL, a production data copy; `migrate --pretend`.
- Concurrent submissions, grading and uploads; large uploads.
- Real or test-mode Paystack; real email; any production, staging or hosting dashboard; GitHub workflow runs; backup or restore.

## 14. Remaining risks

| Priority | Risk |
|---|---|
| Critical | R-00 may be live |
| High | R-01 payment totals; R-02 until reviewed and released |
| High | Uncommitted work on one machine; no independent review |
| High | No tested backup; backend deployment and rollback unrehearsed |
| High | Push to `main` can trigger deployment; secrets unprotected if added before Phase 2.7 section 13 is satisfied |
| High | Direct database deletes cascade until D2; repository cannot build a new MySQL database |
| High | Students cannot submit files; instructor assignments reach no student |
| Medium | R-03; no multi-factor sign-in; one administrator can create another; audit records changeable in the database |
| Medium | Uploads unscanned; public images and older files public; no storage quota |
| Medium | Frontend does not handle new refusals and expiring links |
| Low | R-04 to R-08; signed links shareable for 10 minutes; tokens in browser storage; registration reveals existing addresses |

The Phase 2.7 section 16 and Phase 2.4 section 13 lists still apply where not superseded.

## 15. Team assignments

No assignment has been acknowledged, and no member's work is marked complete.

| Member | Next actions | Blocked by |
|---|---|---|
| 3, security | Independent review (11.1); judge R-00 to R-04; server and proxy check with Member 5; D5, D7, D10 | Release branch, server access |
| 4, regression and staging | Staging runs: payments, smoke tests, section 8.1; restore support; R-01 retest | Staging |
| 5, release and backend | **Arrange the administrator audit now**; S1 to S4; sections 9, 10, 12; mail; decide R-01, R-03, F3; resolve ownership conflicts | Owner dashboards, server access |
| 6, frontend | F1 to F9 and section 8.2 mismatches; build for staging | Release branch |
| 7, database | Section 7 decision; fresh-install fix; D2, D4 | Production engine details, data copy |
| 8, documentation | Update `docs/DEPLOYMENT.md` and `API.md` from sections 7, 10, 12; replace earlier "no migration" and caching advice | Confirmed hosting facts |
| 9, independent testing | Concurrency and large uploads on staging; verify the restore | Staging |
| 1, 2 | Not in this phase's list; Member 2 holds backup and branch protection issues | Owner decision |

## 16. Final decision and remaining blockers

**NOT READY.**

| Remaining blocker | Status |
|---|---|
| B1 uncommitted, unreviewed, no security review | PENDING |
| B2 backend deployment and rollback | PENDING |
| B3 production environment record | PENDING |
| B4 account, lock and upload audits | PENDING |
| B5 staging payment, browser and database tests | BLOCKED |
| B6 deployment triggers and `main` control | PENDING |
| B7 backup and restore | BLOCKED |
| B8 Member 7 migration approval | PENDING |
| B9 mail, `FRONTEND_URL`, delivery | BLOCKED |
| B10 frontend rebuild and joint deployment | FAILED |
| B11 real client addresses | PENDING |
| R-01 payment totals under concurrency | FAILED |
| R-00 possible live administrator escalation | PENDING verification |
| R-02, R-03, F3 | Review or written decision required |

Local tests do not support production approval, and none is given.
