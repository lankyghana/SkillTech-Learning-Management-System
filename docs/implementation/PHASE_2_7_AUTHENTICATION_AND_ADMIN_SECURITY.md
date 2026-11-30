# Phase 2.7: Authentication and Administrator Security

**For:** security reviewer, release lead, authorized operator and team
**Date:** 2026-11-28
**Status:** Implemented in the working tree. **Not committed, not reviewed, not deployed. Not approved for production.**
**Related:** [Phase 2.6 report](PHASE_2_6_FINAL_SECURITY_REMEDIATION.md), [Phase 2.5 report](PHASE_2_5_CRITICAL_RELEASE_FIXES.md), [administrator audit procedure](PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md), [Phase 2.4 readiness](PHASE_2_4_DEPLOYMENT_READINESS.md)

How to read this report: sections 3 to 11 describe **completed code changes**. Sections 11 (migrations), 12 and 13 contain **actions for an authorized person; none has been performed**. Sections 14 to 16 cover blockers, review and risks; sections 17 to 19 files and checks.

## 1. Summary

| Completion criterion | Position |
|---|---|
| Promotion cannot lead to account takeover | Met in code. Administrators already stored in the database are unchanged and still need the audit |
| Administrator activation requires verification | Met in code |
| Sessions expire and are invalidated | Met in code |
| Sign-in rate limiting | Met in code. Depends on the server seeing real client addresses (section 12.3) |
| Password reset works securely | Met with an in-memory mail transport. Needs mail configuration, a real delivery test and a frontend build |
| Administrator security events are auditable | Met for the events in section 7. Needs the new table |
| Deployment secrets have protection requirements | Documented and the workflow prepared. **No protection exists until the GitHub settings in section 13 are made** |
| Targeted tests pass | 264 backend tests in 27 files and 7 frontend tests |
| Report | This document |

## 2. Initial inspection

- Branch `main` at `d7ac41c`. Nothing staged, no stash, one worktree.
- Phases 2 to 2.6 were still uncommitted (35 modified, 59 untracked) and are preserved.
- No change by anyone else since the Phase 2.6 report was found.
- No audit logging, token expiry or sign-in limit beyond 60 requests a minute existed.
- The `password_reset_tokens` table already existed. Nothing used it.

## 3. Administrator promotion vulnerability

**Root cause.** Anyone can register an email address; registration does not prove control of it. User management then wrote `role = admin` onto an existing account and kept its password. A person who registered a colleague's address first would hold a working administrator password after the promotion. Phase 2.5 closed this only for addresses listed in `ADMIN_EMAILS`.

## 4. New administrator activation process

### 4.1 Flow

1. An administrator chooses the administrator role (create, edit, role change or bulk role change). **The API no longer writes that role.**
2. The server stores an invitation: a random 64-character token, kept only as a SHA-256 hash, valid 24 hours, replacing any earlier one. The account keeps its role. A newly created account is a pending student with a random password; a password sent with the request is not used.
3. The link `FRONTEND_URL/activate-admin#token=…` is emailed at once (not queued).
4. The owner of the mailbox opens it and chooses a new password: at least 12 characters, passing the administrator password rule, different from the current one.
5. Under a database lock the server confirms that the link is unused, unexpired and not withdrawn; the inviter is still an active administrator; the account is not restricted, not already an administrator, not listed, and still has the invited address. It then sets the password and role, activates the account, ends all sessions and removes unused reset links.
6. The owner signs in at `/admin-login`. Activation itself issues no session.

Someone who registered the address first knows the old password but cannot open the email. After activation their password and sessions stop working. **Profile details they entered stay on the account**; the new administrator should check them.

A link is withdrawn or refused after: use, expiry, a newer invitation, cancellation, a change of role or address, deactivation, deletion, restriction, listing of the address, or loss of the inviter's administrator rights. A weak password does not use up the link.

If mail or `FRONTEND_URL` is not configured, the request is refused (503 `MAIL_UNAVAILABLE`) and nothing changes. If sending fails, the invitation is withdrawn (502 `INVITATION_NOT_SENT`) and no role is granted; a newly created pending account remains and can be invited again.

### 4.2 Ways to obtain the role

| Route | Conditions |
|---|---|
| Accepted invitation | As above. Not available for listed addresses |
| `php artisan app:bootstrap-admin` on the server | Server access. Now also refuses to promote an account with the password it already has |
| `AdminUserSeeder` | Server access; creates a missing account only |

### 4.3 `ADMIN_EMAILS`

The list **never grants** rights. The stored role is the only source of authorization. The list protects existing administrators from changes through the API, stops listed addresses being assigned or promoted through the API, and (new) blocks activation of a listed address.

### 4.4 Required test cases

| Case | Test in `AdminActivationTest` |
|---|---|
| Promoting an ordinary account | `promoting_an_existing_account_only_sends_an_invitation` |
| Address registered by another person | `whoever_registered_the_address_first_gains_nothing` |
| Expired link | `an_expired_link_does_not_work` |
| Reused link | `a_link_works_only_once` |
| Unauthorized promotion | `only_administrators_can_invite_or_withdraw` |
| Password set before access | `the_role_is_granted_only_after_a_new_password_is_set` |
| Sessions ended | `activation_ends_sessions_and_outstanding_reset_links` |
| Server-side creation | `the_server_command_remains_the_direct_route` |

## 5. Session security

Settings are in [config/security.php](../../backend/config/security.php) and enforced on every token request by [SessionPolicy](../../backend/app/Support/SessionPolicy.php).

| Account | Ends after no requests for | Ends after sign-in at the latest | Variables |
|---|---|---|---|
| Administrator | 2 hours | 12 hours | `ADMIN_TOKEN_IDLE_MINUTES`, `ADMIN_TOKEN_LIFETIME_MINUTES` |
| Student, instructor | 7 days | 30 days | `TOKEN_IDLE_MINUTES`, `TOKEN_LIFETIME_MINUTES` |

- Each request restarts the idle period, so people in normal use are signed out only at the maximum.
- A value below 1 is ignored and the default applies. `SESSION_LIFETIME` does not affect these tokens.
- **On deployment**, existing sessions older or idle beyond these limits must sign in again.
- Expired tokens are refused but not deleted from the table.

| Event | Sessions ended |
|---|---|
| Logout (now also allowed for restricted or pending accounts) | The one used |
| Password reset, administrator activation | All |
| Password set in user management (**now every role**) | All; an administrator changing their own keeps the current one |
| Deactivation or deletion of any account; demotion or reactivation of an administrator | All |
| `app:bootstrap-admin` promoting, setting a password or lifting a restriction | All |

A new password, new address, deactivation or deletion through user management also cancels unused reset links.

## 6. Sign-in rate limiting

Before: only the general 60 requests a minute per address. Now, per 15-minute window ([LoginThrottle](../../backend/app/Support/LoginThrottle.php)):

| Limit on failed attempts | Number |
|---|---|
| One account from one address | 5 |
| One account from all addresses | 20 |
| One address across all accounts | 50 |

- Refusal: 429, `code: TOO_MANY_ATTEMPTS`, `retry_after` and `Retry-After`. Further attempts do not extend the wait.
- Existing and unknown addresses get the same responses; an unknown address also costs a password hash.
- Capitals, accents, spaces and invisible characters do not create a new allowance.
- Attempts are counted before the password check. A correct password is not counted and clears the account-and-address count.
- Recovery: wait, or reset the password (clears the account counts, not the address count).
- Counts are held in the application cache. `php artisan cache:clear` resets them.

## 7. Password reset

| Request | Result |
|---|---|
| `POST /api/password/reset-request` `{email}` | Same 200 message for every address. 503 `PASSWORD_RESET_UNAVAILABLE` if mail is not configured. Limits: 3 per 15 minutes per address, 20 an hour per origin |
| `POST /api/password/reset` `{email, token, password, password_confirmation}` | 200, or 422 `INVALID_RESET_LINK`, or a validation error that keeps the link usable. 10 a minute per origin |

- Laravel's password broker: token stored hashed, valid 60 minutes, single use, replaced by a newer request.
- Link: `FRONTEND_URL/reset-password#token=…&email=…`, built from configuration, never from the request. The part after `#` is not sent to web servers.
- Mail is sent after the response and is not queued. A failure is logged with the error type only, so no token or address reaches the log.
- Unavailable when `FRONTEND_URL` is missing (or not `https` outside `local` and `testing`), the sender is empty, or the mailer is `log`, `array`, unknown, includes one of these in failover or round-robin, or is SMTP without a host.
- This check reads configuration only. **Wrong mail credentials still give the 200 message**; watch the log for `A password reset email could not be sent.`
- New passwords need 8 characters with a letter and a digit; administrators must also meet the administrator rule.
- Restricted accounts receive no mail and cannot use a link. Role and status are never changed.

## 8. Administrator audit logging

New append-only table `security_audit_logs`, written by [AuditTrail](../../backend/app/Support/AuditTrail.php). Each record holds the event, acting account, affected account, source (`api`, `console`, `seeder`), IP address for API events, context and time.

| Event | Recorded when |
|---|---|
| `admin.invited`, `admin.invitation_revoked`, `admin.invitation_not_delivered` | An invitation is made, withdrawn or fails to send |
| `admin.activated`, `admin.activation_refused` | A link is used or refused |
| `admin.created`, `admin.promoted` | Server command or seeder |
| `admin.demoted`, `admin.deactivated`, `admin.reactivated`, `admin.deleted` | User management (reactivation also by command) |
| `admin.password_changed`, `admin.password_reset`, `admin.email_changed` | As named |
| `admin.change_refused` | A change is refused (`PROTECTED_ADMIN`, `PROTECTED_EMAIL`, `LAST_ADMIN`, `NOT_AN_ADMIN`, `ACCOUNT_RESTRICTED`), or a protected demotion is ignored |
| `admin.access_refused` | A signed-in student or instructor with an active account calls a user management route |

- No passwords, tokens or hashes are recorded.
- A change and its record are saved in one transaction: **if the record cannot be written, the change fails.** A refusal still applies if its record cannot be written.
- The application has no route to read or change records, and the model refuses updates and deletes. **The database does not enforce this**; direct queries can still alter rows.
- Not recorded: sign-ins; unauthenticated requests; refusals on other administrator routes; ordinary account changes; settings and payment changes; `tinker` or direct database changes.

## 9. Deployment workflow review

[deploy.yml](../../.github/workflows/deploy.yml):

| Check | Result |
|---|---|
| Trigger | Manual only. **The committed version on `main` still deploys on every push until this change is merged** |
| Branch | A `check-branch` job without secrets fails off `main`; `deploy` depends on it |
| Environment | `deploy` uses the environment `production` and stops unless the variable `PRODUCTION_ENVIRONMENT_PROTECTED` is `true` |
| Permissions | `contents: read`; checkout credential not kept |
| Actions | `checkout`, `setup-node` and `vercel-action` pinned to the commits their `v4`, `v4` and `v25` tags pointed to on 2026-11-28 |
| Failure | No step continues on error; missing secrets or no deployment address fail the run. One run at a time, with time limits |

**The file is not a security boundary.** Anyone who can push a branch can edit it, removing the branch check and variable check. Only GitHub settings protect the secrets (section 13).

Remaining in this file or beside it: the pinned Vercel action runs Vercel CLI `25.1.0` by default, an old release whose current acceptance was not checked; the CLI's own dependencies are resolved at run time while the token is available; `ci.yml` still uses movable tags (it holds no deployment secret). The workflow has **not** run on GitHub.

## 10. Frontend and API contract changes (for Member 6)

| Screen | Change |
|---|---|
| `/reset-password` | Requests a link and shows the server's answer; with a link, sets the new password |
| `/activate-admin` (new) | Sets the password for an invitation |
| User management | Shows the invitation message; no password for a new administrator |
| Student management | Does not treat an invited account as an administrator; shows server messages |

| API | Change |
|---|---|
| Create user with role `admin` | 201, `code: ADMIN_ACTIVATION_REQUIRED`, `admin_invitation {status, expires_at}`; account is a pending student |
| Update or role change to `admin` | 202 with the same fields; role unchanged |
| Bulk role to `admin` | 202 `{updated, invited}` |
| New errors | 503 `MAIL_UNAVAILABLE`, 502 `INVITATION_NOT_SENT`, 409 `ACCOUNT_RESTRICTED`, 429 `TOO_MANY_ATTEMPTS`; 422 for weak administrator passwords |
| New routes | `POST /admin-invitations/accept`, `POST /password/reset`, `DELETE /users/{id}/admin-invitation` (no screen yet) |

An expired session returns 401 and the current frontend sends everyone, including administrators, to `/login`. No screen lists or cancels pending invitations.

**The live site serves the committed bundle in `backend/public/app`, which was not rebuilt.** Until it is, the old screens cannot complete a reset or activation and the old student screen shows an invited account as promoted.

## 11. Database changes (for Member 7)

| Migration | Creates |
|---|---|
| `2026_11_28_000001_create_admin_invitations_table` | `admin_invitations` |
| `2026_11_28_000002_create_security_audit_logs_table` | `security_audit_logs` |

Both only add tables. Phase 2.4 said the release needed no migration; **that is no longer true**. Both were applied and rolled back on in-memory SQLite. **Not tested on MySQL, MariaDB or PostgreSQL.** The earlier fresh-install MySQL problem is still open, so apply only these files, after a backup and before the new code serves requests:

```
php artisan migrate --path=database/migrations/2026_11_28_000001_create_admin_invitations_table.php --path=database/migrations/2026_11_28_000002_create_security_audit_logs_table.php --force
```

Without the tables, administrator changes, invitations and `app:bootstrap-admin` fail. Confirm that `password_reset_tokens` exists, and `cache` if `CACHE_STORE=database`. Recommended: give the application's database account only insert and read rights on `security_audit_logs`, if the setup allows.

## 12. Required production configuration (operator)

### 12.1 Environment

| Setting | Requirement |
|---|---|
| `APP_ENV` | `production` |
| `FRONTEND_URL` | The `https` address of the web application. The fallback is `APP_URL`, which may be wrong |
| `MAIL_MAILER` and `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` (or `MAIL_URL`) | A real provider's values. None were invented here |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | A sender the provider accepts, not the example address |
| `ADMIN_EMAILS` | Verified administrators to protect |
| `CACHE_STORE` | Persistent and shared by every application instance |
| Session and invitation variables | Optional (section 5; `ADMIN_INVITATION_MINUTES`) |

Refresh cached configuration afterwards (Phase 2.5 section 5.1).

### 12.2 Order of release actions

1. **Now:** run the [administrator audit](PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md). Production may still run the vulnerable code, and this phase changes no existing account.
2. Back up the database.
3. Configure section 12.1.
4. Apply the two migrations (section 11).
5. Build the frontend **into a separate directory**, check it, then replace `backend/public/app` through a reviewed change. A full build was not run here.
6. Deploy backend and frontend together.
7. With accounts the operator controls: receive and use one reset email and one invitation, then review the audit records.
8. Check section 12.3.

### 12.3 Client addresses (check before release)

No trusted proxy is configured. If the application runs behind a proxy or load balancer, every visitor may appear to have one address. Then 50 failed sign-ins by anyone would block everyone for 15 minutes, and reset requests would be limited to 20 an hour for the whole platform. Confirm on staging that audit records show real addresses; if not, configure Laravel's trusted proxies with the host's actual proxy addresses only. Trusting all proxies would let callers forge their address.

## 13. Required GitHub settings (repository administrator)

Observed read-only on 2026-11-28: private repository owned by a personal account; no `production` environment; no Actions secrets or variables; `main` unprotected. The plan is not visible.

According to GitHub's documentation ([managing environments](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments), [deployments and environments](https://docs.github.com/en/actions/reference/workflows-and-actions/deployments-and-environments)):

| Feature, private personal repository | Free | Pro |
|---|---|---|
| Environments, environment secrets, deployment branch restriction | Not available | Available |
| Required reviewers, wait timer, blocking administrator bypass | Not available | Not available (public repositories; reviewers also on Enterprise) |

A workflow that names a missing environment can create it **without any protection**.

**Options:** (a) upgrade to Pro for environment secrets limited to `main`, without reviewers; (b) obtain required reviewers through a plan or repository type that offers them; (c) stay on Free and **do not store the Vercel token in GitHub**; deploy from an authorized person's own machine or the Vercel dashboard.

Where available, before first use:

1. Create the environment `production`; allow deployments from `main` only.
2. Require at least one reviewer other than the person starting the run; prevent self-review; disallow administrator bypass.
3. Add `VERCEL_TOKEN`, `VERCEL_ORG_ID`, `VERCEL_PROJECT_ID` (and `VITE_API_URL`, `VITE_APP_URL` if used) to **that environment only**. Keep no repository copies.
4. Protect `main`: pull request with approval, passing checks, no force pushes, review of `.github/workflows` changes. Check that the plan provides this.
5. Restrict allowed actions to those used; keep the default token read-only.
6. Last, add the **environment** variable `PRODUCTION_ENVIRONMENT_PROTECTED=true`. Never as a repository variable, and not at all if 1 and 3 are not in place.
7. Close or rebase draft pull request 1, which edits the same file.

The Phase 2.6 report (section 7.3) lists other deployment routes still to be checked: cPanel, Vercel and Railway.

## 14. Release blockers

| ID | Blocker | Status |
|---|---|---|
| B1 | Work uncommitted and unreviewed; no independent security review | Open |
| B2 | Backend deployment and rollback method unknown | Open |
| B3 | Production environment unrecorded | Open |
| B4 | Account, lock and upload audits not run | Open |
| B5 | No staging payment, browser or production-database test | Open |
| B6 | Deployment triggers and GitHub protection | Open until section 13 and the dashboard checks are done |
| B7 | No verified backup and restore | Open |
| B8 | New migrations need Member 7 review and a staging run | New |
| B9 | Mail and `FRONTEND_URL` not configured or delivery-tested | New |
| B10 | Frontend bundle not rebuilt | New |
| B11 | Client addresses behind any proxy unverified | New |

## 15. Review requirements

| Reviewer | To review |
|---|---|
| Security reviewer (not the author) | Sections 3 to 9 and 16 |
| Release lead | Sections 9, 12 to 14 |
| Member 6 | Section 10 |
| Member 7 | Section 11; the account locks on the production database |
| Project owner | Session lifetimes; who may invite administrators |

## 16. Remaining risks

| Priority | Risk |
|---|---|
| High | Shared client address behind a proxy (12.3) |
| High | Deployment secrets unprotected if added before section 13 is possible and done |
| Medium | Any one administrator can invite another, or demote and edit unlisted ones; no second approval. A stolen administrator session can create lasting access (recorded, not prevented) |
| Medium | No multi-factor sign-in. Control of a mailbox is enough to reset a password or accept an invitation. A mistyped address invites its owner |
| Medium | Existing administrators keep their role and password, including any promoted earlier with a password others know (audit needed) |
| Medium | Registration reveals whether an address is already registered |
| Medium | 20 deliberate failures can block an account's sign-in for 15 minutes, repeatedly |
| Medium | Audit records can be changed with database access; no viewer, alerting or retention rule |
| Medium | If `APP_ENV` is `local` or `testing` in production, `http` links are accepted and server-side password checks are off (Phase 2.6 R9) |
| Low | A signed file link keeps working for up to 10 minutes after logout or reset |
| Low | Tokens are kept in browser local storage, so a script injection could read them |
| Low | Reset response timing depends on the server finishing the response before sending mail; unverified on the production server |
| Low | Invitation mail is sent during the request; a slow mail server delays it |
| Low | Non-administrator passwords need only 8 characters; user management does not require a letter and digit |
| Low | `/api/admin/check` reveals whether an administrator exists; accounts restricted directly in the database keep tokens; locks untested on MySQL; the webhook shares the general limit (Phase 2.6 R11 to R14) |

## 17. Files modified in this phase

All under `backend/` unless shown otherwise.

| Area | Files |
|---|---|
| Activation | New: `app/Support/AdminInvitations.php`, `AccountLinks.php`, `AccountChangeRefused.php`; `app/Models/AdminInvitation.php`; `app/Mail/AdminActivation.php`; `resources/views/emails/admin-activation.blade.php`; `app/Http/Controllers/Api/AdminActivationController.php`. Changed: `UserController.php`, `AccountProtection.php`, `AdminPassword.php`, `routes/console.php` |
| Sessions, limits, reset | New: `config/security.php`; `app/Support/SessionPolicy.php`, `LoginThrottle.php`, `EmailKey.php`; `PasswordResetController.php`. Changed: `AuthController.php`, `AppServiceProvider.php`, `routes/api.php` |
| Audit | New: `app/Support/AuditTrail.php`; `app/Models/SecurityAuditLog.php`. Changed: `RoleMiddleware.php`, `AdminUserSeeder.php` |
| Database | The two migrations in section 11 |
| Configuration and workflow | `.env.example`; `/.github/workflows/deploy.yml` |
| Frontend (`/src`) | New: `pages/auth/ActivateAdmin.tsx`, `components/auth/NewPasswordForm.tsx`, `lib/apiError.ts`, `__tests__/AccountLinks.test.tsx`. Changed: `App.tsx`, `ResetPassword.tsx`, `UserManagement.tsx`, `StudentManagement.tsx` |
| Tests | New: `AdminActivationTest`, `SessionSecurityTest`, `LoginThrottleTest`, `PasswordResetTest`, `AdminAuditLogTest`, `Unit/DeploymentWorkflowTest`, `Concerns/CapturesMail`. Changed: `AdminPrivilegeTest`, `AdminProtectionTest`, `Concerns/CreatesPlatformData` |
| Documents | Administrator audit procedure; this report |

Four existing tests were updated for intended behaviour changes: promotion now needs configured mail and activation, and a demoted administrator's old session returns 401 instead of 403.

## 18. Tests executed

In-memory SQLite, one file at a time. No real email or payment.

| New test file | Tests | Assertions |
|---|---|---|
| `AdminActivationTest` | 18 | 218 |
| `PasswordResetTest` | 20 | 163 |
| `AdminAuditLogTest` | 15 | 140 |
| `SessionSecurityTest` | 11 | 76 |
| `LoginThrottleTest` | 11 | 123 |
| `Unit/DeploymentWorkflowTest` | 6 | 54 |
| **Subtotal** | **81** | **774** |

| Existing test file | Tests | Assertions |
|---|---|---|
| `AdminPrivilegeTest` | 17 | 102 |
| `AdminProtectionTest` | 17 | 123 |
| `UserDeletionTest` | 15 | 92 |
| `ProductionSeedingTest` | 10 | 44 |
| `AccountStatusTest` | 4 | 26 |
| `ManualRestrictionTest` | 5 | 24 |
| `AuthTest` | 1 | 5 |
| `AuthRoleMismatchTest` | 3 | 10 |
| `ConfigurationTest` | 16 | 59 |
| `CachedConfigurationTest` | 1 | 5 |
| `SessionsApiTest` | 5 | 13 |
| `PaymentInitiationAuthTest` | 10 | 30 |
| `PaymentInitiationIdempotencyTest` | 1 | 11 |
| `BalancePaymentInitiationTest` | 1 | 7 |
| `PaymentBalanceTest` | 1 | 9 |
| `PaymentVerificationTest` | 14 | 67 |
| `PaystackWebhookTest` | 10 | 77 |
| `SubmissionFileTest` | 11 | 108 |
| `ResourceFileAccessTest` | 23 | 96 |
| `DownloadLimitAndLinkTest` | 9 | 193 |
| `ProposedRetentionMigrationTest` | 9 | 54 |
| **Subtotal** | **183** | **1,155** |
| **Backend total (27 files)** | **264** | **1,929** |

All passed, each file within 17 seconds. The files affected by the last code change (cancelling reset links) were run again after it.

| Other check | Result |
|---|---|
| `src/__tests__/AccountLinks.test.tsx` | 7 passed in 12 seconds. The first run exceeded the time limit and was stopped; the second found a mistake in the test's setup, which was fixed |
| TypeScript check of the changed frontend files and what they import | Passed |
| PHP syntax check of changed and new PHP files | Passed |
| Workflow guard steps, run locally with dummy values | 10 of 10 cases behaved as expected |
| Two migrations, apply and roll back; audit queries | Passed on in-memory SQLite |

## 19. Tests skipped

- The other 11 of 38 backend test files, and the full suite.
- The other frontend tests, any full build, full type check or lint, Playwright and Cypress.
- Full static analysis, security scans, dependency audit, benchmarks.
- Real email delivery; a browser check of the changed screens.
- MySQL, MariaDB and PostgreSQL, including simultaneous requests (SQLite ignores row locks).
- Running any GitHub workflow; anything on production or hosting dashboards.
- The new tests against the previous code.

Phase 3 has not been started.
