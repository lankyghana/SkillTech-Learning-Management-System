# Phase 2.6: Final Security Remediation

**For:** security reviewer, release lead and team
**Date:** 2026-11-28
**Status:** Implemented in the working tree. **Not committed, not reviewed, not deployed. Not approved for production.**
**Related:** [Phase 2.5 report](PHASE_2_5_CRITICAL_RELEASE_FIXES.md), [administrator audit procedure](PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md), [Phase 2.4 readiness](PHASE_2_4_DEPLOYMENT_READINESS.md)

How to read this report: sections 1 to 8 describe **implemented** changes and what was checked. Section 11 holds **recommendations** (not implemented). Section 12 holds **pending operational actions** (not performed).

## 1. Summary

| Task | Result |
|---|---|
| Protect privileged administrator accounts | Implemented |
| Secure database seeders | Implemented |
| Timing-safe Paystack webhook signature check | Implemented |
| Review the manual deployment workflow | Reviewed and hardened. The workflow was not run |
| Review other administrator security paths | Done; related gaps fixed, others listed in section 11 |
| Targeted tests | 156 tests in 15 files pass |

## 2. Initial inspection

- Branch `main`, level with `origin/main` at `d7ac41c`. Nothing staged, no stash, one worktree.
- All Phase 2 to 2.5 work was still uncommitted (34 modified, 51 untracked) and is preserved.
- No change by anyone else since Phase 2.5 was found. The only other remote branch is a bot branch (section 7).

## 3. Vulnerabilities investigated and root causes

| # | Severity | Finding | Root cause | Status |
|---|---|---|---|---|
| F1 | Critical | Another administrator could delete a protected administrator | Protection was checked only in the role and deactivation endpoints | Fixed |
| F2 | Critical | Another administrator could change a protected administrator's email, then demote or delete the account | Protection is keyed on the email address, which stayed editable | Fixed |
| F3 | High | Another administrator could set a protected administrator's password and sign in as them (found in this phase) | Same as F1 | Fixed |
| F4 | High | An administrator could create, rename or promote an account to an unused listed address, producing a "protected" account of their choosing (found in this phase) | The API could assign listed addresses | Fixed |
| F5 | High | Nothing guaranteed that an administrator remains: self-demotion, or two administrators demoting each other at once | No rule on the number of administrators | Fixed (concurrency: see section 11, R12) |
| F6 | Medium | A new password left an administrator's older sessions signed in; tokens do not expire | Sessions ended only on promotion and deactivation | Fixed for administrator accounts |
| F7 | Critical | `db:seed` created `test@example.com` with the password `password` in any environment | The framework's sample seeder was never separated by environment | Fixed |
| F8 | High | Any password was accepted for the first administrator, and `.env.example` offered `ChangeMe123!` | No password rule on server-side creation | Fixed outside `local` and `testing` |
| F9 | Medium | The webhook signature was compared with `!==` (SEC-23) | Ordinary string comparison | Fixed |
| F10 | Low | The webhook read values from the whole request, including the unsigned query string; a signed but invalid body returned 200. By inspection, a non-text reference could raise a server error | Parsed request input used instead of the signed body; no type checks | Fixed. Using this required a validly signed body |
| F11 | Medium | Deploy workflow: a run from another branch showed no failure; no early check of secrets; no explicit permissions; the Vercel token went to an action referenced by a movable tag | Written for automatic deployment | Fixed |

## 4. Administrator protection (implemented)

### 4.1 Mechanism

A **protected administrator** is an account whose stored role is `admin` and whose address is in `ADMIN_EMAILS` (or the older `ADMIN_EMAIL`). This is the existing definition; the list still never grants rights. Administrators who are not listed are **not** permanent: they can be edited, demoted, deactivated and deleted as before.

All rules are in [AccountProtection](../../backend/app/Support/AccountProtection.php) and enforced on the server.

| Request through the API | Result |
|---|---|
| Delete a protected administrator | 403 `PROTECTED_ADMIN` |
| Change a protected administrator's email (by anyone, including the holder) | 403 `PROTECTED_ADMIN`; nothing in the request is applied |
| Change a protected administrator's password, by someone else | 403 `PROTECTED_ADMIN` |
| Holder changes their own password; anyone edits name, phone or bio | Allowed |
| Change a protected administrator's role | 200, role stays `admin` (unchanged behaviour) |
| Deactivate a protected administrator | 400, now with `PROTECTED_ADMIN` |
| Create an account with a listed address, or change an account to one | 403 `PROTECTED_EMAIL` |
| Promote an account that holds a listed address | 403 `PROTECTED_EMAIL`; a bulk request is refused as a whole |
| Any change that would leave no active administrator | 409 `LAST_ADMIN`; rolled back |
| Change by an administrator who lost the role while the request was running | 403 |

Account changes (create, update, delete, deactivate, reactivate, role, bulk role) now run in a transaction that locks the administrator rows and checks the rules under that lock. A bulk role request is now all or nothing.

**Changes to a protected account other than the above are made on the server:** edit `ADMIN_EMAILS` (then refresh any cached configuration), or use `php artisan app:bootstrap-admin --force`, which is also how a listed account is promoted.

### 4.2 Sessions

- A new password on an administrator account ends its sessions. When administrators change their own, the session making the request is kept.
- `app:bootstrap-admin` ends sessions on promotion (as before), when a password is given, and when it lifts a restriction.

### 4.3 Administrator paths reviewed

| Path | Finding |
|---|---|
| Creation command | Password rule and session handling added (F6, F8) |
| Role assignment (create, update, role, bulk role) | Rules in 4.1 added |
| Public registration, profile update | Create students only, ignore privilege fields. No change; covered by existing tests |
| Login | Restricted accounts refused; the role must match. No change |
| Payment return sign-in | Issues a token only to an active student (`PaymentController`). No change |
| Session invalidation after privilege changes | Demotion takes effect on the next request, because the role is read each time (now tested). Promotion and deactivation end sessions |
| Deactivation and deletion | Protected, self and last-administrator rules apply |
| Email changes | Rules in 4.1 |
| API authorization | User management and the other administrator routes require `auth:sanctum`, `active.enrollment` and `role:admin` (`backend/routes/api.php`). No change |

### 4.4 Contract changes for the frontend (Member 6)

New `code` values: `PROTECTED_ADMIN`, `PROTECTED_EMAIL`, `LAST_ADMIN`, each with a readable `message`. No request or success response changed. How the screens display these refusals was **not checked**.

## 5. Seeder changes (implemented)

| Item | Now |
|---|---|
| `DatabaseSeeder` | Runs `AdminUserSeeder`; runs `DevelopmentSeeder` only in `local` and `testing` |
| `DevelopmentSeeder` (new) | Creates the test student; does nothing in other environments, even when called directly; never changes an existing account |
| Test account password | `SEED_TEST_USER_PASSWORD`, otherwise generated and printed once. No default |
| `AdminUserSeeder` | Outside `local` and `testing`, refuses a predictable password and fails the command, creating nothing. Existing accounts are still never changed |
| Password rule (`AdminPassword`) | At least 12 characters; no "password" or "changeme"; not the email address; at least 5 different characters. Also applied by `app:bootstrap-admin`. It does not detect every weak password |
| `.env.example` | `ChangeMe123!` removed |
| `config/seeding.php` (new) | Holds the test password setting |

Production seeding no longer calls a model factory, so it no longer depends on the development package Faker.

**Not changed:** `UserFactory` still defaults to `password`. It is test tooling and no seeder uses it. No existing record was deleted or modified. A `test@example.com` account created earlier **remains** until an operator deals with it.

**Developers:** local sign-in as the seeded test student now needs the printed or configured password. Accounts seeded before are unaffected.

## 6. Webhook changes (implemented)

[WebhookController](../../backend/app/Http/Controllers/Api/WebhookController.php):

- Compares with `hash_equals`. The signature is still HMAC-SHA512 of the raw body with the secret key.
- Reads `event` and `data.reference` from the signed body only.
- Returns 400, changing nothing, for a body that is not a JSON object with a text `event`, or a `charge.success` without a non-empty text reference. Before, some of these returned 200.
- Unchanged: missing or wrong signature 401; other events 200; unknown reference 404; confirmation with Paystack before fulfilment; a repeated delivery fulfils once.
- The rejection log still records only the caller's IP address.

## 7. Deployment workflow review

### 7.1 `.github/workflows/deploy.yml`

| Check | Result |
|---|---|
| Manual trigger | `workflow_dispatch` is the only trigger (file parsed) |
| Push to `main` | Does not start this version. **The committed version on `main` still deploys on every push until this change is merged** |
| Branch | A run from another ref now **fails**; before, the job was skipped |
| Secrets | A first step fails, naming any of `VERCEL_TOKEN`, `VERCEL_ORG_ID`, `VERCEL_PROJECT_ID` that is empty, without printing values |
| Permissions | `contents: read`; the checkout token is not kept on disk |
| Third-party action | `amondnet/vercel-action` pinned to commit `16e87c0a…` (the commit tagged `v25`) |
| Failure reporting | No step continues on error. Read in the action's bundled code: a failed Vercel CLI call marks the job failed. If the later inspect call fails, the job fails although the deployment happened, so check Vercel before retrying |

The two shell steps were run locally with dummy values. The workflow itself has **not** run on GitHub.

### 7.2 Manual deployment process

1. Review through a pull request. The `deploy.yml` change must be in the first push that reaches `main`, otherwise the old trigger deploys that push.
2. Complete the checks in 7.3.
3. Add the three repository secrets.
4. GitHub, Actions, Deploy, Run workflow, branch `main`.
5. Confirm the run succeeded, confirm the deployment in Vercel and test the site.
6. Deploy the backend separately (Phase 2.4 section 9.5). No workflow deploys it, and its method and rollback are still unrecorded.

### 7.3 Other ways to deploy

Disabling the push trigger affects this workflow only.

| Source | Position |
|---|---|
| `ci.yml` | Runs on pushes and pull requests; deploys nothing |
| `.cpanel.yml` | Copies the committed frontend bundle when cPanel's Git deployment runs; its settings are not visible here |
| Vercel Git integration | Unknown; check the dashboard |
| Railway | GitHub lists deployments by the Railway app on 2025-11-27 and 2026-01-02. Whether it still deploys is unknown; check the dashboard |
| Bot branch `copilot/update-github-actions-workflow` (draft pull request 1) | Builds on push; deploys only by manual run. Edits the same file; close it or rebase it so these checks are kept |

Read-only GitHub queries on 2026-11-28: no repository webhooks (this does not rule out app integrations), **no Actions secrets**, default workflow token permission `read`, latest runs (2026-11-18) failed. As observed, the workflow cannot deploy and now says so at its first check of secrets.

## 8. Files modified in this phase

| File | Change |
|---|---|
| `backend/app/Support/AccountProtection.php` | New |
| `backend/app/Support/AdminPassword.php` | New |
| `backend/app/Http/Controllers/Api/UserController.php` | Protection rules, locking, session ending |
| `backend/app/Http/Controllers/Api/WebhookController.php` | Section 6 |
| `backend/routes/console.php` | Password rule, session ending |
| `backend/database/seeders/DatabaseSeeder.php`, `AdminUserSeeder.php` | Section 5 |
| `backend/database/seeders/DevelopmentSeeder.php`, `backend/config/seeding.php` | New |
| `backend/.env.example` | Comments; default password removed |
| `.github/workflows/deploy.yml` | Section 7 |
| `backend/tests/Feature/AdminProtectionTest.php`, `ProductionSeedingTest.php`, `PaystackWebhookTest.php` | New |
| `docs/implementation/PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md` | Updated steps 3 to 5 for these changes |
| This report | New |

No existing test was edited. No migration was added.

## 9. Tests executed

In-memory SQLite, one file at a time, faked payment gateway, no real transaction.

| Test file | Tests | Assertions |
|---|---|---|
| `AdminProtectionTest` (new) | 17 | 117 |
| `ProductionSeedingTest` (new) | 10 | 44 |
| `PaystackWebhookTest` (new) | 10 | 77 |
| `AdminPrivilegeTest` | 17 | 89 |
| `UserDeletionTest` | 15 | 92 |
| `AccountStatusTest` | 4 | 26 |
| `ManualRestrictionTest` | 5 | 24 |
| `PaymentVerificationTest` | 14 | 67 |
| `ConfigurationTest` | 16 | 59 |
| `CachedConfigurationTest` | 1 | 5 |
| `AuthTest` | 1 | 5 |
| `AuthRoleMismatchTest` | 3 | 10 |
| `SubmissionFileTest` | 11 | 108 |
| `ResourceFileAccessTest` | 23 | 96 |
| `ProposedRetentionMigrationTest` | 9 | 54 |
| **Total (15 files)** | **156** | **873** |

All passed, each file in under 10 seconds. The **first** run of `AdminProtectionTest` exceeded the 30-second limit and was stopped. Run in three groups it passed (one group took 11 seconds), and the whole file then passed in under 2 seconds. A cold start is the likely cause; it was not established.

Requested cases:

| Requirement | Where |
|---|---|
| Unauthorized and protected deletion, email changes, last administrator, authorized management, manipulated privilege fields | `AdminProtectionTest` |
| Production seeding creates no test account and refuses predictable administrator passwords | `ProductionSeedingTest` |
| Valid, invalid, missing and malformed signature; invalid payload; duplicate delivery | `PaystackWebhookTest` |

The constant-time requirement is checked by looking for the `hash_equals` call in the source, since timing is not measured.

Other checks: PHP syntax check of the changed PHP files; workflow parsing and shell steps (section 7); line endings.

## 10. Tests skipped

- The other 17 of 32 test files and the full suite.
- Frontend, browser, Playwright and Cypress tests; builds; static analysis; security scans; dependency audit; benchmarks.
- MySQL, MariaDB and PostgreSQL, including simultaneous administrator requests (SQLite ignores row locks).
- Real or test-mode Paystack.
- The new tests against the previous code.
- Running any GitHub workflow; anything on production; Vercel, Railway and cPanel dashboards.

## 11. Remaining findings (recommendations, not implemented)

| ID | Finding | Priority | Recommendation |
|---|---|---|---|
| R1 | Promoting an **unlisted** account to administrator keeps its password. Anyone can register an address, so a person who registered a colleague's address first would keep access after the promotion | High | Until changed, create administrators instead of promoting, or set a new password when promoting. Decide on an invitation or password-reset step |
| R2 | The deploy workflow's branch check is not a security boundary: someone with write access can run an edited copy from another branch, which can read repository secrets | High | Protect `main`; keep secrets in a GitHub Environment limited to `main` with required reviewers, where the plan allows |
| R3 | Any administrator can grant the role, and can edit, demote or delete unlisted administrators. Administrator changes are not logged | Medium | Decide the policy; list the owners; add an audit log |
| R4 | Protection exists only for listed addresses. With an empty list, only the last-administrator rule applies | Medium | Require the list in production (section 12) |
| R5 | Sessions never expire | Medium | Set a token lifetime |
| R6 | Sign-in has only the general limit of 60 requests a minute | Medium | Add a limit per account and address |
| R7 | The password reset request reports success and sends nothing | Medium | Implement or remove it |
| R8 | The API still accepts 8-character administrator passwords | Medium | Apply a common password policy |
| R9 | If production sets `APP_ENV` to `local` or `testing`, the password rule is off and seeding creates the test student (with an unpredictable password unless one is configured) | Medium | Verify `APP_ENV` |
| R10 | A password changed by an administrator does not end a **non-administrator's** sessions | Medium | Decide |
| R11 | `/api/admin/check` tells anyone whether an administrator exists | Low | Remove if unused |
| R12 | `users.role` has no index, so on MySQL the new lock may briefly lock more rows than the administrators during an account change; not tested there | Low | Test on staging; consider an index |
| R13 | An account restricted directly in the database keeps its tokens; the public course outline route may still treat a restricted administrator as a participant | Low | Delete tokens when restricting by hand |
| R14 | The webhook shares the general request limit | Low | Give it its own limit |
| R15 | The workflow passes `VITE_*` secrets to its own build, which may not be the build Vercel serves | Low | Check the Vercel project settings |

Other findings from Phase 2.5 section 11 (earlier pending payments marked failed, unencrypted gateway keys, deployment documents) and Phase 2.4 section 13 are unchanged. `docs/DEPLOYMENT.md` and `docs/SETUP.md` still show `migrate --seed`; with this code that is safe in production, but the documents should say what it creates (Member 8).

## 12. Production actions still required (none performed)

An authorized operator must:

1. **Now:** run the [administrator audit](PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md), including the search for `test@example.com`. Production may still run the vulnerable code.
2. Set `ADMIN_EMAILS` to the verified administrators to be protected; confirm `APP_ENV=production`.
3. Remove `DEFAULT_ADMIN_PASSWORD` from the server. If any account was given `ChangeMe123!` or a similar value, replace that password and delete its sessions.
4. Complete section 7.3 and add the secrets before relying on the workflow.
5. Deploy the new files, including `config/seeding.php`; then refresh cached configuration if it is used (Phase 2.5 section 5.1).
6. After deployment, repeat the audit and confirm that a listed account cannot be deleted in the application.

No production account is changed automatically by this code.

## 13. Release blockers

| ID | Blocker | Status |
|---|---|---|
| B1 | Work uncommitted and unreviewed; no independent security review | Open |
| B2 | Backend deployment and rollback method unknown | Open |
| B3 | Production environment unrecorded | Open |
| B4 | Account, lock and upload audits not run | Open |
| B5 | No staging payment, browser or production-database test | Open |
| B6 | Deployment triggers unconfirmed; `main` uncontrolled | Partly addressed; needs merge, dashboard checks and R2 |
| B7 | No verified backup and restore | Open |

## 14. Review requirements

| Reviewer | To review |
|---|---|
| Security reviewer (not the author) | `AccountProtection`, `UserController`, the seeders and password rule, webhook, workflow; decide R1 and R3 |
| Release lead | Section 7, R2, sections 12 and 13 |
| Member 6 | Section 4.4 |
| Member 7 | R12, and the behaviour of the account locks on the production database engine |
| Project owner | Which accounts are protected; that only the holder (or a server operator) can reset a protected administrator's password |

Phase 3 has not been started.
